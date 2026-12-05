<?php

namespace App\Services\Contacts;

use App\Models\Contact;
use Illuminate\Database\Eloquent\Builder;

/** One filter implementation shared by the list, bulk actions and export, so they always agree. */
class ContactQuery
{
    public const FILTERS = ['q', 'status', 'consent', 'country', 'source', 'group_id', 'tag_id', 'suppressed', 'import_id'];

    public static function rules(): array
    {
        return [
            'q' => ['nullable', 'string', 'max:120'],
            'status' => ['nullable', 'in:active,invalid,archived,all'],
            'consent' => ['nullable', 'in:unknown,opted_in,opted_out'],
            'country' => ['nullable', 'string', 'size:2'],
            'source' => ['nullable', 'string', 'max:60'],
            'group_id' => ['nullable', 'integer'],
            'tag_id' => ['nullable', 'integer'],
            'suppressed' => ['nullable', 'in:0,1'],
            'import_id' => ['nullable', 'integer'],
        ];
    }

    public static function build(array $f): Builder
    {
        $query = Contact::query();

        $status = $f['status'] ?? null;
        if ($status === null || $status === '') {
            $query->where('contacts.status', '!=', 'archived');
        } elseif ($status !== 'all') {
            $query->where('contacts.status', $status);
        }

        if (! empty($f['q'])) {
            $term = trim($f['q']);
            $digits = preg_replace('/\D/', '', $term);
            $query->where(function (Builder $w) use ($term, $digits) {
                $like = '%'.addcslashes($term, '%_\\').'%';
                $w->where('contacts.name', 'like', $like)
                    ->orWhere('contacts.email', 'like', $like)
                    ->orWhere('contacts.company', 'like', $like);
                if (strlen($digits) >= 4) {
                    $w->orWhere('contacts.phone_e164', 'like', '%'.$digits.'%');
                }
            });
        }

        foreach (['consent' => 'consent_status', 'source' => 'source', 'import_id' => 'import_id'] as $key => $column) {
            if (isset($f[$key]) && $f[$key] !== '') {
                $query->where("contacts.$column", $f[$key]);
            }
        }
        if (! empty($f['country'])) {
            $query->where('contacts.country', strtoupper($f['country']));
        }
        if (! empty($f['group_id'])) {
            $query->whereExists(fn ($q) => $q->selectRaw('1')->from('contact_group_members as gm')
                ->whereColumn('gm.contact_id', 'contacts.id')->where('gm.group_id', (int) $f['group_id']));
        }
        if (! empty($f['tag_id'])) {
            $query->whereExists(fn ($q) => $q->selectRaw('1')->from('contact_tag_map as tm')
                ->whereColumn('tm.contact_id', 'contacts.id')->where('tm.tag_id', (int) $f['tag_id']));
        }
        if (isset($f['suppressed']) && $f['suppressed'] !== '') {
            $exists = fn ($q) => $q->selectRaw('1')->from('suppression_list as s')->whereColumn('s.phone_e164', 'contacts.phone_e164');
            $f['suppressed'] === '1' ? $query->whereExists($exists) : $query->whereNotExists($exists);
        }

        return $query;
    }
}
