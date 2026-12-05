<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Tag;
use App\Services\Audit\AuditLogger;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class TagController extends Controller
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function index(): JsonResponse
    {
        return ApiResponse::ok(Tag::query()->withCount('contacts')->orderBy('name')->get()
            ->map(fn ($t) => ['id' => $t->id, 'name' => $t->name, 'color' => $t->color, 'contact_count' => $t->contacts_count]));
    }

    public function store(Request $request): JsonResponse
    {
        $tag = Tag::create($request->validate([
            'name' => ['required', 'string', 'max:80', 'unique:tags,name'],
            'color' => ['nullable', 'regex:/^#[0-9a-fA-F]{6}$/'],
        ]));
        $this->audit->log('tag.created', $tag);

        return ApiResponse::ok(['id' => $tag->id, 'name' => $tag->name, 'color' => $tag->color, 'contact_count' => 0], status: 201);
    }

    public function update(Request $request, Tag $tag): JsonResponse
    {
        $tag->update($request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:80', Rule::unique('tags', 'name')->ignore($tag->id)],
            'color' => ['nullable', 'regex:/^#[0-9a-fA-F]{6}$/'],
        ]));
        $this->audit->log('tag.updated', $tag);

        return ApiResponse::ok(['id' => $tag->id, 'name' => $tag->name, 'color' => $tag->color]);
    }

    public function destroy(Tag $tag): JsonResponse
    {
        $this->audit->log('tag.deleted', $tag, metadata: ['name' => $tag->name]);
        $tag->delete();

        return ApiResponse::ok(['deleted' => true]);
    }
}
