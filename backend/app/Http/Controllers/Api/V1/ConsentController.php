<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\ConsentStatus;
use App\Http\Controllers\Controller;
use App\Models\Contact;
use App\Services\Contacts\ConsentService;
use App\Services\Contacts\SuppressedException;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class ConsentController extends Controller
{
    public function __construct(private readonly ConsentService $consent) {}

    public function store(Request $request, Contact $contact): JsonResponse
    {
        $data = $request->validate([
            'status' => ['required', 'in:opted_in,opted_out'],
            'source' => ['required', 'string', 'max:60'],
            // An opt-in must be provable: the wording agreed to, and where the proof is kept.
            'text' => ['required_if:status,opted_in', 'nullable', 'string', 'max:2000'],
            'evidence' => ['required_if:status,opted_in', 'nullable', 'string', 'max:255'],
            'captured_at' => ['nullable', 'date', 'before_or_equal:now'],
        ], [
            'text.required_if' => 'Enter the consent wording the contact agreed to.',
            'evidence.required_if' => 'Enter where the proof is kept (form submission ID, message ID, file name).',
        ]);

        try {
            $row = $this->consent->record(
                $contact,
                ConsentStatus::from($data['status']),
                $data['source'],
                $data['text'] ?? null,
                $data['evidence'] ?? null,
                isset($data['captured_at']) ? Carbon::parse($data['captured_at']) : null,
            );
        } catch (SuppressedException $e) {
            return ApiResponse::error($e->getMessage(), 409);
        }

        return ApiResponse::ok(['id' => $row->id, 'status' => $row->consent_status->value], status: 201);
    }
}
