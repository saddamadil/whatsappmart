<?php

namespace App\Services\Contacts;

use App\Enums\ConsentStatus;
use App\Models\Contact;
use App\Models\ContactConsent;
use App\Models\Suppression;
use App\Services\Audit\AuditLogger;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * The only writer of consent. History is append-only: each change adds a row and closes
 * (revoked_at) the previous open row. contacts.consent_status mirrors the latest row.
 */
class ConsentService
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function record(Contact $contact, ConsentStatus $status, string $source, ?string $text = null, ?string $evidence = null, ?Carbon $capturedAt = null): ContactConsent
    {
        if ($status === ConsentStatus::Unknown) {
            throw new RuntimeException('Consent can only be recorded as opted in or opted out.');
        }

        return DB::transaction(function () use ($contact, $status, $source, $text, $evidence, $capturedAt) {
            $contact = Contact::query()->lockForUpdate()->findOrFail($contact->id);
            $at = $capturedAt ?? now();

            if ($status === ConsentStatus::OptedIn) {
                $suppression = Suppression::where('phone_e164', $contact->phone_e164)->first();
                if ($suppression && $suppression->reason !== 'opt_out') {
                    throw new SuppressedException($suppression->reason);
                }
                // A fresh, evidenced opt-in lifts an earlier opt-out suppression.
                $suppression?->delete();
            }

            ContactConsent::where('contact_id', $contact->id)->whereNull('revoked_at')->update(['revoked_at' => $at]);

            $row = ContactConsent::create([
                'contact_id' => $contact->id,
                'consent_status' => $status,
                'consent_source' => $source,
                'consent_text' => $text,
                'evidence_reference' => $evidence,
                'recorded_by' => auth()->id(),
                'captured_at' => $at,
            ]);

            $contact->forceFill(['consent_status' => $status])->save();

            if ($status === ConsentStatus::OptedOut) {
                Suppression::firstOrCreate(
                    ['phone_e164' => $contact->phone_e164],
                    ['reason' => 'opt_out', 'source' => $source, 'suppressed_at' => $at],
                );
            }

            $this->audit->log('consent.'.$status->value, $contact, metadata: ['source' => $source, 'evidence' => $evidence]);

            return $row;
        });
    }
}
