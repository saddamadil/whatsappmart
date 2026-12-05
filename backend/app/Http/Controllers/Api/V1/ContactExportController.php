<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\Audit\AuditLogger;
use App\Services\Contacts\ContactQuery;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Streams matching contacts as CSV without loading them into memory.
 * Access control: signed-in administrator who re-entered the password in the last 10 minutes
 * (route middleware password.confirm); every export is written to the audit log.
 */
class ContactExportController extends Controller
{
    private const COLUMNS = ['phone', 'name', 'email', 'company', 'industry', 'product_interest', 'city', 'state', 'country', 'source', 'status', 'consent_status', 'suppressed', 'groups', 'tags', 'created_at'];

    public function __invoke(Request $request, AuditLogger $audit): StreamedResponse
    {
        $filters = $request->validate(ContactQuery::rules());
        $query = ContactQuery::build($filters)
            ->select('contacts.id', 'contacts.phone_e164', 'contacts.name', 'contacts.email', 'contacts.company', 'contacts.industry', 'contacts.product_interest', 'contacts.city', 'contacts.state', 'contacts.country', 'contacts.source', 'contacts.status', 'contacts.consent_status', 'contacts.created_at')
            ->selectRaw('EXISTS(SELECT 1 FROM suppression_list s WHERE s.phone_e164 = contacts.phone_e164) AS is_suppressed')
            ->selectRaw('(SELECT GROUP_CONCAT(g.name ORDER BY g.name SEPARATOR "; ") FROM contact_group_members gm JOIN contact_groups g ON g.id = gm.group_id WHERE gm.contact_id = contacts.id) AS group_names')
            ->selectRaw('(SELECT GROUP_CONCAT(t.name ORDER BY t.name SEPARATOR "; ") FROM contact_tag_map tm JOIN tags t ON t.id = tm.tag_id WHERE tm.contact_id = contacts.id) AS tag_names');

        $count = (clone $query)->toBase()->getCountForPagination();
        $audit->log('contacts.exported', 'Contact', metadata: ['filters' => $filters, 'count' => $count]);

        $filename = 'contacts-'.now()->format('Ymd-His').'.csv';

        return response()->streamDownload(function () use ($query) {
            DB::connection()->disableQueryLog();
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // UTF-8 BOM so Excel shows Arabic and accented names correctly
            fputcsv($out, self::COLUMNS, escape: '');
            $query->lazyById(2000, 'contacts.id', 'id')->each(function ($c) use ($out) {
                fputcsv($out, array_map([self::class, 'safe'], [
                    $c->phone_e164, $c->name, $c->email, $c->company, $c->industry, $c->product_interest, $c->city, $c->state,
                    $c->country, $c->source, $c->status?->value, $c->consent_status?->value, $c->is_suppressed ? 'yes' : 'no',
                    $c->group_names, $c->tag_names, $c->created_at?->toIso8601String(),
                ]), escape: '');
            });
            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'no-store']);
    }

    /** Neutralizes spreadsheet formulas (CSV injection). Phone numbers keep their leading +. */
    public static function safe(mixed $value): string
    {
        $value = (string) ($value ?? '');
        if ($value !== '' && in_array($value[0], ['=', '-', '@', "\t", "\r"], true)) {
            return "'".$value;
        }
        if ($value !== '' && $value[0] === '+' && ! preg_match('/^\+\d+$/', $value)) {
            return "'".$value;
        }

        return $value;
    }
}
