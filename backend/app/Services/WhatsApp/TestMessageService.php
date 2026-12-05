<?php

namespace App\Services\WhatsApp;

use App\Models\Contact;
use App\Models\Message;
use App\Models\WhatsAppAccount;
use App\Models\WhatsAppTemplate;
use App\Services\Audit\AuditLogger;
use App\Services\Contacts\PhoneNormalizer;
use Illuminate\Validation\ValidationException;

/** "Send a test" on the connection page: one template to a number the administrator controls. */
class TestMessageService
{
    public function __construct(private readonly WhatsAppService $wa, private readonly PhoneNormalizer $phones, private readonly AuditLogger $audit) {}

    public function send(WhatsAppAccount $account, string $rawPhone, ?string $region, WhatsAppTemplate $template, array $values): Message
    {
        if ($template->whatsapp_account_id !== $account->id) {
            throw ValidationException::withMessages(['template_id' => 'That template belongs to a different WhatsApp account.']);
        }
        $phone = $this->phones->normalize($rawPhone, $region);
        if (! $phone['ok']) {
            throw ValidationException::withMessages(['to' => PhoneNormalizer::reasonLabel($phone['reason']).'.']);
        }

        try {
            $result = $this->wa->sendTemplateMessage($account, $phone['e164'], $template, $values);
        } catch (TemplateValidationException $e) {
            throw ValidationException::withMessages(['values' => $e->errors]);
        } catch (GraphException $e) {
            throw ValidationException::withMessages(['to' => $e->friendly()]);
        }

        $contact = Contact::firstOrCreate(['phone_e164' => $phone['e164']], ['country' => $phone['country'], 'source' => 'test']);
        $message = Message::create([
            'contact_id' => $contact->id,
            'whatsapp_account_id' => $account->id,
            'template_id' => $template->id,
            'whatsapp_message_id' => $result['wamid'],
            'message_type' => 'template',
            'transport' => $result['transport'],
            'purpose' => 'test',
            'direction' => 'outbound',
            'status' => 'accepted',
        ]);
        $this->audit->log('whatsapp.test_sent', $message, metadata: ['to' => $phone['e164'], 'template' => $template->name, 'transport' => $result['transport']]);

        return $message;
    }
}
