<?php

namespace App\Services\Analytics;

use App\Enums\CampaignStatus;
use App\Models\WhatsAppAccount;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** Every figure is computed from stored records; nothing is estimated or sampled. */
class DashboardStats
{
    public function summary(int $days): array
    {
        $since = Carbon::now()->subDays($days);

        $contacts = DB::table('contacts')->where('status', '!=', 'archived')->count();

        $validOptedIn = DB::table('contacts')
            ->where('status', 'active')
            ->where('consent_status', 'opted_in')
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('suppression_list')->whereColumn('suppression_list.phone_e164', 'contacts.phone_e164'))
            ->count();

        $activeCampaigns = DB::table('campaigns')
            ->whereIn('status', [CampaignStatus::Queued->value, CampaignStatus::Sending->value, CampaignStatus::Paused->value])
            ->count();

        // Mock-mode sends never reached WhatsApp, so they are left out of every figure.
        $outbound = DB::table('messages')
            ->where('direction', 'outbound')
            ->where('transport', 'live')
            ->where('created_at', '>=', $since)
            ->selectRaw("SUM(status IN ('accepted','sent','delivered','read','failed')) AS submitted")
            ->selectRaw("SUM(status IN ('delivered','read')) AS delivered")
            ->selectRaw("SUM(status = 'read') AS read_count")
            ->selectRaw("SUM(status = 'failed') AS failed")
            ->first();

        $replies = DB::table('messages')->where('direction', 'inbound')->where('transport', 'live')->where('created_at', '>=', $since)->count();
        $optOuts = DB::table('suppression_list')->where('reason', 'opt_out')->where('suppressed_at', '>=', $since)->count();

        return [
            'range_days' => $days,
            'total_contacts' => $contacts,
            'valid_opted_in_contacts' => $validOptedIn,
            'active_campaigns' => $activeCampaigns,
            'messages_submitted' => (int) ($outbound->submitted ?? 0),
            'messages_delivered' => (int) ($outbound->delivered ?? 0),
            'messages_read' => (int) ($outbound->read_count ?? 0),
            'messages_failed' => (int) ($outbound->failed ?? 0),
            'customer_replies' => $replies,
            'opt_outs' => $optOuts,
            'messaging_capacity' => $this->capacity(),
        ];
    }

    /** Rolling 24-hour unique-recipient usage per connected account, against the live Meta tier. */
    public function capacity(): array
    {
        $since = Carbon::now()->subDay();

        return WhatsAppAccount::query()->where('connection_status', '!=', 'disconnected')->orderBy('id')->get()->map(function (WhatsAppAccount $account) use ($since) {
            $used = DB::table('messages')
                ->where('whatsapp_account_id', $account->id)
                ->where('direction', 'outbound')
                ->where('message_type', 'template')
                ->where('transport', 'live')
                ->where('created_at', '>=', $since)
                ->distinct()
                ->count('contact_id');
            $limit = $account->dailyRecipientLimit();

            return [
                'whatsapp_account_id' => $account->id,
                'display_phone' => $account->display_phone,
                'messaging_limit' => $account->messaging_limit,
                'used_24h' => $used,
                'remaining_24h' => $limit === null ? null : max(0, $limit - $used),
                'quality_rating' => $account->quality_rating,
            ];
        })->all();
    }
}
