<?php

namespace App\Services\Contacts;

use App\Models\Contact;
use App\Models\ContactCustomValue;
use App\Models\CustomField;
use App\Services\Audit\AuditLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ContactService
{
    public function __construct(private readonly PhoneNormalizer $phones, private readonly AuditLogger $audit) {}

    /** Normalizes a phone for create/update and fails validation with a readable reason. */
    public function normalizedPhone(string $raw, ?string $region, ?int $ignoreId = null): array
    {
        $result = $this->phones->normalize($raw, $region);
        if (! $result['ok']) {
            throw ValidationException::withMessages(['phone' => PhoneNormalizer::reasonLabel($result['reason']).'.']);
        }

        $existing = Contact::where('phone_e164', $result['e164'])->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))->first();
        if ($existing) {
            throw ValidationException::withMessages(['phone' => "A contact with {$result['e164']} already exists (#{$existing->id})."]);
        }

        return $result;
    }

    public function create(array $data): Contact
    {
        $phone = $this->normalizedPhone($data['phone'], $data['region'] ?? null);

        return DB::transaction(function () use ($data, $phone) {
            $contact = Contact::create($this->attributes($data) + [
                'phone_e164' => $phone['e164'],
                'country' => $this->country($data['country'] ?? null, $phone['country']),
                'source' => $data['source'] ?? 'manual',
            ]);
            $this->syncRelations($contact, $data);
            $this->audit->log('contact.created', $contact);

            return $contact->refresh();
        });
    }

    public function update(Contact $contact, array $data): Contact
    {
        return DB::transaction(function () use ($contact, $data) {
            $attrs = $this->attributes($data);
            if (array_key_exists('phone', $data)) {
                $phone = $this->normalizedPhone($data['phone'], $data['region'] ?? null, $contact->id);
                $attrs['phone_e164'] = $phone['e164'];
                $attrs['country'] = $this->country($data['country'] ?? null, $phone['country']);
            } elseif (array_key_exists('country', $data)) {
                $attrs['country'] = $data['country'] ? strtoupper($data['country']) : null;
            }
            if (array_key_exists('status', $data)) {
                $attrs['status'] = $data['status'];
            }
            $contact->fill($attrs)->save();
            $this->syncRelations($contact, $data);
            $this->audit->log('contact.updated', $contact, metadata: ['fields' => array_keys($data)]);

            return $contact;
        });
    }

    private function attributes(array $data): array
    {
        $fields = ['name', 'email', 'company', 'industry', 'product_interest', 'city', 'state', 'source'];

        return array_intersect_key($data, array_flip($fields));
    }

    private function country(?string $given, ?string $fromPhone): ?string
    {
        return $given ? strtoupper($given) : $fromPhone;
    }

    private function syncRelations(Contact $contact, array $data): void
    {
        if (array_key_exists('group_ids', $data)) {
            $contact->groups()->sync($data['group_ids'] ?? []);
        }
        if (array_key_exists('tag_ids', $data)) {
            $contact->tags()->sync($data['tag_ids'] ?? []);
        }
        if (! empty($data['custom_fields']) && is_array($data['custom_fields'])) {
            $fields = CustomField::whereIn('field_key', array_keys($data['custom_fields']))->get()->keyBy('field_key');
            foreach ($data['custom_fields'] as $key => $value) {
                $field = $fields[$key] ?? null;
                if (! $field) {
                    throw ValidationException::withMessages(["custom_fields.$key" => "Unknown custom field \"$key\"."]);
                }
                $value = CustomFieldValue::clean($field, $value);
                if ($value === null) {
                    ContactCustomValue::where(['contact_id' => $contact->id, 'custom_field_id' => $field->id])->delete();
                } else {
                    ContactCustomValue::updateOrCreate(['contact_id' => $contact->id, 'custom_field_id' => $field->id], ['value' => $value]);
                }
            }
        }
    }
}
