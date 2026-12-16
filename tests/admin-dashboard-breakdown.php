<?php

use App\Http\Controllers\V2\Admin\StatController;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Schema\Blueprint;

require dirname(__DIR__) . '/vendor/autoload.php';

$db = new Capsule();
$db->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
$db->bootEloquent();
$db->getConnection()->getSchemaBuilder()->create('v2_order', function (Blueprint $table) {
    $table->increments('id');
    $table->integer('user_id');
    $table->integer('paid_at')->nullable();
    $table->integer('status');
    $table->integer('total_amount');
});
$db->getContainer()->instance('db', $db->getDatabaseManager());
$db->getContainer()->instance('db.schema', $db->getConnection()->getSchemaBuilder());
Illuminate\Support\Facades\Facade::setFacadeApplication($db->getContainer());
(require dirname(__DIR__) . '/database/migrations/2026_12_15_000001_create_archived_payments.php')->up();
$migration = require dirname(__DIR__) . '/database/migrations/2026_12_13_000001_add_first_payment_index_to_v2_order.php';
$migration->up();
$migration->up();
$class = new ReflectionClass(StatController::class);
$controller = $class->newInstanceWithoutConstructor();
$method = $class->getMethod('incomeBreakdown');
$check = function ($today, $expected) use ($method, $controller) {
    $actual = $method->invoke($controller, 100, $today, 300);
    $fields = [
        'todayIncome', 'todayNewIncome', 'todayRepeatIncome',
        'currentMonthIncome', 'currentMonthNewIncome', 'currentMonthRepeatIncome',
    ];
    foreach (array_combine($fields, $expected) as $field => $amount) {
        if (($actual[$field] ?? null) !== $amount) {
            throw new RuntimeException("Expected $field = $amount, got " . json_encode($actual));
        }
    }
};
$check(200, [0, 0, 0, 0, 0, 0]);
foreach ([
    [1, 99, 3, 100], [1, 200, 3, 125],
    [2, 100, 3, 500], [2, 201, 3, 300],
    [3, 90, 0, 100], [3, 105, 2, 200], [3, 150, 3, 0],
    [3, 205, 3, 701], [3, 205, 3, 402],
    [4, null, 3, 800], [4, 300, 3, 999],
    [5, 220, 3, 100], [5, 210, 1, 200],
] as [$user_id, $paid_at, $status, $total_amount]) {
    $db->getConnection()->table('v2_order')->insert(compact('user_id', 'paid_at', 'status', 'total_amount'));
}
$check(200, [1828, 901, 927, 2328, 1401, 927]);
$check(100, [2328, 1401, 927, 2328, 1401, 927]);
$check(250, [0, 0, 0, 2328, 1401, 927]);
// Archive users with a previous-month purchase and same-second purchases.
foreach ([1, 3] as $id) {
    $user = (new App\Models\User())->newFromBuilder(['id' => $id]);
    $db->getConnection()->transaction(fn () => App\Services\PaymentStatistics::archiveAndDeleteOrders($user));
}
$check(200, [1828, 901, 927, 2328, 1401, 927]);
$check(100, [2328, 1401, 927, 2328, 1401, 927]);
$check(250, [0, 0, 0, 2328, 1401, 927]);
$migration->down();
if ($db->getConnection()->getSchemaBuilder()->hasIndex('v2_order', 'idx_v2_order_first_payment')) {
    throw new RuntimeException('First payment index still exists after rollback');
}
echo "Dashboard income breakdown passed.\n";
