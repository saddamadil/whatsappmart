<?php

namespace App\Services\Inbox;

use App\Enums\ConsentStatus;
use App\Models\Conversation;
use App\Models\ConversationMessage;
use App\Models\Message;
use App\Models\WhatsAppTemplate;
use App\Services\Audit\AuditLogger;
use App\Services\WhatsApp\GraphException;
use App\Services\WhatsApp\TemplateMessageBuilder;
use App\Services\WhatsApp\TemplateValidationException;
use App\Services\WhatsApp\WhatsAppService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Replies from the inbox. Meta's rules, enforced here:
 * - free text only inside the 24-hour customer service window (opened by the customer's last message);
 * - outside it, only an approved template;
 * - no template to someone who opted out or is suppressed (a text reply inside the window is still
 *   allowed, so a customer who just wrote STOP can be told it worked).
 */
class InboxService
{
    public function __construct(
        private readonly WhatsAppService $wa,
        private readonly TemplateMessageBuilder $builder,
        private readonly AuditLogger $audit,
    ) {}

    public function replyText(Conversation $conversation, string $text, ?int $userId): ConversationMessage
    {
        if (! $conversation->isServiceWindowOpen()) {
            throw ValidationException::withMessages(['text' => 'More than 24 hours have passed since this customer last wrote. Send an approved template instead.']);
        }
        $account = $this->account($conversation);
        try {
            $sent = $this->wa->sendTextMessage($account, $conversation->contact->phone_e164, $text);
        } catch (TemplateValidationException $e) {
            throw ValidationException::withMessages(['text' => $e->errors]);
        } catch (GraphException $e) {
            throw ValidationException::withMessages(['text' => $e->friendly()]);
        }

        return $this->record($conversation, $sent, 'text', trim($text), null, $userId);
    }

    public function replyTemplate(Conversation $conversation, WhatsAppTemplate $template, array $values, ?int $userId): ConversationMessage
    {
        $contact = $conversation->contact;
        $suppressed = DB::table('suppression_list')->where('phone_e164', $contact->phone_e164)->exists();
        if ($contact->consent_status === ConsentStatus::OptedOut || $suppressed) {
            throw ValidationException::withMessages(['template_id' => 'This contact opted out or is suppressed, so templates can\'t be sent to them.']);
        }
        if ($template->whatsapp_account_id !== $conversation->whatsapp_account_id) {
            throw ValidationException::withMessages(['template_id' => 'That template belongs to a different WhatsApp number.']);
        }
        $account = $this->account($conversation);
        try {
            $sent = $this->wa->sendTemplateMessage($account, $contact->phone_e164, $template, $values);
        } catch (TemplateValidationException $e) {
            throw ValidationException::withMessages(['values' => $e->errors]);
        } catch (GraphException $e) {
            throw ValidationException::withMessages(['template_id' => $e->friendly()]);
        }
        $rendered = $this->builder->render($template, $values);

        return $this->record($conversation, $sent, 'template', $rendered['body'] ?? $template->name, $template, $userId);
    }

    private function record(Conversation $conversation, array $sent, string $type, string $content, ?WhatsAppTemplate $template, ?int $userId): ConversationMessage
    {
        $msg = DB::transaction(function () use ($conversation, $sent, $type, $content, $template, $userId) {
            $msg = ConversationMessage::create([
                'conversation_id' => $conversation->id, 'direction' => 'outbound', 'message_type' => $type,
                'content' => $content, 'media_json' => $template ? ['template' => $template->name, 'language' => $template->language] : null,
                'whatsapp_message_id' => $sent['wamid'], 'status' => 'accepted', 'sent_by' => $userId, 'sent_at' => now(),
            ]);
            Message::create([
                'contact_id' => $conversation->contact_id, 'whatsapp_account_id' => $conversation->whatsapp_account_id,
                'template_id' => $template?->id, 'whatsapp_message_id' => $sent['wamid'], 'message_type' => $type,
                'transport' => $sent['transport'], 'purpose' => 'inbox', 'direction' => 'outbound', 'status' => 'accepted',
            ]);
            $conversation->forceFill(['last_message_at' => now(), 'status' => 'open', 'unread_count' => 0])->save();

            return $msg;
        });
        $this->audit->log('inbox.replied', $conversation, metadata: ['type' => $type, 'template' => $template?->name, 'transport' => $sent['transport']]);

        return $msg;
    }

    private function account(Conversation $conversation)
    {
        $account = $conversation->account()->with('credential')->first();
        if (! $account || $account->connection_status !== 'connected') {
            throw ValidationException::withMessages(['text' => 'The WhatsApp number for this conversation is not connected.']);
        }

        return $account;
    }
}
