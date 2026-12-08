<?php

declare(strict_types=1);

// Only an in-memory database: do not boot the application or load .env.
require dirname(__DIR__) . '/vendor/autoload.php';

use App\Exceptions\ApiException;
use App\Http\Controllers\V2\Admin\UserController;
use App\Models\User;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;

$db = new Capsule();
$db->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
$db->setAsGlobal();
$db->bootEloquent();
$db->schema()->create('v2_plan', function (Blueprint $table) {
    $table->increments('id');
    $table->string('plan_type')->nullable();
});
$db->schema()->create('v2_user', function (Blueprint $table) {
    $table->increments('id');
    $table->integer('plan_id')->nullable();
    $table->string('email');
    $table->integer('expired_at')->nullable();
    $table->bigInteger('transfer_enable')->default(100);
    $table->unsignedInteger('custom_pending_order_id')->nullable();
    $table->boolean('banned')->default(false);
});
$db->schema()->create('v2_user_traffic_packages', function (Blueprint $table) {
    $table->increments('id');
    $table->integer('user_id');
    $table->string('status', 16);
    $table->bigInteger('remaining_bytes')->default(0);
});
$db->table('v2_plan')->insert([
    ['id' => 1, 'plan_type' => 'standard'],
    ['id' => 2, 'plan_type' => 'custom'],
    ['id' => 3, 'plan_type' => 'exclusive'],
    ['id' => 4, 'plan_type' => null],
]);
$future = time() + 3600;
foreach ([1, 2, 3, null, 999, 4, 1, 3] as $index => $planId) {
    $db->table('v2_user')->insert([
        'id' => $index + 1, 'plan_id' => $planId,
        'email' => 'user' . ($index + 1) . '@example.test',
        'expired_at' => $index === 1 ? 0 : ($index >= 6 ? 1 : null),
        'transfer_enable' => $index === 1 ? 0 : 100,
        'custom_pending_order_id' => $index === 1 ? 101 : null,
        'banned' => false,
    ]);
}
// 9: 专属套餐过期未续费 + 购买有效不限时流量包（复现 3856 场景）
// 10: 专属套餐有效 + 叠加有效不限时流量包
// 11: 无周期套餐，仅购买有效不限时流量包
// 12: 专属套餐过期 + 仅有已耗尽流量包
// 13: 私人定制待开通 + 历史有效不限时流量包
// 14: 专属套餐未过期但被封禁 + 历史有效不限时流量包
$db->table('v2_user')->insert([
    ['id' => 9, 'plan_id' => 3, 'email' => 'user9@example.test', 'expired_at' => 1, 'transfer_enable' => 100, 'custom_pending_order_id' => null, 'banned' => false],
    ['id' => 10, 'plan_id' => 3, 'email' => 'user10@example.test', 'expired_at' => $future, 'transfer_enable' => 100, 'custom_pending_order_id' => null, 'banned' => false],
    ['id' => 11, 'plan_id' => null, 'email' => 'user11@example.test', 'expired_at' => null, 'transfer_enable' => 0, 'custom_pending_order_id' => null, 'banned' => false],
    ['id' => 12, 'plan_id' => 3, 'email' => 'user12@example.test', 'expired_at' => 1, 'transfer_enable' => 100, 'custom_pending_order_id' => null, 'banned' => false],
    ['id' => 13, 'plan_id' => 2, 'email' => 'user13@example.test', 'expired_at' => 0, 'transfer_enable' => 0, 'custom_pending_order_id' => 202, 'banned' => false],
    ['id' => 14, 'plan_id' => 3, 'email' => 'user14@example.test', 'expired_at' => $future, 'transfer_enable' => 100, 'custom_pending_order_id' => null, 'banned' => true],
]);
$db->table('v2_user_traffic_packages')->insert([
    ['user_id' => 9, 'status' => 'active', 'remaining_bytes' => 180 * 1073741824],
    ['user_id' => 10, 'status' => 'active', 'remaining_bytes' => 50 * 1073741824],
    ['user_id' => 11, 'status' => 'active', 'remaining_bytes' => 100 * 1073741824],
    ['user_id' => 12, 'status' => 'depleted', 'remaining_bytes' => 0],
    ['user_id' => 12, 'status' => 'active', 'remaining_bytes' => 0],
    ['user_id' => 13, 'status' => 'active', 'remaining_bytes' => 80 * 1073741824],
    ['user_id' => 14, 'status' => 'active', 'remaining_bytes' => 60 * 1073741824],
]);
$controller = new UserController();
$apply = new ReflectionMethod($controller, 'applyFilters');
$query = function (array $params) use ($controller, $apply) {
    $builder = User::query();
    $apply->invoke($controller, new Request($params), $builder);
    return $builder->orderBy('id');
};
$checks = 0;
$check = function ($actual, $expected, string $message) use (&$checks) {
    $checks++;
    if ($actual !== $expected) {
        throw new RuntimeException($message . ': ' . json_encode($actual));
    }
};
$classified = [];
foreach ([
    'all' => [1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12, 13, 14],
    'standard' => [1, 6, 7, 9, 11],
    'custom' => [2, 13],
    'exclusive' => [3, 8, 10, 12, 14],
] as $type => $ids) {
    $classified[$type] = $query(['plan_type' => $type])->pluck('id')->all();
    $check($classified[$type], $ids, $type . ' classification');
}
$check(array_values(array_intersect($classified['standard'], $classified['exclusive'])), [], 'standard and exclusive are disjoint');
$check(array_values(array_intersect($classified['standard'], $classified['custom'])), [], 'standard and custom are disjoint');
$check(array_values(array_intersect($classified['custom'], $classified['exclusive'])), [], 'custom and exclusive are disjoint');
$check($query([])->count(), 14, 'omitted type keeps all users');
$check($query(['plan_type' => 'exclusive', 'filter' => [['id' => 'email', 'value' => 'user8']]])->pluck('id')->all(), [8], 'email and type intersect');
$check($query(['plan_type' => 'exclusive', 'filter' => [['id' => 'email', 'value' => 'user9']]])->pluck('id')->all(), [], 'expired exclusive user on active traffic package is excluded from exclusive');
$check($query(['plan_type' => 'standard', 'filter' => [['id' => 'email', 'value' => 'user9']]])->pluck('id')->all(), [9], 'expired exclusive user on active traffic package appears in standard');
$check($query(['plan_type' => 'custom', 'filter' => [['id' => 'plan_id', 'value' => 'eq:1']]])->count(), 0, 'conflicting advanced filter returns no users');
$page = $query(['plan_type' => 'standard'])->paginate(2, ['*'], 'page', 2);
$check($page->total(), 5, 'count includes only the selected type');
$check($page->pluck('id')->all(), [7, 9], 'pagination follows server filtering');
// Opening a custom plan changes its tab via the current plan relationship.
$db->table('v2_user')->where('id', 2)->update([
    'plan_id' => 3,
    'custom_pending_order_id' => null,
    'transfer_enable' => 100,
    'expired_at' => $future,
]);
$check($query(['plan_type' => 'custom'])->pluck('id')->all(), [13], 'activated user leaves custom');
$check($query(['plan_type' => 'exclusive'])->pluck('id')->all(), [2, 3, 8, 10, 12, 14], 'activated user enters exclusive');
// Renewing an expired exclusive plan returns the user from standard back to exclusive.
$db->table('v2_user')->where('id', 9)->update(['expired_at' => $future, 'transfer_enable' => 100]);
$check($query(['plan_type' => 'standard'])->pluck('id')->all(), [1, 6, 7, 11], 'renewed exclusive user leaves standard');
$check($query(['plan_type' => 'exclusive'])->pluck('id')->all(), [2, 3, 8, 9, 10, 12, 14], 'renewed exclusive user re-enters exclusive');
foreach (['invalid', '', null, ['exclusive']] as $invalid) {
    try {
        $query(['plan_type' => $invalid]);
        throw new RuntimeException('invalid type must not silently select all users');
    } catch (ApiException $exception) {
        $check($exception->getCode(), 400, 'invalid type rejected');
    }
}
echo "admin user plan tabs: {$checks} checks passed\n";
