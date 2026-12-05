<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\WhatsAppAccount;
use App\Models\WhatsAppTemplate;
use App\Services\Audit\AuditLogger;
use App\Services\WhatsApp\GraphException;
use App\Services\WhatsApp\TemplateMessageBuilder;
use App\Services\WhatsApp\WhatsAppService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TemplateController extends Controller
{
    public function __construct(private readonly TemplateMessageBuilder $builder) {}

    public function index(Request $request): JsonResponse
    {
        $f = $request->validate([
            'status' => ['nullable', 'string', 'max:30'],
            'category' => ['nullable', 'in:MARKETING,UTILITY,AUTHENTICATION'],
            'q' => ['nullable', 'string', 'max:100'],
            'whatsapp_account_id' => ['nullable', 'integer'],
        ]);
        $templates = WhatsAppTemplate::query()
            ->when($f['status'] ?? null, fn ($q, $s) => $q->where('status', strtoupper($s)))
            ->when(! isset($f['status']), fn ($q) => $q->where('status', '!=', 'DELETED'))
            ->when($f['category'] ?? null, fn ($q, $c) => $q->where('category', $c))
            ->when($f['q'] ?? null, fn ($q, $t) => $q->where('name', 'like', '%'.addcslashes($t, '%_\\').'%'))
            ->when($f['whatsapp_account_id'] ?? null, fn ($q, $id) => $q->where('whatsapp_account_id', $id))
            ->orderByRaw("FIELD(status, 'APPROVED', 'PENDING', 'PAUSED', 'REJECTED', 'DISABLED', 'DELETED')")
            ->orderBy('name')
            ->get();

        return ApiResponse::ok($templates->map(fn ($t) => $this->present($t)));
    }

    public function show(WhatsAppTemplate $template): JsonResponse
    {
        return ApiResponse::ok($this->present($template) + [
            'components' => $template->components_json,
            'preview' => $this->builder->render($template, []),
        ]);
    }

    public function sync(WhatsAppService $wa, AuditLogger $audit): JsonResponse
    {
        $results = [];
        foreach (WhatsAppAccount::with('credential')->where('connection_status', 'connected')->get() as $account) {
            try {
                $results[] = ['account' => $account->display_phone] + $wa->syncTemplates($account);
            } catch (GraphException $e) {
                $results[] = ['account' => $account->display_phone, 'error' => $e->friendly()];
            }
        }
        if (! $results) {
            return ApiResponse::error('Connect a WhatsApp number first.', 409);
        }
        $audit->log('templates.synced', 'WhatsAppTemplate', metadata: ['results' => $results]);

        return ApiResponse::ok($results);
    }

    private function present(WhatsAppTemplate $t): array
    {
        $body = collect($t->components_json)->firstWhere('type', 'BODY')['text'] ?? '';

        return [
            'id' => $t->id,
            'whatsapp_account_id' => $t->whatsapp_account_id,
            'name' => $t->name,
            'language' => $t->language,
            'category' => $t->category,
            'status' => $t->status,
            'quality' => $t->quality_status,
            'parameter_format' => $t->parameter_format,
            'rejected_reason' => $t->rejected_reason,
            'body_excerpt' => mb_substr($body, 0, 160),
            'requirements' => $this->builder->requirements($t),
            'last_synced_at' => $t->last_synced_at?->toIso8601String(),
        ];
    }
}
