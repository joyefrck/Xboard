<?php

declare(strict_types=1);
// Reuse the isolated ticket fixture, including replied, pending, closed and legacy rows.
require __DIR__ . '/admin-ticket-sorting.php';

use App\Http\Controllers\V2\Admin\StatController;
use App\Models\{Ticket, User};
use App\Services\UserService;
use Illuminate\Cache\{ArrayStore, Repository};
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

$startChecks = $checks;
$container->instance('db.schema', $db->schema());
$container->instance('cache', new Repository(new ArrayStore()));
(require dirname(__DIR__) . '/database/migrations/2026_10_08_000001_create_node_automation_tables.php')->up();
(require dirname(__DIR__) . '/database/migrations/2026_12_15_000001_create_archived_payments.php')->up();
$db->schema()->table('v2_user', function (Blueprint $table) {
    foreach (['created_at', 't', 'online_count'] as $column) $table->integer($column)->default(0);
});
$db->schema()->create('v2_server', function (Blueprint $table) {
    $table->increments('id');
    $table->integer('parent_id')->nullable();
    $table->string('type')->default('vless');
    $table->string('host');
    $table->string('name')->default('fixture');
});
$db->schema()->create('v2_stat_server', function (Blueprint $table) {
    $table->increments('id'); $table->integer('server_id');
    $table->integer('record_at'); $table->bigInteger('u'); $table->bigInteger('d');
});
$db->schema()->create('v2_stat_user', function (Blueprint $table) {
    $table->increments('id'); $table->integer('user_id');
    $table->integer('record_at'); $table->bigInteger('u'); $table->bigInteger('d');
});
$db->schema()->create('v2_order', function (Blueprint $table) {
    $table->increments('id');
    $table->integer('user_id');
    foreach (['created_at','paid_at','status','total_amount','commission_status','commission_balance'] as $column) $table->integer($column)->default(0);
    $table->integer('invite_user_id')->nullable();
});
$db->schema()->create('v2_commission_log', function (Blueprint $table) {
    $table->increments('id'); $table->integer('created_at'); $table->integer('get_amount');
});
$container->instance(UserService::class, new class extends UserService {
    public function getAvailableUsersQuery(?int $timestamp = null): Builder
    {
        return User::query()->whereRaw('1 = 0');
    }
});
$stats = (new ReflectionClass(StatController::class))->newInstanceWithoutConstructor();
date_default_timezone_set('Asia/Shanghai');
$today = strtotime('today');
Carbon::setTestNow(Carbon::now()->startOfDay()->addHour());
$db->table('v2_ticket')->whereIn('id', [10, 40, 60])->update(['created_at' => $today]);
$db->table('v2_ticket')->where('id', 20)->update(['created_at' => $today - 1, 'updated_at' => $today]);
$db->table('v2_ticket')->where('id', 50)->update(['created_at' => strtotime('tomorrow')]);
$verify = function (int $expected) use ($stats, $check) {
    Carbon::setTestNow(now()->addSeconds(5));
    $data = $stats->getStats()['data'];
    $check($data['ticketPendingTotal'], $expected, 'dashboard stats counts only open tickets awaiting reply');
    $check($data['ticketTodayTotal'], 3, 'today counts created tickets once, including answered and closed, excluding other days');
    $check($stats->getOverride(new Request())['data']['ticket_pending_total'], $expected, 'legacy overview uses identical pending definition');
};
$db->table('v2_ticket')->where('id',30)->update(['reply_status'=>null]);
$check(Ticket::awaitingAdminReply()->orderBy('id')->pluck('id')->all(), [10,20,30,50], 'pending scope excludes answered-open and closed-pending tickets');
$verify(4);
$db->table('v2_ticket')->where('id',20)->update(['reply_status'=>Ticket::REPLY_ANSWERED]);
$check($stats->getStats()['data']['ticketPendingTotal'], 4, 'same refresh window shares one snapshot');
$verify(3);
$db->table('v2_ticket')->where('id',50)->update(['status'=>Ticket::STATUS_CLOSED]);
$verify(2);
$db->table('v2_ticket')->where('id',40)->update(['reply_status'=>Ticket::REPLY_PENDING]);
$verify(3);
$db->table('v2_ticket')->update(['status'=>Ticket::STATUS_CLOSED]);
$verify(0);
$check($stats->getStats()['data']['nodeAutomation'], ['healthyNoBackup'=>0, 'error'=>0, 'processing'=>0], 'no domains');
foreach (['healthy', 'healthy', 'healthy', 'paused', 'unconfigured', 'suspect', 'probe_error',
          'config_error', 'dns_conflict', 'no_backup', 'switching', 'propagating', 'dns_unknown', 'unknown'] as $index => $state) {
    $domain = "n{$index}.example.test";
    $db->table('v2_server')->insert(['host' => $domain]);
    $db->table('v2_node_automation_groups')->insert(['id' => $index + 1, 'domain' => $domain,
        'state' => $state, 'current_ip' => '192.0.2.1']);
}
$db->table('v2_server')->insert([['host'=>'N0.EXAMPLE.TEST.'], ['host'=>'192.0.2.25']]);
foreach (['removed.example.test', '192.0.2.25'] as $domain) {
    $db->table('v2_node_automation_groups')->insert(['domain' => $domain, 'state' => 'config_error']);
}
foreach ([[1, '192.0.2.1', true], [1, '192.0.2.2', false], [2, '192.0.2.3', true]] as [$group_id, $ip, $enabled]) {
    $db->table('v2_node_automation_backups')->insert(compact('group_id', 'ip', 'enabled') + ['name' => 'fixture']);
}
Carbon::setTestNow(now()->addSeconds(5));
$check($stats->getStats()['data']['nodeAutomation'], ['healthyNoBackup'=>2, 'error'=>5, 'processing'=>3],
    'one count per current domain, ignoring disabled and active IPs, detached groups and IP hosts');
$db->table('v2_node_automation_backups')->where('ip', '192.0.2.2')->update(['enabled' => true]);
Carbon::setTestNow(now()->addSeconds(5));
$check($stats->getStats()['data']['nodeAutomation']['healthyNoBackup'], 1, 'new standby reflected on next refresh');
Carbon::setTestNow();
foreach (['node' => 'server', 'user' => 'user'] as $type => $entity) {
    $db->table("v2_stat_{$entity}")->insert([
        ["{$entity}_id" => 1, 'record_at' => $today, 'u' => 7, 'd' => 10],
        ["{$entity}_id" => 999, 'record_at' => $today, 'u' => 1, 'd' => 2],
    ]);
    $ranking = $stats->getTrafficRank(new Request([
        'type' => $type, 'start_time' => $today, 'end_time' => $today + 3600,
    ]))['data'];
    $check(array_column($ranking, 'name'), $type === 'node'
        ? ['fixture', 'Node 999'] : ['owner@example.test', 'User 999'], 'batched rank labels and missing record fallback');
}
echo 'admin pending ticket stats: '.($checks-$startChecks)." checks passed\n";
