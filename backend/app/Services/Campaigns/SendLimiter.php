<?php

namespace App\Services\Campaigns;

use App\Models\WhatsAppAccount;
use Illuminate\Contracts\Redis\LimiterTimeoutException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;

/**
 * Two limits per WhatsApp number, shared by every send worker through Redis:
 *
 * 1. Messages per second: the throughput set on the connection page (never above Meta's cap).
 *    Worker count does not grant permission to send faster.
 * 2. Unique recipients per rolling 24 hours: Meta's messaging limit, read live from the account.
 *    A sorted set holds each number messaged with the time; numbers already messaged in the
 *    window don't count again.
 */
class SendLimiter
{
    private const WINDOW = 86400;

    /**
     * Reserves a slot in the 24-hour window.
     *
     * @return array{ok: bool, new: bool, retry_after: int}
     */
    public function reserveRecipient(WhatsAppAccount $account, string $phone): array
    {
        $limit = $account->dailyRecipientLimit();
        if ($limit === 0) {
            return ['ok' => false, 'new' => false, 'retry_after' => 0]; // unknown limit: caller pauses
        }

        $this->seed($account);

        // KEYS[1] window set; ARGV: now, window, limit (-1 = unlimited), member
        $lua = <<<'LUA'
redis.call('ZREMRANGEBYSCORE', KEYS[1], '-inf', tonumber(ARGV[1]) - tonumber(ARGV[2]))
if redis.call('ZSCORE', KEYS[1], ARGV[4]) then return {1, 0, 0} end
local limit = tonumber(ARGV[3])
if limit >= 0 and redis.call('ZCARD', KEYS[1]) >= limit then
  local oldest = redis.call('ZRANGE', KEYS[1], 0, 0, 'WITHSCORES')
  local wait = 60
  if oldest[2] then wait = math.max(1, math.floor(tonumber(oldest[2]) + tonumber(ARGV[2]) - tonumber(ARGV[1]))) end
  return {0, 0, wait}
end
redis.call('ZADD', KEYS[1], ARGV[1], ARGV[4])
redis.call('EXPIRE', KEYS[1], tonumber(ARGV[2]) + 60)
return {1, 1, 0}
LUA;
        [$ok, $new, $wait] = Redis::eval($lua, 1, $this->windowKey($account), time(), self::WINDOW, $limit ?? -1, $phone);

        return ['ok' => (bool) $ok, 'new' => (bool) $new, 'retry_after' => (int) $wait];
    }

    /** Gives the slot back when Meta did not accept the message. */
    public function releaseRecipient(WhatsAppAccount $account, string $phone): void
    {
        Redis::zrem($this->windowKey($account), $phone);
    }

    /** Unique recipients messaged in the last 24 hours. */
    public function usedInWindow(WhatsAppAccount $account): int
    {
        $this->seed($account);
        $key = $this->windowKey($account);
        Redis::zremrangebyscore($key, '-inf', time() - self::WINDOW);

        return (int) Redis::zcard($key);
    }

    /**
     * Waits (up to $blockSeconds) for a per-second slot, then runs $send.
     *
     * @return mixed the callback's result, or null when no slot came free in time
     */
    public function throttle(WhatsAppAccount $account, callable $send, int $blockSeconds = 2): mixed
    {
        $mps = max(1, (int) $account->throughput_mps);
        try {
            return Redis::throttle('wa-send:'.$account->id)->allow($mps)->every(1)->block($blockSeconds)->then($send);
        } catch (LimiterTimeoutException) {
            return null;
        }
    }

    public function forget(WhatsAppAccount $account): void
    {
        Redis::del($this->windowKey($account), $this->windowKey($account).':seeded');
    }

    /**
     * After a Redis restart or on first use, rebuild the window from messages already sent,
     * so a restart never resets the count Meta is still holding.
     */
    private function seed(WhatsAppAccount $account): void
    {
        $key = $this->windowKey($account);
        if (! Redis::set($key.':seeded', '1', 'EX', self::WINDOW, 'NX')) {
            return;
        }
        DB::table('messages as m')->join('contacts as c', 'c.id', '=', 'm.contact_id')
            ->where('m.whatsapp_account_id', $account->id)->where('m.direction', 'outbound')->where('m.transport', 'live')
            ->where('m.created_at', '>=', now()->subSeconds(self::WINDOW))
            ->groupBy('c.phone_e164')->selectRaw('c.phone_e164 as phone, MIN(m.created_at) as first_at')
            ->orderBy('c.phone_e164')
            ->chunk(2000, function ($rows) use ($key) {
                $args = [];
                foreach ($rows as $r) {
                    $args[] = strtotime($r->first_at.' UTC');
                    $args[] = $r->phone;
                }
                if ($args) {
                    Redis::zadd($key, 'NX', ...$args);
                }
            });
        Redis::expire($key, self::WINDOW + 60);
    }

    private function windowKey(WhatsAppAccount $account): string
    {
        return 'wa-recipients-24h:'.$account->id;
    }
}
