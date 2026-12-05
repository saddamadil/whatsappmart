<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\ContactGroup;
use App\Services\Audit\AuditLogger;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class GroupController extends Controller
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function index(): JsonResponse
    {
        $groups = ContactGroup::query()
            ->withCount(['contacts as member_count' => fn ($q) => $q->where('contacts.status', '!=', 'archived')])
            ->orderBy('name')
            ->get()
            ->map(fn ($g) => $this->present($g));

        return ApiResponse::ok($groups);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120', 'unique:contact_groups,name'],
            'description' => ['nullable', 'string', 'max:1000'],
        ]);
        $group = ContactGroup::create($data);
        $this->audit->log('group.created', $group);

        return ApiResponse::ok($this->present($group->loadCount('contacts as member_count')), status: 201);
    }

    public function update(Request $request, ContactGroup $group): JsonResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:120', Rule::unique('contact_groups', 'name')->ignore($group->id)],
            'description' => ['nullable', 'string', 'max:1000'],
        ]);
        $group->update($data);
        $this->audit->log('group.updated', $group);

        return ApiResponse::ok($this->present($group->loadCount('contacts as member_count')));
    }

    /** Deleting a group removes the memberships only; contacts are untouched. */
    public function destroy(ContactGroup $group): JsonResponse
    {
        $this->audit->log('group.deleted', $group, metadata: ['name' => $group->name]);
        $group->delete();

        return ApiResponse::ok(['deleted' => true]);
    }

    public function addMembers(Request $request, ContactGroup $group): JsonResponse
    {
        $data = $request->validate(['contact_ids' => ['required', 'array', 'max:1000'], 'contact_ids.*' => ['integer', 'exists:contacts,id']]);
        $added = DB::table('contact_group_members')->insertOrIgnore(
            array_map(fn ($id) => ['group_id' => $group->id, 'contact_id' => $id, 'created_at' => now()], array_unique($data['contact_ids'])),
        );

        return ApiResponse::ok(['added' => $added]);
    }

    public function removeMembers(Request $request, ContactGroup $group): JsonResponse
    {
        $data = $request->validate(['contact_ids' => ['required', 'array', 'max:1000'], 'contact_ids.*' => ['integer']]);
        $removed = DB::table('contact_group_members')->where('group_id', $group->id)->whereIn('contact_id', $data['contact_ids'])->delete();

        return ApiResponse::ok(['removed' => $removed]);
    }

    private function present(ContactGroup $g): array
    {
        return ['id' => $g->id, 'name' => $g->name, 'description' => $g->description, 'member_count' => (int) ($g->member_count ?? 0), 'created_at' => $g->created_at?->toIso8601String()];
    }
}
