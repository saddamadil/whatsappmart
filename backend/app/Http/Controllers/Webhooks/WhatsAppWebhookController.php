<?php

namespace App\Http\Controllers\Webhooks;

use App\Http\Controllers\Controller;
use App\Models\SystemLog;
use App\Services\WhatsApp\WhatsAppService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * GET  /webhooks/whatsapp: Meta's subscription handshake (hub.mode / hub.verify_token / hub.challenge).
 * POST /webhooks/whatsapp: signature-checked, stored once, queued, answered with 200 immediately.
 */
class WhatsAppWebhookController extends Controller
{
    public function __construct(private readonly WhatsAppService $wa) {}

    public function verify(Request $request): Response
    {
        // PHP turns "hub.mode" into "hub_mode" in the query string.
        $challenge = $this->wa->verifyWebhook($request->query('hub_mode'), $request->query('hub_verify_token'), $request->query('hub_challenge'));

        return $challenge !== null
            ? response($challenge, 200)->header('Content-Type', 'text/plain')
            : response('Forbidden', 403);
    }

    public function receive(Request $request): Response
    {
        $raw = $request->getContent();

        if (! $this->wa->signatureIsValid($raw, $request->header('X-Hub-Signature-256'))) {
            SystemLog::create(['level' => 'warning', 'event' => 'whatsapp.webhook_bad_signature', 'context_json' => [
                'ip' => $request->ip(), 'has_header' => $request->hasHeader('X-Hub-Signature-256'), 'bytes' => strlen($raw),
                'app_secret_configured' => (string) config('whatsapp.app_secret') !== '',
            ]]);

            return response('Invalid signature', 401);
        }

        try {
            $this->wa->processWebhook($raw);
        } catch (\RuntimeException) {
            return response('Bad payload', 400);
        }

        return response('EVENT_RECEIVED', 200);
    }
}
