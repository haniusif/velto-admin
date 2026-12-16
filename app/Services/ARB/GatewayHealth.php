<?php

namespace App\Services\ARB;

use App\Services\Notifications\AdminAlerts;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Whether this server can currently reach the bank.
 *
 * In December 2026 the gateway was unreachable for days. Every card booking
 * waited ten seconds and failed, and nobody knew until the payments were
 * analysed by hand. Fed by every gateway call and a scheduled probe, this
 * turns customers away at once and tells the team when it starts and ends.
 *
 * Only connection failures count. A declined card or an error from the bank
 * proves the line is fine.
 */
class GatewayHealth
{
    private const KEY = 'arb.health';

    private const ALERT_KEY = 'arb.health.alerted';

    /** One timeout is a blip; two in a row is an outage. */
    private const THRESHOLD = 2;

    /**
     * "Down" expires unless failures keep confirming it. If the scheduler dies
     * mid-outage, payments must not stay blocked forever on an old verdict.
     */
    private const HOLD_MINUTES = 15;

    public function recordFailure(string $error): void
    {
        $state = $this->state();
        $state['failures']++;
        $state['last_failure_at'] = now()->timestamp;

        $wentDown = $state['down_since'] === null && $state['failures'] >= self::THRESHOLD;
        if ($wentDown) {
            $state['down_since'] = now()->timestamp;
        }

        Cache::put(self::KEY, $state, now()->addDay());

        if ($wentDown) {
            Log::error('[arb] gateway unreachable', ['error' => $error]);

            // A flapping line must not send an SMS every few minutes.
            if (Cache::add(self::ALERT_KEY, true, now()->addHours(6))) {
                AdminAlerts::gatewayDown();
            }
        }
    }

    public function recordSuccess(): void
    {
        $state = $this->state();
        if ($state['failures'] === 0) {
            return;
        }

        Cache::forget(self::KEY);

        if ($state['down_since'] !== null) {
            $minutes = max(1, intdiv(now()->timestamp - $state['down_since'], 60));
            Log::info('[arb] gateway reachable again', ['down_minutes' => $minutes]);

            if (Cache::pull(self::ALERT_KEY)) {
                AdminAlerts::gatewayRestored($minutes);
            }
        }
    }

    public function isDown(): bool
    {
        $state = $this->state();

        return $state['down_since'] !== null
            && $state['last_failure_at'] > now()->subMinutes(self::HOLD_MINUTES)->timestamp;
    }

    /** @return array{failures:int, down_since:?int, last_failure_at:int} */
    private function state(): array
    {
        return Cache::get(self::KEY) ?? ['failures' => 0, 'down_since' => null, 'last_failure_at' => 0];
    }
}
