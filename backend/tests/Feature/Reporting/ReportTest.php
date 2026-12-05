<?php

namespace Tests\Feature\Reporting;

use App\Jobs\GenerateCampaignReportJob;
use App\Models\Campaign;
use App\Services\Analytics\ReportService;
use App\Services\WhatsApp\InboundProcessor;
use App\Services\WhatsApp\StatusProcessor;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Campaigns\CampaignTestCase;

class ReportTest extends CampaignTestCase
{
    /** Live campaign of 4: 3 accepted (2 delivered, 1 read), 1 refused by Meta; one reply, one opt-out. */
    private function finishedCampaign(): Campaign
    {
        $this->fakeSend(fn ($req, $n) => $n === 4 ? Http::response(['error' => ['message' => 'Not on WhatsApp', 'code' => 131026]], 400) : null);
        $ids = $this->contacts(4);
        $g = $this->group('G', $ids);
        [$id] = $this->readyCampaign(['group_ids' => [$g]]);
        $this->launch($id, 4)->assertStatus(202);
        $wamids = DB::table('messages')->where('campaign_id', $id)->orderBy('id')->pluck('whatsapp_message_id');
        $st = app(StatusProcessor::class);
        $st->apply(['id' => $wamids[0], 'status' => 'delivered', 'timestamp' => now()->timestamp]);
        $st->apply(['id' => $wamids[1], 'status' => 'read', 'timestamp' => now()->timestamp]);
        $st->apply(['id' => $wamids[2], 'status' => 'failed', 'timestamp' => now()->timestamp, 'errors' => [['code' => 131049, 'title' => 'Not delivered']]]);
        $phone = fn ($i) => ltrim(DB::table('contacts')->where('id', $ids[$i])->value('phone_e164'), '+');
        $in = app(InboundProcessor::class);
        $in->handle($this->account, ['from' => $phone(0), 'id' => 'wamid.R1', 'timestamp' => (string) now()->timestamp, 'type' => 'text', 'text' => ['body' => 'Thanks']]);
        $in->handle($this->account, ['from' => $phone(1), 'id' => 'wamid.R2', 'timestamp' => (string) now()->timestamp, 'type' => 'text', 'text' => ['body' => 'STOP']]);

        return Campaign::find($id);
    }

    public function test_overview_rates_failures_and_comparison(): void
    {
        $c = $this->finishedCampaign();
        $this->assertSame('PARTIALLY_COMPLETED', $c->status->value);

        $r = $this->getJson('/api/v1/reports/overview')->assertOk()->json('data');
        $this->assertSame(['submitted' => 3, 'delivered' => 2, 'read' => 1, 'failed' => 1, 'not_sent' => 1, 'replies' => 2, 'opt_outs' => 1], $r['totals']);
        $this->assertEquals(['delivered' => 66.7, 'read' => 33.3, 'failed' => 33.3], $r['rates']);
        $this->assertCount(30, $r['daily']);
        $this->assertSame(3, end($r['daily'])['sent']);
        $this->assertSame('131049', $r['failures'][0]['code']);

        $row = $r['campaigns'][0];
        $this->assertSame($c->id, $row['id']);
        $this->assertSame([3, 2, 1, 2, 1, 1], [$row['submitted'], $row['delivered'], $row['read'], $row['failed'], $row['replies'], $row['opt_outs']]);
        $this->assertEquals(50.0, $row['failed_rate']); // 2 of 4 recipients

        $this->getJson('/api/v1/dashboard/campaign-performance')->assertOk()->assertJsonPath('data.0.id', $c->id);
        $this->getJson('/api/v1/reports/overview?from=2026-01-01&to=2025-01-01')->assertStatus(422);
    }

    public function test_mock_runs_are_left_out_unless_asked(): void
    {
        $c = $this->finishedCampaign();
        $c->forceFill(['is_mock' => true])->save();
        DB::table('messages')->where('campaign_id', $c->id)->update(['transport' => 'mock']);

        $r = $this->getJson('/api/v1/reports/overview')->json('data');
        $this->assertSame(0, $r['totals']['submitted']);
        $this->assertSame([], $r['campaigns']);
        $this->assertSame(1, $r['mock_campaigns']);
        $this->assertSame(3, $this->getJson('/api/v1/reports/overview?include_mock=1')->json('data.totals.submitted'));
    }

    public function test_final_report_recomputes_counters_from_messages(): void
    {
        $c = $this->finishedCampaign();
        $c->forceFill(['delivered_count' => 99, 'read_count' => 42])->save(); // simulate drift
        (new GenerateCampaignReportJob($c->id))->handle(app(ReportService::class));
        $c->refresh();
        $this->assertSame(2, $c->delivered_count);
        $this->assertSame(1, $c->read_count);
        $this->assertEquals(['snapshot' => 4, 'skipped' => 0, 'cancelled' => 0, 'submitted' => 3, 'delivered' => 2, 'read' => 1, 'failed_after_submit' => 1, 'not_sent' => 1, 'replied' => 1, 'opt_outs' => 1], $c->report_json);
    }

    public function test_exports(): void
    {
        $c = $this->finishedCampaign();
        $csv = $this->get('/api/v1/reports/export')->assertOk()->streamedContent();
        $this->assertStringContainsString('campaign,status,template', $csv);
        $this->assertStringContainsString('"Test campaign",PARTIALLY_COMPLETED,hello_world,UTILITY', $csv);
        $this->assertStringNotContainsString('+2126', $csv); // aggregates only

        // Exports with phone numbers need the password again.
        $this->getJson("/api/v1/campaigns/{$c->id}/export")->assertStatus(423);
        $this->getJson('/api/v1/messages/export')->assertStatus(423);
        $this->postJson('/api/v1/auth/confirm-password', ['password' => 'password'])->assertOk();
        $rows = array_filter(explode("\n", trim($this->get("/api/v1/campaigns/{$c->id}/export")->assertOk()->streamedContent())));
        $this->assertCount(5, $rows);
        $this->assertStringContainsString('read', implode("\n", $rows));
        $this->assertStringContainsString('131026', implode("\n", $rows));
        $msgs = $this->get('/api/v1/messages/export?direction=inbound')->assertOk()->streamedContent();
        $this->assertCount(3, array_filter(explode("\n", trim($msgs)))); // header + 2 replies
        $this->assertDatabaseHas('audit_logs', ['action' => 'campaign.exported']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'messages.exported']);
    }

    public function test_message_history_filters_and_detail(): void
    {
        $c = $this->finishedCampaign();
        $this->getJson('/api/v1/messages')->assertOk()->assertJsonPath('meta.total', 5);
        $this->getJson("/api/v1/messages?campaign_id={$c->id}&status=failed")->assertJsonPath('meta.total', 1);
        $this->getJson('/api/v1/messages?direction=inbound')->assertJsonPath('meta.total', 2);

        $id = DB::table('messages')->where('campaign_id', $c->id)->where('status', 'read')->value('id');
        $d = $this->getJson("/api/v1/messages/{$id}")->assertOk()->json('data');
        $this->assertSame('Test campaign', $d['campaign']['name']);
        $this->assertSame(['read'], array_column($d['events'], 'type'));
        $this->assertStringContainsString('Welcome and congratulations', $d['content']);
    }

    public function test_overview_stays_fast_on_100k_messages(): void
    {
        $contact = $this->contacts(1)[0];
        $rows = [];
        $now = now();
        for ($i = 0; $i < 100000; $i++) {
            $at = $now->copy()->subMinutes($i % 40000)->toDateTimeString();
            $rows[] = ['contact_id' => $contact, 'whatsapp_account_id' => $this->account->id, 'message_type' => 'template', 'direction' => 'outbound',
                'purpose' => 'campaign', 'transport' => 'live', 'status' => ['delivered', 'read', 'failed', 'sent'][$i % 4],
                'delivered_at' => $i % 4 < 2 ? $at : null, 'read_at' => $i % 4 === 1 ? $at : null, 'error_code' => $i % 4 === 2 ? '131049' : null,
                'created_at' => $at, 'updated_at' => $at];
            if (count($rows) === 5000) {
                DB::table('messages')->insert($rows);
                $rows = [];
            }
        }
        $start = microtime(true);
        $r = $this->getJson('/api/v1/reports/overview')->assertOk()->json('data');
        $secs = microtime(true) - $start;
        $this->assertSame(100000, $r['totals']['submitted']);
        $this->assertSame(50000, $r['totals']['delivered']);
        $this->assertLessThan(5, $secs, "Overview took {$secs}s");
        fwrite(STDERR, sprintf("\n  report overview on 100,000 messages: %.2fs\n", $secs));
    }
}
