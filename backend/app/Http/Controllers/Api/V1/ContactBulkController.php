<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\Audit\AuditLogger;
use App\Services\Contacts\ContactQuery;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Bulk actions on selected ids, or on every contact matching the current filters (chunked). */
class ContactBulkController extends Controller
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function __invoke(Request $request): JsonResponse
    {
        $data = $request->validate([
            'action' => ['required', 'in:add_to_group,remove_from_group,add_tags,remove_tags,archive,restore'],
            'ids' => ['required_without:all_matching', 'array', 'max:1000'],
            'ids.*' => ['integer'],
            'all_matching' => ['sometimes', 'boolean'],
            'filters' => ['sometimes', 'array'],
            'group_id' => ['required_if:action,add_to_group,remove_from_group', 'nullable', 'integer', 'exists:contact_groups,id'],
            'tag_ids' => ['required_if:action,add_tags,remove_tags', 'nullable', 'array'],
            'tag_ids.*' => ['integer', 'exists:tags,id'],
        ]);

        $query = ! empty($data['all_matching'])
            ? ContactQuery::build(validator($data['filters'] ?? [], ContactQuery::rules())->validate())
            : ContactQuery::build(['status' => 'all'])->whereIn('contacts.id', $data['ids']);

        $affected = 0;
        $query->select('contacts.id')->chunkById(1000, function ($rows) use ($data, &$affected) {
            $ids = $rows->pluck('id')->all();
            $affected += count($ids);
            $now = now();
            match ($data['action']) {
                'add_to_group' => DB::table('contact_group_members')->insertOrIgnore(array_map(fn ($id) => ['group_id' => $data['group_id'], 'contact_id' => $id, 'created_at' => $now], $ids)),
                'remove_from_group' => DB::table('contact_group_members')->where('group_id', $data['group_id'])->whereIn('contact_id', $ids)->delete(),
                'add_tags' => DB::table('contact_tag_map')->insertOrIgnore(collect($ids)->crossJoin($data['tag_ids'])->map(fn ($p) => ['contact_id' => $p[0], 'tag_id' => $p[1]])->all()),
                'remove_tags' => DB::table('contact_tag_map')->whereIn('contact_id', $ids)->whereIn('tag_id', $data['tag_ids'])->delete(),
                'archive' => DB::table('contacts')->whereIn('id', $ids)->update(['status' => 'archived', 'updated_at' => $now]),
                'restore' => DB::table('contacts')->whereIn('id', $ids)->where('status', 'archived')->update(['status' => 'active', 'updated_at' => $now]),
            };
        }, 'contacts.id', 'id');

        $this->audit->log('contacts.bulk_'.$data['action'], 'Contact', metadata: [
            'count' => $affected, 'group_id' => $data['group_id'] ?? null, 'tag_ids' => $data['tag_ids'] ?? null,
            'all_matching' => (bool) ($data['all_matching'] ?? false), 'filters' => $data['filters'] ?? null,
        ]);

        return ApiResponse::ok(['affected' => $affected]);
    }
}
