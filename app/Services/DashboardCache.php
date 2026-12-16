<?php

namespace App\Services;

use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;

final class DashboardCache
{
    /** Fixed keys also bound file-cache growth. Always check the full range before reusing a slot. */
    public static function remember(string $key, string $scope, Closure $load, int $seconds = 5): array
    {
        $key = 'admin:dashboard:v2:' . $key;
        $read = static function () use ($key, $scope) {
            $cached = Cache::get($key);
            return ($cached['scope'] ?? null) === $scope ? $cached['data'] : null;
        };
        if (($hit = $read()) !== null) {
            return $hit;
        }

        // Only one dashboard computes a cold snapshot. Don't block a poll behind a stalled worker.
        $lock = Cache::lock($key . ':refresh', 10);
        try {
            $lock->betweenBlockedAttemptsSleepFor(25)->block(2);
        } catch (LockTimeoutException) {
            return $read() ?? $load();
        }
        try {
            if (($hit = $read()) !== null) {
                return $hit;
            }
            $expires = now()->addSeconds($seconds);
            $data = $load();
            Cache::put($key, compact('scope', 'data'), $expires);
            return $data;
        } finally {
            $lock->release();
        }
    }
}
