<?php

namespace App\Services;

use App\Models\Log;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class DashboardLogStatistics
{
    private const GENERATION = 'admin:dashboard:log-generation';

    public static function get(): array
    {
        $generation = Cache::get(self::GENERATION, 'initial');
        return DashboardCache::remember('logs', $generation, function () use ($generation) {
            // Recount the recent tail each poll, including IDs still being committed concurrently.
            [$through, $counts] = DashboardCache::remember('log-base', $generation, function () {
                $through = max(0, (int) Log::max('id') - 256);
                return [$through, self::countLevels('<=', $through)];
            }, 300);

            $recent = self::countLevels('>', $through);
            foreach ($counts as $level => $count) {
                $counts[$level] += $recent[$level];
            }
            return $counts;
        });
    }

    public static function invalidate(): void
    {
        // A read started before deletion may still finish afterwards. Its scope will no longer match.
        Cache::put(self::GENERATION, Str::random(16), 600);
    }

    private static function countLevels(string $operator, int $through): array
    {
        $counts = ['info' => 0, 'warning' => 0, 'error' => 0, 'total' => 0];
        $rows = Log::query()->where('id', $operator, $through)
            ->select('level', DB::raw('COUNT(*) as aggregate'))
            ->groupBy('level')->get();
        foreach ($rows as $row) {
            $level = strtolower((string) $row->level);
            if ($level !== 'total' && isset($counts[$level])) {
                $counts[$level] += (int) $row->aggregate;
            }
            $counts['total'] += (int) $row->aggregate;
        }
        return $counts;
    }
}
