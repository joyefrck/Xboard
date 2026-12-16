<?php
declare(strict_types=1);

use App\Http\Controllers\V1\Server\UniProxyController;
use App\Models\Server;
use App\Models\User;
use App\Services\Plugin\HookManager;
use App\Services\ServerService;
use App\Services\UserOnlineService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

require __DIR__ . '/online-status-fixture.php';
$app->instance('app', $app);
$app->instance(Illuminate\Contracts\Routing\ResponseFactory::class, new class extends Illuminate\Routing\ResponseFactory {
    public function __construct() {}
});
foreach (['v2_user', 'v2_user_traffic_packages', 'v2_plan'] as $table) $db->schema()->dropIfExists($table);
$db->schema()->create('v2_user', function (Blueprint $t) {
    $t->integer('id')->primary();
    foreach (['group_id', 'custom_pending_order_id', 'plan_id', 'speed_limit', 'device_limit', 'expired_at'] as $key) $t->integer($key)->nullable();
    foreach (['u', 'd', 'banned'] as $key) $t->integer($key)->default(0);
    $t->integer('transfer_enable')->default(100);
    $t->string('uuid');
    $t->string('password')->default('never-send');
});
$db->schema()->create('v2_plan', function (Blueprint $t) {
    $t->integer('id')->primary();
    $t->integer('group_id');
    $t->integer('owner_user_id')->nullable();
    $t->string('plan_type');
});
$db->schema()->create('v2_user_traffic_packages', function (Blueprint $t) {
    $t->integer('user_id');
    $t->string('status', 16);
    $t->bigInteger('remaining_bytes');
    $t->index(['user_id', 'status', 'remaining_bytes']);
});
$controller = new UniProxyController(new UserOnlineService());
$node = (new Server())->forceFill(['id' => 12, 'type' => 'vless', 'group_ids' => ['1']]);
$request = Request::create('/');
$request->attributes->set('node_info', $node);
$check = static function ($ok, $why) {
    if (!$ok) throw new RuntimeException($why);
};
$row = static fn ($id) => ['id' => $id, 'group_id' => 1, 'uuid' => "user-$id", 'device_limit' => $id % 2, 'plan_id' => 1];
foreach (array_chunk(range(1, 5000), 100) as $ids) DB::table('v2_user')->insert(array_map($row, $ids));
DB::table('v2_user_traffic_packages')->insert([
    ['user_id' => 3, 'status' => 'active', 'remaining_bytes' => 10],
    ['user_id' => 3, 'status' => 'active', 'remaining_bytes' => 25],
    ['user_id' => 3, 'status' => 'depleted', 'remaining_bytes' => 25],
]);
cache()->put('ALIVE_IP_USER_1', ['alive_ip' => 2]);
cache()->put('ALIVE_IP_USER_2', ['alive_ip' => 3]);
cache()->put('ALIVE_IP_USER_3', ['alive_ip' => 4]);
$before = json_encode(['users' => ServerService::getAvailableUsers($node)], JSON_THROW_ON_ERROR);
$first = $controller->user($request);
$check($first->getContent() === $before && $first->getEtag() === '"'.sha1($before).'"', 'wire bytes and ETag');
$check($first->headers->get('Content-Type') === 'application/json' && !str_contains($before, 'never-send'), 'JSON and field whitelist');
$check((int) json_decode($before)->users[2]->package_remaining === 35, 'only active balances summed');
$alive = fn () => $controller->alivelist($request)->getData(true)['alive'];
$check($alive() === [1 => 2, 3 => 4], 'only eligible limited users');
DB::enableQueryLog();
foreach (['user', 'alivelist', '304'] as $route) {
    if ($route === '304') $request->headers->set('If-None-Match', $first->getEtag());
    DB::flushQueryLog();
    $times = [];
    for ($i = 0; $i < 7; $i++) {
        $start = hrtime(true);
        $response = $route === 'alivelist' ? $controller->alivelist($request) : $controller->user($request);
        $times[] = (hrtime(true) - $start) / 1e6;
    }
    sort($times);
    printf("%s 5000 users median %.2f ms queries %.1f\n", $route, $times[3], count(DB::getQueryLog()) / 7);
    if ($route === '304') $check($response->getStatusCode() === 304 && !$response->getContent(), 'conditional response');
}
DB::disableQueryLog();
DB::table('v2_user')->where('id', '>', 6)->delete();
$ids = function () use ($controller, $request) {
    $users = json_decode($controller->user($request)->getContent(), true, 512, JSON_THROW_ON_ERROR)['users'];
    if (!array_is_list($users)) throw new RuntimeException('users must be a list');
    return array_column($users, 'id');
};
DB::table('v2_user')->where('id', 1)->update(['banned' => 1]);
DB::table('v2_user')->where('id', 2)->update(['d' => 100]);
DB::table('v2_user')->whereIn('id', [3, 4])->update(['expired_at' => time() - 5]);
DB::table('v2_user')->where('id', 5)->update(['custom_pending_order_id' => 42]);
DB::table('v2_user')->where('id', 6)->update(['group_id' => 2]);
$check($ids() === [3] && $alive() === [3 => 4], 'immediate ban, expiry, pending, group and quota checks');
cache()->put('ALIVE_IP_USER_3', ['alive_ip' => 7]);
$check($alive() === [3 => 7], 'current device counts');
DB::table('v2_user_traffic_packages')->where('user_id', 3)->update(['remaining_bytes' => 0]);
$check($ids() === [] && $alive() === [], 'immediate package depletion');
DB::table('v2_user')->update(['expired_at' => null, 'banned' => 0, 'd' => 0]);
$check($ids() === [1, 2, 3, 4], 'pending user excluded');
DB::table('v2_plan')->insert(['id' => 1, 'group_id' => 1, 'owner_user_id' => 3, 'plan_type' => 'exclusive']);
$check($ids() === [3] && $alive() === [3 => 7], 'exclusive ownership');
$node->group_ids = ['1', '2'];
$check($ids() === [] && $alive() === [], 'mixed group denied');
$node->group_ids = ['1'];
DB::table('v2_plan')->update(['owner_user_id' => 1]);
$check($ids() === [1] && $alive() === [1 => 2], 'immediate ownership change');
DB::table('v2_plan')->delete();
HookManager::registerFilter('server.users.get', function ($users, $server) use ($node, $check) {
    $check($node === $server && $users->first() instanceof User, 'model-based hook');
    return $users->where('id', 3)->values();
});
$check($ids() === [3] && $alive() === [3 => 7], 'hook honored by both endpoints');
echo "PASS UniProxy eligibility and response contract\n";
