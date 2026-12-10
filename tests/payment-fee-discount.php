<?php

declare(strict_types=1);

// 独立内存 SQLite 回归测试：覆盖支付方式正负手续费/优惠的保存校验、结账保底、换套餐折抵与防套利退款。
require dirname(__DIR__) . '/vendor/autoload.php';

use App\Http\Controllers\V1\User\OrderController as UserOrderController;
use App\Http\Controllers\V2\Admin\PaymentController as AdminPaymentController;
use App\Models\{CommissionLog, Order, OrderRefund, OrderRefundOrder, Payment, Plan, TrafficPackage, User, UserTrafficPackage};
use App\Services\{OrderRefundService, OrderService};
use Carbon\Carbon;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\{JsonResponse, Request};
use Illuminate\Support\Facades\{Crypt, Facade};
use Illuminate\Validation\ValidationException;

function admin_setting($key = null, $default = null)
{
    $settings = $GLOBALS['payment_discount_settings'] ?? [];
    return $settings[$key] ?? $default;
}

date_default_timezone_set('UTC');
$nowTs = time();
Carbon::setTestNow(Carbon::createFromTimestamp($nowTs, 'UTC'));

$db = new Capsule();
$db->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
$db->setEventDispatcher(new Illuminate\Events\Dispatcher($db->getContainer()));
$db->setAsGlobal();
$db->bootEloquent();
$app = $db->getContainer();
Container::setInstance($app);
Facade::setFacadeApplication($app);
$app->instance('app', $app);
$app->instance('db', $db->getDatabaseManager());
$app->instance('db.schema', $db->schema());
$app->instance('encrypter', new Illuminate\Encryption\Encrypter(str_repeat('k', 32), 'AES-256-CBC'));
$app->instance('log', new Psr\Log\NullLogger());
$app->instance('translator', new Illuminate\Translation\Translator(new Illuminate\Translation\ArrayLoader(), 'zh_CN'));

$validator = new Illuminate\Validation\Factory($app['translator'], $app);
Request::macro('validate', function (array $rules, array $messages = []) use ($validator) {
    return $validator->make($this->all(), $rules, $messages)->validate();
});

$responseFactory = Mockery::mock(Illuminate\Contracts\Routing\ResponseFactory::class);
$responseFactory->shouldReceive('json')->andReturnUsing(fn ($data = [], $status = 200) => new JsonResponse($data, $status));
$responseFactory->shouldReceive('make')->andReturnUsing(fn ($content = '', $status = 200) => new Illuminate\Http\Response($content, $status));
$app->instance(Illuminate\Contracts\Routing\ResponseFactory::class, $responseFactory);

$app->instance(Illuminate\Contracts\Bus\Dispatcher::class, new class {
    public function dispatch($job)
    {
        return 1;
    }
});

$schema = $db->schema();
$schema->create('v2_user', function (Blueprint $t) {
    $t->increments('id');
    $t->string('email')->default('buyer@example.test');
    $t->integer('balance')->default(0);
    $t->boolean('banned')->default(false);
    foreach (['plan_id', 'expired_at', 'group_id', 'speed_limit', 'device_limit', 'next_reset_at', 'last_reset_at', 'custom_pending_order_id', 'invite_user_id'] as $field) {
        $t->integer($field)->nullable();
    }
    foreach (['u', 'd', 'transfer_enable'] as $field) {
        $t->bigInteger($field)->default(0);
    }
    $t->integer('created_at')->nullable();
    $t->integer('updated_at')->nullable();
});
$schema->create('v2_plan', function (Blueprint $t) {
    $t->increments('id');
    $t->string('name')->default('标准月付');
    $t->string('plan_type')->default('standard');
    $t->integer('transfer_enable')->default(100);
    foreach (['group_id', 'speed_limit', 'device_limit'] as $field) {
        $t->integer($field)->default(1);
    }
    $t->integer('created_at')->nullable();
    $t->integer('updated_at')->nullable();
});
$schema->create('v2_payment', function (Blueprint $t) {
    $t->increments('id');
    $t->string('uuid', 16)->default('usdt0001');
    $t->string('payment')->default('FixturePay');
    $t->string('name')->default('USDT支付');
    $t->string('icon')->nullable();
    $t->text('config')->nullable();
    $t->string('notify_domain')->nullable();
    $t->integer('handling_fee_fixed')->nullable();
    $t->decimal('handling_fee_percent', 5, 2)->nullable();
    $t->boolean('enable')->default(true);
    $t->integer('sort')->default(0);
    $t->integer('created_at')->nullable();
    $t->integer('updated_at')->nullable();
});
$schema->create('v2_order', function (Blueprint $t) {
    $t->increments('id');
    $t->integer('user_id');
    $t->integer('payment_id')->nullable();
    $t->string('trade_no', 36)->unique();
    $t->string('callback_no')->nullable();
    $t->integer('invite_user_id')->nullable();
    $t->integer('plan_id')->nullable();
    $t->string('period')->default('monthly');
    $t->integer('type')->default(1);
    $t->integer('status')->default(0);
    $t->boolean('no_proration')->default(false);
    $t->text('surplus_order_ids')->nullable();
    foreach (['total_amount', 'balance_amount', 'handling_amount', 'refund_amount', 'surplus_amount', 'commission_status', 'commission_balance', 'actual_commission_balance', 'paid_at'] as $field) {
        $t->integer($field)->nullable()->default(0);
    }
    $t->integer('created_at')->nullable();
    $t->integer('updated_at')->nullable();
});
$schema->create('v2_commission_log', function (Blueprint $t) {
    $t->increments('id');
    $t->string('trade_no');
    $t->integer('user_id');
    $t->integer('invite_user_id');
    foreach (['order_amount', 'get_amount', 'created_at', 'updated_at'] as $field) {
        $t->integer($field)->default(0);
    }
});
$schema->create('v2_traffic_packages', function (Blueprint $t) {
    $t->increments('id');
    $t->string('name')->default('独立流量包');
    foreach (['group_id', 'speed_limit', 'device_limit'] as $field) {
        $t->integer($field)->default(9);
    }
    $t->integer('created_at')->nullable();
    $t->integer('updated_at')->nullable();
});
$schema->create('v2_user_traffic_packages', function (Blueprint $t) {
    $t->increments('id');
    $t->integer('user_id');
    $t->integer('order_id')->nullable();
    $t->integer('plan_id')->nullable();
    $t->integer('traffic_package_id')->nullable();
    $t->bigInteger('total_bytes');
    $t->bigInteger('remaining_bytes');
    $t->string('status')->default('active');
    $t->integer('depleted_at')->nullable();
    $t->integer('created_at')->nullable();
    $t->integer('updated_at')->nullable();
});
(require dirname(__DIR__) . '/database/migrations/2026_11_09_000001_create_order_refunds.php')->up();
(require dirname(__DIR__) . '/database/migrations/2026_11_09_000002_add_refund_entitlement_snapshots.php')->up();
(require dirname(__DIR__) . '/database/migrations/2026_11_09_000003_add_refund_receipts_and_mail.php')->up();

// 模拟支付网关，仅记录送往网关的实付金额
$GLOBALS['lastGatewayOrder'] = null;
$mockService = Mockery::mock('overload:App\Services\PaymentService');
$mockService->shouldReceive('pay')->andReturnUsing(function (array $order) {
    $GLOBALS['lastGatewayOrder'] = $order;
    return ['type' => 1, 'data' => 'https://pay.example.test/' . $order['trade_no']];
});

$checks = 0;
function check($condition, string $label): void
{
    global $checks;
    if (!$condition) {
        throw new RuntimeException('FAILED: ' . $label);
    }
    $checks++;
}

// 1. 管理端 PaymentController::save 校验测试
$GLOBALS['payment_discount_settings'] = ['app_url' => 'https://example.test', 'surplus_enable' => 1];
$adminPayment = new AdminPaymentController();

$saveReq = fn (array $payload) => Request::create('/api/v2/admin/payment/save', 'POST', array_merge([
    'name' => 'USDT支付',
    'payment' => 'EPay',
    'config' => ['url' => 'https://gateway.example.test'],
], $payload));

$resDiscount = $adminPayment->save($saveReq(['handling_fee_percent' => -5, 'handling_fee_fixed' => -200]));
check($resDiscount->getStatusCode() === 200, '允许保存负百分比(-5%)和负固定金额(-200分)');
$savedUsdt = Payment::orderByDesc('id')->firstOrFail();
check((float) $savedUsdt->handling_fee_percent === -5.0 && (int) $savedUsdt->handling_fee_fixed === -200, '数据库准确持久化负手续费字段');

$resFee = $adminPayment->save($saveReq(['name' => '支付宝', 'handling_fee_percent' => 4, 'handling_fee_fixed' => 100]));
check($resFee->getStatusCode() === 200, '保持支持正数百分比与正数固定金额');

foreach ([-100.01, 100.01] as $badPercent) {
    $rejected = false;
    try {
        $adminPayment->save($saveReq(['handling_fee_percent' => $badPercent]));
    } catch (ValidationException $e) {
        $rejected = true;
    }
    check($rejected, "越界百分比 {$badPercent} 应被校验拒绝");
}

$badFixedRejected = false;
try {
    $adminPayment->save($saveReq(['handling_fee_fixed' => '-12.5']));
} catch (ValidationException $e) {
    $badFixedRejected = true;
}
check($badFixedRejected, '非整数固定手续费/优惠应被校验拒绝');

// 2. 结账计算与最低 1 分保底测试（覆盖套餐订单与余额充值订单）
$userOrderController = new UserOrderController();
$user = User::create(['email' => 'u@example.test', 'balance' => 0]);
$plan = Plan::create(['name' => '高级月付', 'transfer_enable' => 100]);
$checkoutReq = function (User $buyer, array $data): Request {
    $req = Request::create('/api/v1/user/order/checkout', 'POST', $data);
    $req->setUserResolver(fn () => $buyer);
    return $req;
};

$cases = [
    // [orderAmount, percent, fixed, expectedHandling, expectedPayable, label]
    [10000, -5, 0, -500, 9500, 'USDT 优惠 5%（100元 -> 95元）'],
    [10000, 0, -500, -500, 9500, '固定立减 5 元（100元 -> 95元）'],
    [10000, -5, -200, -700, 9300, '组合优惠 -5% 与 -2元（100元 -> 93元）'],
    [10000, 4, 0, 400, 10400, '支付宝加收 4% 手续费（100元 -> 104元）'],
    [10000, 0, 0, null, 10000, '无手续费无优惠（100元 -> 100元）'],
    [300, 0, -500, -299, 1, '固定立减超过订单金额时保底实付 1 分（¥0.01）'],
    [10000, -100, 0, -9999, 1, '100% 优惠时保底实付 1 分（¥0.01）'],
];

foreach ($cases as $idx => [$amount, $percent, $fixed, $expectedHandling, $expectedPayable, $label]) {
    $payment = Payment::create([
        'name' => 'Case-' . $idx,
        'payment' => 'EPay',
        'handling_fee_percent' => $percent,
        'handling_fee_fixed' => $fixed,
        'enable' => true,
    ]);
    $order = Order::create([
        'user_id' => $user->id,
        'plan_id' => $plan->id,
        'trade_no' => 'CASE-PLAN-' . $idx,
        'period' => 'monthly',
        'type' => Order::TYPE_NEW_PURCHASE,
        'status' => Order::STATUS_PENDING,
        'total_amount' => $amount,
    ]);
    $resp = $userOrderController->checkout($checkoutReq($user, ['trade_no' => $order->trade_no, 'method' => $payment->id]));
    check($resp->getStatusCode() === 200, $label . ' 结账返回 200');
    check($GLOBALS['lastGatewayOrder']['total_amount'] === $expectedPayable, $label . ' 网关实付金额准确');
    $fresh = $order->fresh();
    check(($fresh->handling_amount === null ? null : (int) $fresh->handling_amount) === $expectedHandling, $label . ' 订单 handling_amount 落库准确');
    check(((int) $fresh->total_amount + (int) ($fresh->handling_amount ?? 0)) === $expectedPayable, $label . ' 账实严格一致');
}

// 余额充值订单同样享受 USDT -5% 优惠（实付 95 元，到账本金仍保持 100 元）
$usdtPayment = Payment::create([
    'name' => 'USDT优惠通道',
    'payment' => 'EPay',
    'handling_fee_percent' => -5,
    'handling_fee_fixed' => 0,
    'enable' => true,
]);
$rechargeUser = User::create(['email' => 'recharge@example.test', 'balance' => 0]);
$rechargeOrder = OrderService::createRechargeFromRequest($rechargeUser, 10000);
$rechargeResp = $userOrderController->checkout($checkoutReq($rechargeUser, ['trade_no' => $rechargeOrder->trade_no, 'method' => $usdtPayment->id]));
check($rechargeResp->getStatusCode() === 200, '充值订单使用 USDT 优惠结账成功');
check($GLOBALS['lastGatewayOrder']['total_amount'] === 9500, '充值 100 元享 5% 优惠实付 95 元');
check((int) $rechargeOrder->fresh()->total_amount === 10000, '充值订单入账本金保持 100 元不变');
check((int) $rechargeOrder->fresh()->handling_amount === -500, '充值订单记录 -500 分支付优惠');
(new OrderService($rechargeOrder->fresh()))->cancel();

// 3. 防套利退款与换套餐折抵测试（实付 95 元不能按 100 元折算退款）
$buyerDiscount = User::create([
    'email' => 'discount-refund@example.test',
    'balance' => 0,
    'plan_id' => $plan->id,
    'expired_at' => $nowTs + 20 * 86400,
    'transfer_enable' => 100 * 1073741824,
    'u' => 0,
    'd' => 0,
    'group_id' => 1,
    'speed_limit' => 1,
    'device_limit' => 1,
]);
$discountOrder = Order::create([
    'user_id' => $buyerDiscount->id,
    'plan_id' => $plan->id,
    'trade_no' => 'DISC-SUB-1',
    'period' => 'monthly',
    'type' => Order::TYPE_NEW_PURCHASE,
    'status' => Order::STATUS_COMPLETED,
    'total_amount' => 10000,
    'balance_amount' => 0,
    'handling_amount' => -500, // USDT 优惠 5%，实付 9500
    'created_at' => $nowTs - 10 * 86400,
]);

$refundService = new OrderRefundService();
$previewDiscount = $refundService->preview($discountOrder->trade_no);
check($previewDiscount['base_amount'] === 9500, '套餐退款折算基数扣除 5% 支付优惠，按实付 9500 计算');
check($previewDiscount['handling_amount'] === -500, '退款预览准确返回负 handling_amount');
check($previewDiscount['amount'] > 0 && $previewDiscount['amount'] < 9500, '按剩余周期折算的退款金额严格小于实付 9500');
$surplusDiscount = OrderService::subscriptionSurplus($buyerDiscount->fresh(), $nowTs);
check($surplusDiscount['amount'] === $previewDiscount['amount'], '换套餐折抵与退款预览口径 100% 一致');

// 对比：正数手续费订单的退款基数仍为原价 10000（手续费 400 不计入也不扣减）
$buyerFee = User::create([
    'email' => 'fee-refund@example.test',
    'balance' => 0,
    'plan_id' => $plan->id,
    'expired_at' => $nowTs + 20 * 86400,
    'transfer_enable' => 100 * 1073741824,
    'u' => 0,
    'd' => 0,
    'group_id' => 1,
    'speed_limit' => 1,
    'device_limit' => 1,
]);
$feeOrder = Order::create([
    'user_id' => $buyerFee->id,
    'plan_id' => $plan->id,
    'trade_no' => 'FEE-SUB-1',
    'period' => 'monthly',
    'type' => Order::TYPE_NEW_PURCHASE,
    'status' => Order::STATUS_COMPLETED,
    'total_amount' => 10000,
    'balance_amount' => 0,
    'handling_amount' => 400, // 支付宝 4% 手续费
    'created_at' => $nowTs - 10 * 86400,
]);
$previewFee = $refundService->preview($feeOrder->trade_no);
check($previewFee['base_amount'] === 10000, '正数手续费订单退款基数保持 10000（手续费不退）');
check($previewFee['amount'] > $previewDiscount['amount'], '未享支付优惠订单同等剩余时间的退款额高于享 5% 优惠订单');

// 独立流量包享 5% 支付优惠：剩余 100% 流量退款只能退 9500（不能退 10000 套利）
$traffic = TrafficPackage::create(['name' => '100G 流量包']);
$pkgUser = User::create(['email' => 'pkg@example.test', 'balance' => 0]);
$pkgOrder = Order::create([
    'user_id' => $pkgUser->id,
    'trade_no' => 'DISC-PKG-1',
    'period' => 'onetime_price',
    'type' => Order::TYPE_TRAFFIC_PACKAGE,
    'status' => Order::STATUS_COMPLETED,
    'total_amount' => 10000,
    'balance_amount' => 0,
    'handling_amount' => -500,
    'created_at' => $nowTs - 60,
]);
UserTrafficPackage::create([
    'user_id' => $pkgUser->id,
    'order_id' => $pkgOrder->id,
    'traffic_package_id' => $traffic->id,
    'total_bytes' => 100 * 1073741824,
    'remaining_bytes' => 100 * 1073741824,
    'status' => UserTrafficPackage::STATUS_ACTIVE,
]);
$pkgPreview = $refundService->preview($pkgOrder->trade_no);
check($pkgPreview['base_amount'] === 9500 && $pkgPreview['amount'] === 9500, '独立流量包享 5% 优惠全额剩余退款上限为实付 9500（防止付95退100套利）');

echo "Payment fee/discount backend: {$checks} checks passed\n";
