<?php
declare(strict_types=1);

use App\Jobs\StatUserJob;
use Illuminate\Support\Facades\DB;

require __DIR__ . '/online-status-fixture.php';
if (!$port) throw new RuntimeException('Use a disposable MySQL ONLINE_STATUS_TEST_PORT');
onlineFixtureSchema();
$check = function ($ok, $why) {
    if (!$ok) throw new RuntimeException($why);
};
DB::table('v2_user')->insert(array_map(fn ($id) => ['id' => $id], range(1, 250)));
$data = array_fill_keys(range(251, 1), [10, 20]);
$run = fn ($rate) => (new StatUserJob(['rate' => $rate], $data, 'vless'))->handle();
DB::enableQueryLog();
$run(1.5);
$queries = DB::getQueryLog();
DB::disableQueryLog();
printf("250 accounts: %d queries\n", count($queries));
$check(count($queries) === 6, 'one shared lock and one upsert per 100 accounts');
foreach (array_chunk($queries, 2) as [$read, $write]) {
    $check(str_contains($read['query'], 'lock in share mode') && str_contains($read['query'], 'order by'), 'ordered shared locks');
    $check(str_contains($write['query'], 'on duplicate key update'), 'atomic increment');
}
$writes = 0;
DB::connection()->beforeExecuting(function ($sql) use (&$writes) {
    if (str_starts_with($sql, 'insert into `v2_stat_user`') && ++$writes === 2) {
        throw new PDOException('Deadlock found when trying to get lock', 40001);
    }
});
$run(1.5);
$check($writes === 5, 'entire transaction retried after a partial batch');
$run(2);
$check(DB::table('v2_stat_user')->count() === 500, 'rates remain separate');
$check(!DB::table('v2_stat_user')->where('user_id', 251)->exists(), 'no deleted account');
foreach ([['1.5', 30], ['2', 20]] as [$rate, $up]) {
    $check(DB::table('v2_stat_user')->where('server_rate', $rate)->where('u', $up)->where('d', $up * 2)->count() === 250,
        'each user counted exactly once per successful report');
}
echo "PASS batch statistics, rollback, multiplier and account isolation\n";
