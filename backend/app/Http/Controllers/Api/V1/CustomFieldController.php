<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\CustomField;
use App\Services\Audit\AuditLogger;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CustomFieldController extends Controller
{
    private const RESERVED = ['phone', 'phone_e164', 'name', 'email', 'company', 'industry', 'product_interest', 'city', 'state', 'country', 'source', 'status', 'tags', 'consent', 'consent_status'];

    public function __construct(private readonly AuditLogger $audit) {}

    public function index(): JsonResponse
    {
        return ApiResponse::ok(CustomField::orderBy('field_label')->get()->map(fn ($f) => $this->present($f)));
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'field_key' => ['required', 'string', 'max:64', 'regex:/^[a-z][a-z0-9_]*$/', 'unique:custom_fields,field_key', 'not_in:'.implode(',', self::RESERVED)],
            'field_label' => ['required', 'string', 'max:120'],
            'field_type' => ['required', 'in:text,number,date,boolean,select'],
            'options' => ['required_if:field_type,select', 'nullable', 'array', 'max:100'],
            'options.*' => ['string', 'max:120', 'distinct'],
        ], ['field_key.regex' => 'Use lowercase letters, numbers and underscores, starting with a letter (e.g. order_count).']);

        $field = CustomField::create([
            'field_key' => $data['field_key'], 'field_label' => $data['field_label'], 'field_type' => $data['field_type'],
            'options_json' => $data['field_type'] === 'select' ? array_values($data['options']) : null,
        ]);
        $this->audit->log('custom_field.created', $field);

        return ApiResponse::ok($this->present($field), status: 201);
    }

    /** The key and type are fixed after creation because stored values and templates depend on them. */
    public function update(Request $request, CustomField $customField): JsonResponse
    {
        $data = $request->validate([
            'field_label' => ['sometimes', 'required', 'string', 'max:120'],
            'options' => ['sometimes', 'array', 'max:100'],
            'options.*' => ['string', 'max:120', 'distinct'],
        ]);
        $customField->field_label = $data['field_label'] ?? $customField->field_label;
        if ($customField->field_type === 'select' && isset($data['options'])) {
            $customField->options_json = array_values($data['options']);
        }
        $customField->save();
        $this->audit->log('custom_field.updated', $customField);

        return ApiResponse::ok($this->present($customField));
    }

    public function destroy(CustomField $customField): JsonResponse
    {
        $this->audit->log('custom_field.deleted', $customField, metadata: ['key' => $customField->field_key]);
        $customField->delete();

        return ApiResponse::ok(['deleted' => true]);
    }

    private function present(CustomField $f): array
    {
        return ['id' => $f->id, 'field_key' => $f->field_key, 'field_label' => $f->field_label, 'field_type' => $f->field_type, 'options' => $f->options_json ?? []];
    }
}
