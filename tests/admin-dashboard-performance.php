<?php

declare(strict_types=1);

use App\Console\Commands\ResetLog;
use App\Http\Controllers\V2\Admin\SystemController;
use App\Services\DashboardLogStatistics;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

require __DIR__ . '/admin-ticket-pending-stats.php';

$startChecks = $checks;
Cache::flush(); // Isolated array store.
Carbon::setTestNow(Carbon::now()->startOfDay()->addHour());
$sql = $db->getConnection();
$sql->enableQueryLog();
$advance = fn (int $seconds = 5) => Carbon::setTestNow(now()->addSeconds($seconds));

$migration = require dirname(__DIR__) . '/database/migrations/2026_12_16_000001_add_user_traffic_rank_index.php';
$migration->up();
$migration->up();
$columns = ['record_at', 'user_id', 'u', 'd'];
$check($db->schema()->hasIndex('v2_stat_user', $columns), true, 'traffic index created once');
$migration->down();
$check($db->schema()->hasIndex('v2_stat_user', $columns), false, 'traffic index rollback');
$db->schema()->table('v2_stat_user', fn (Blueprint $t) => $t->index($columns, 'existing_index'));
$migration->up();
$migration->down();
$check($db->schema()->hasIndex('v2_stat_user', 'existing_index'), true, 'existing equivalent index preserved');

$rank = fn ($start, $end) => $stats->getTrafficRank(new Request([
    'type' => 'user', 'start_time' => $start, 'end_time' => $end,
]))['data'];
$db->table('v2_stat_user')->insert(['user_id' => 1, 'record_at' => $today - 5, 'u' => 4, 'd' => 6]);
$first = $rank($today, $today + 3600);
$check($first[0]['previousValue'], 10, 'previous window still excludes the current window');
$check($first[0]['change'], 70.0, 'traffic change preserved');
$db->table('v2_stat_user')->where('record_at', $today)->where('user_id', 1)->update(['u' => 20]);
$db->table('v2_user')->where('id', 1)->update(['email' => 'renamed@example.test']);
$sql->flushQueryLog();
$second = $rank($today, $today + 3600);
$check(count($sql->getQueryLog()), 1, 'second request only resolves names');
$check($second[0]['value'], 17, 'same poll shares totals');
$check($second[0]['name'], 'renamed@example.test', 'labels are not cached');
$check($rank($today + 1, $today + 3600), [], 'custom dates remain isolated');
$advance();
$check($rank($today, $today + 3600)[0]['value'], 30, 'next poll refreshes totals');

$stats->getStats();
$sql->flushQueryLog();
$stats->getStats();
$check(count($sql->getQueryLog()), 0, 'shared summary avoids all repeat SQL');
$advance();
$sql->flushQueryLog();
$stats->getStats();
$queries = $sql->getQueryLog();
$payments = array_filter($queries, fn ($q) => str_contains($q['query'], 'v2_archived_payments'));
$check(count($payments), 1, 'only open income period recalculates on the next poll');
$advance(300);
$sql->flushQueryLog();
$stats->getStats();
$check(count(array_filter($sql->getQueryLog(), fn ($q) => str_contains($q['query'], 'v2_archived_payments'))), 4,
    'closed periods are reconciled after five minutes');
Carbon::setTestNow(now()->endOfDay()->startOfSecond());
$check($stats->getStats()['data']['ticketTodayTotal'], 3, 'before midnight');
$advance(1);
$check($stats->getStats()['data']['ticketTodayTotal'], 1, 'new day bypasses previous snapshot');

$db->schema()->create('v2_log', function (Blueprint $t) {
    $t->increments('id');
    $t->string('level')->nullable();
    $t->integer('created_at');
});
$logs = $db->table('v2_log');
$old = strtotime('-45 days');
$logs->insert([['level' => 'ERROR', 'created_at' => $old], ['level' => 'WARNING', 'created_at' => $old]]);
$logs->insert(array_fill(0, 300, ['level' => 'INFO', 'created_at' => $today]));
$logs->insert([['level' => 'info', 'created_at' => $today], ['level' => null, 'created_at' => $today]]);
$expected = ['info'=>301, 'warning'=>1, 'error'=>1, 'total'=>304];
$check(DashboardLogStatistics::get(), $expected, 'fold level casing, include unknown levels in total');
$logs->insert(['level'=>'ERROR', 'created_at'=>$today]);
$sql->flushQueryLog();
$check(DashboardLogStatistics::get(), $expected, 'shared log snapshot');
$check(count($sql->getQueryLog()), 0, 'repeat log snapshot requires no queries');
$advance();
$sql->flushQueryLog();
$expected['error']++;
$expected['total']++;
$check(DashboardLogStatistics::get(), $expected, 'new tail record counted exactly once');
$logQueries = $sql->getQueryLog();
$check(count($logQueries), 1, 'only one incremental query');
$check(str_contains($logQueries[0]['query'], '"id" > ?') && $logQueries[0]['bindings'][0] > 0, true, 'skip historical rows');
$advance();
$check(DashboardLogStatistics::get(), $expected, 'recounted tail is not added twice');
(new SystemController())->clearSystemLog(new Request(['days'=>20, 'level'=>'warning', 'limit'=>100]));
$check(DashboardLogStatistics::get()['warning'], 0, 'manual purge invalidates historical statistics');
(new ResetLog())->handle();
$check(DashboardLogStatistics::get(), ['info'=>301, 'warning'=>0, 'error'=>1, 'total'=>303], 'scheduled purge invalidates historical statistics');
$logs->where('id', 3)->delete();
$advance(300);
$check(DashboardLogStatistics::get()['total'], 302, 'periodic recount reconciles external changes');
Carbon::setTestNow();
echo 'dashboard performance: '.($checks-$startChecks)." checks passed\n";
