<?php

namespace Tests\Feature\Campaigns;

use App\Models\WhatsAppAccount;
use App\Models\WhatsAppTemplate;
use App\Services\Campaigns\SendLimiter;
use App\Services\WhatsApp\MockGraph;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\WhatsApp\WhatsAppTestCase;

abstract class CampaignTestCase extends WhatsAppTestCase
{
    protected WhatsAppAccount $account;

    /** @var list<array> payloads sent to the messages endpoint */
    protected array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->account = $this->connectedAccount(['throughput_mps' => 1000]);
        app(SendLimiter::class)->forget($this->account);
        $this->fakeSend();
        foreach (MockGraph::templates() as $t) {
            WhatsAppTemplate::create([
                'whatsapp_account_id' => $this->account->id, 'meta_template_id' => $t['id'], 'name' => $t['name'],
                'language' => $t['language'], 'category' => $t['category'], 'status' => $t['status'],
                'parameter_format' => $t['parameter_format'] ?? 'POSITIONAL', 'components_json' => $t['components'],
            ]);
        }
    }

    protected function tearDown(): void
    {
        app(SendLimiter::class)->forget($this->account);
        parent::tearDown();
    }

    /** @var callable|null returns an error response for a given call, or null to accept it */
    protected $responder = null;

    private bool $faked = false;

    /** Messages endpoint: unique wamid per call; $respond can return an error for a call. */
    protected function fakeSend(?callable $respond = null): void
    {
        $this->sent = [];
        $this->responder = $respond;
        if ($this->faked) {
            return; // the first Http::fake registration stays in force; only the responder changes
        }
        $this->faked = true;
        $this->fakeGraph(['send_response' => function ($request) {
            $this->sent[] = $request->data();
            if ($this->responder && ($r = ($this->responder)($request, count($this->sent)))) {
                return $r;
            }

            return Http::response(['messaging_product' => 'whatsapp', 'contacts' => [['wa_id' => ltrim($request->data()['to'], '+')]], 'messages' => [['id' => 'wamid.'.Str::random(24)]]]);
        }]);
    }

    protected function template(string $name): WhatsAppTemplate
    {
        return WhatsAppTemplate::where('name', $name)->firstOrFail();
    }

    /** Inserts contacts straight into the table (fast). */
    protected function contacts(int $n, array $attrs = [], string $prefix = '+21261'): array
    {
        $ids = [];
        foreach (range(1, $n) as $i) {
            $ids[] = DB::table('contacts')->insertGetId(array_merge([
                'phone_e164' => $prefix.str_pad((string) random_int(0, 9999999), 7, '0', STR_PAD_LEFT),
                'name' => "Contact {$i}", 'country' => 'MA', 'status' => 'active', 'consent_status' => 'opted_in',
                'created_at' => now(), 'updated_at' => now(),
            ], $attrs));
        }

        return $ids;
    }

    protected function group(string $name, array $contactIds): int
    {
        $id = DB::table('contact_groups')->insertGetId(['name' => $name, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('contact_group_members')->insert(array_map(fn ($c) => ['group_id' => $id, 'contact_id' => $c, 'created_at' => now()], $contactIds));

        return $id;
    }

    /** A campaign ready for review: hello_world (no variables) to a group. */
    protected function readyCampaign(array $audience, string $template = 'hello_world', array $mapping = [], array $media = []): array
    {
        $id = $this->postJson('/api/v1/campaigns', ['name' => 'Test campaign'])->assertCreated()->json('data.id');
        $this->patchJson("/api/v1/campaigns/{$id}", [
            'audience' => $audience, 'template_id' => $this->template($template)->id,
            'variable_mapping' => $mapping ?: null, 'media' => $media ?: null,
        ])->assertOk();
        $review = $this->postJson("/api/v1/campaigns/{$id}/preview")->assertOk()->json('data.review');

        return [$id, $review];
    }

    protected function launch(int $id, int $count, string $key = 'launch-key-0000000001')
    {
        return $this->postJson("/api/v1/campaigns/{$id}/launch", ['idempotency_key' => $key, 'confirm' => true, 'confirmed_count' => $count]);
    }

    protected function springMapping(): array
    {
        return [
            'body' => ['1' => ['source' => 'field', 'field' => 'first_name', 'fallback' => 'there'], '2' => ['source' => 'static', 'value' => 'SPRING15']],
            'buttons' => ['0' => ['source' => 'static', 'value' => 'spring']],
        ];
    }
}
