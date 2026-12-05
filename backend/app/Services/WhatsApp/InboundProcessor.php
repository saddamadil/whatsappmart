<?php

namespace App\Services\WhatsApp;

use App\Enums\ConsentStatus;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\WhatsAppAccount;
use App\Services\Contacts\ConsentService;
use App\Services\Contacts\PhoneNormalizer;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Saves a customer's message into the inbox, attributes replies to the campaign that prompted them,
 * and honours opt-outs (STOP keywords and the "Stop promotions" button) immediately.
 */
class InboundProcessor
{
    public function __construct(private readonly PhoneNormalizer $phones, private readonly ConsentService $consent) {}

    /** @return string saved|duplicate */
    public function handle(WhatsAppAccount $account, array $m, array $profiles = []): string
    {
        $wamid = (string) ($m['id'] ?? '');
        $from = preg_replace('/\D/', '', (string) ($m['from'] ?? ''));
        if ($wamid === '' || $from === '') {
            return 'duplicate';
        }
        if (DB::table('conversation_messages')->where('whatsapp_message_id', $wamid)->exists()) {
            return 'duplicate';
        }
        $at = isset($m['timestamp']) ? Carbon::createFromTimestamp((int) $m['timestamp']) : now();
        [$type, $content, $media, $optOutText] = $this->parse($m);
        $profileName = collect($profiles)->firstWhere('wa_id', $m['from'] ?? null)['profile']['name'] ?? null;

        [$contact, $optOut] = DB::transaction(function () use ($account, $wamid, $from, $at, $type, $content, $media, $optOutText, $profileName) {
            $contact = $this->contact($from, $profileName);
            $conversation = Conversation::firstOrCreate(
                ['contact_id' => $contact->id, 'whatsapp_account_id' => $account->id],
                ['status' => 'open'],
            );
            $conversation->forceFill([
                'status' => 'open',
                'last_inbound_at' => $conversation->last_inbound_at?->gt($at) ? $conversation->last_inbound_at : $at,
                'last_message_at' => $conversation->last_message_at?->gt($at) ? $conversation->last_message_at : $at,
                'unread_count' => $conversation->unread_count + 1,
            ])->save();

            $inserted = DB::table('conversation_messages')->insertOrIgnore([
                'conversation_id' => $conversation->id, 'direction' => 'inbound', 'message_type' => $type,
                'content' => $content, 'media_json' => $media ? json_encode($media) : null,
                'whatsapp_message_id' => $wamid, 'status' => 'received', 'sent_at' => $at, 'created_at' => now(),
            ]);
            if (! $inserted) {
                return [$contact, false];
            }
            DB::table('messages')->insertOrIgnore([
                'contact_id' => $contact->id, 'whatsapp_account_id' => $account->id, 'whatsapp_message_id' => $wamid,
                'message_type' => $type, 'transport' => 'live', 'purpose' => 'inbox', 'direction' => 'inbound', 'status' => 'received',
                'created_at' => $at, 'updated_at' => now(),
            ]);
            $contact->forceFill(['last_interaction_at' => $at])->save();

            $isOptOut = $optOutText !== null && $this->isOptOut($optOutText);
            if (! $isOptOut) {
                $this->attributeReply($contact->id, $at); // an opt-out is counted as an opt-out, not as a reply
            }

            return [$contact, $isOptOut];
        });

        if ($optOut && ! ($contact->consent_status === ConsentStatus::OptedOut && DB::table('suppression_list')->where('phone_e164', $contact->phone_e164)->exists())) {
            $this->consent->record($contact, ConsentStatus::OptedOut, 'whatsapp_keyword', mb_substr($optOutText, 0, 500), $wamid, $at);
            $this->attributeOptOut($contact->id, $at);
        }

        return 'saved';
    }

    public function isOptOut(string $text): bool
    {
        $t = strtoupper(trim(preg_replace('/[^\p{L}\p{N} ]+/u', '', $text)));
        $keywords = array_map('strtoupper', array_merge(config('whatsapp.opt_out_keywords', []), ['STOP PROMOTIONS']));

        return $t !== '' && in_array($t, $keywords, true);
    }

    /** @return array{0: string, 1: ?string, 2: ?array, 3: ?string} type, display content, media, text to test for opt-out */
    private function parse(array $m): array
    {
        $type = (string) ($m['type'] ?? 'unknown');

        return match ($type) {
            'text' => ['text', $m['text']['body'] ?? '', null, $m['text']['body'] ?? ''],
            'button' => ['button', $m['button']['text'] ?? '', ['payload' => $m['button']['payload'] ?? null], $m['button']['text'] ?? ''],
            'interactive' => (function () use ($m) {
                $i = $m['interactive'] ?? [];
                $reply = $i['button_reply'] ?? $i['list_reply'] ?? null;

                return ['interactive', $reply['title'] ?? '[form response]', $reply ? ['id' => $reply['id'] ?? null, 'kind' => $i['type'] ?? null] : $i, $reply['title'] ?? null];
            })(),
            'image', 'video', 'audio', 'document', 'sticker' => [$type, $m[$type]['caption'] ?? null, array_intersect_key($m[$type] ?? [], array_flip(['id', 'mime_type', 'sha256', 'filename', 'animated'])), null],
            'location' => ['location', trim(($m['location']['name'] ?? '').' '.($m['location']['address'] ?? '')) ?: null, $m['location'] ?? null, null],
            'reaction' => ['reaction', $m['reaction']['emoji'] ?? null, ['message_id' => $m['reaction']['message_id'] ?? null], null],
            'contacts' => ['contacts', collect($m['contacts'] ?? [])->pluck('name.formatted_name')->filter()->implode(', ') ?: '[contact card]', null, null],
            default => [mb_substr($type, 0, 20), '['.$type.' message]', null, null],
        };
    }

    private function contact(string $digits, ?string $profileName): Contact
    {
        $e164 = '+'.$digits;
        $contact = Contact::where('phone_e164', $e164)->first();
        if ($contact) {
            if (! $contact->name && $profileName) {
                $contact->forceFill(['name' => mb_substr($profileName, 0, 255)])->save();
            }

            return $contact;
        }
        $parsed = $this->phones->normalize($e164);

        return Contact::firstOrCreate(['phone_e164' => $e164], [
            'name' => $profileName ? mb_substr($profileName, 0, 255) : null,
            'country' => $parsed['ok'] ? $parsed['country'] : null,
            'source' => 'whatsapp_inbound',
        ]);
    }

    /** First reply within 72 hours of a campaign message counts once for that campaign. */
    private function attributeReply(int $contactId, Carbon $at): void
    {
        $recipient = DB::table('campaign_recipients as r')
            ->join('messages as m', 'm.id', '=', 'r.message_id')
            ->where('r.contact_id', $contactId)->whereNull('r.replied_at')
            ->where('m.created_at', '>=', $at->copy()->subHours(72))->where('m.created_at', '<=', $at)
            ->orderByDesc('m.created_at')->select('r.id', 'r.campaign_id')->first();
        if ($recipient) {
            DB::table('campaign_recipients')->where('id', $recipient->id)->update(['replied_at' => $at, 'updated_at' => now()]);
            DB::table('campaigns')->where('id', $recipient->campaign_id)->increment('reply_count');
        }
    }

    /** An opt-out within 30 days of a campaign message counts against that campaign. */
    private function attributeOptOut(int $contactId, Carbon $at): void
    {
        $campaignId = DB::table('messages')->where('contact_id', $contactId)->where('direction', 'outbound')
            ->whereNotNull('campaign_id')->where('created_at', '>=', $at->copy()->subDays(30))
            ->orderByDesc('created_at')->value('campaign_id');
        if ($campaignId) {
            DB::table('campaigns')->where('id', $campaignId)->increment('opt_out_count');
        }
    }
}
