<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Jobs\OrderHandleJob;
use App\Models\Order;
use App\Models\Plan;
use App\Models\TrafficResetLog;
use App\Models\TrafficPackage;
use App\Models\User;
use App\Services\Plugin\HookManager;
use App\Utils\Helper;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Carbon\Carbon;
use App\Services\PlanService;

class OrderService
{
    const STR_TO_TIME = [
        Plan::PERIOD_MONTHLY => 1,
        Plan::PERIOD_QUARTERLY => 3,
        Plan::PERIOD_HALF_YEARLY => 6,
        Plan::PERIOD_YEARLY => 12,
        Plan::PERIOD_TWO_YEARLY => 24,
        Plan::PERIOD_THREE_YEARLY => 36
    ];
    public $order;
    public $user;
    private bool $paymentApplied = false;

    public function __construct(Order $order)
    {
        $this->order = $order;
    }

    private function lockCurrentOrderWhenStatus(int $status): ?Order
    {
        return Order::whereKey($this->order->id)
            ->where('status', $status)
            ->lockForUpdate()
            ->first();
    }

    /**
     * Create an order from a request.
     *
     * @param User $user
     * @param Plan $plan
     * @param string $period
     * @param string|null $couponCode
     * @return Order
     * @throws ApiException
     */
    public static function createFromRequest(
        User $user,
        Plan $plan,
        string $period,
        ?string $couponCode = null,
    ): Order {
        $userService = app(UserService::class);
        $planService = new PlanService($plan);

        $planService->validatePurchase($user, $period);
        HookManager::call('order.create.before', [$user, $plan, $period, $couponCode]);

        return DB::transaction(function () use ($user, $plan, $period, $couponCode, $userService) {
            $user = User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            (new PlanService($plan))->validatePurchase($user, $period);
            if ($userService->isNotCompleteOrderByUserId($user->id)) {
                throw new ApiException(__('You have an unpaid or pending order, please try again later or cancel it'));
            }
            $newPeriod = PlanService::getPeriodKey($period);

            $order = new Order([
                'user_id' => $user->id,
                'plan_id' => $plan->id,
                'no_proration' => $plan->isPrivate(),
                'period' => $newPeriod,
                'trade_no' => Helper::generateOrderNo(),
                'total_amount' => (int) round(optional($plan->prices)[$newPeriod] * 100),
            ]);

            $orderService = new self($order);

            if ($couponCode) {
                $orderService->applyCoupon($couponCode);
            }

            $orderService->setVipDiscount($user);
            $orderService->setOrderType($user);
            $orderService->setInvite(user: $user);

            if ($user->balance && $order->total_amount > 0) {
                $orderService->handleUserBalance($user, $userService);
            }

            if (!$order->save()) {
                throw new ApiException(__('Failed to create order'));
            }

            HookManager::call('order.create.after', $order);
            // 兼容旧钩子
            HookManager::call('order.after_create', $order);

            return $order;
        });
    }

    public static function createTrafficPackageFromRequest(
        User $user,
        TrafficPackage $trafficPackage,
    ): Order {
        if (!$trafficPackage->show || !$trafficPackage->sell || (float) $trafficPackage->price <= 0) {
            throw new ApiException(__('This subscription has been sold out, please choose another subscription'));
        }

        HookManager::call('order.create.before', [$user, $trafficPackage, Order::PERIOD_TRAFFIC_PACKAGE, null]);

        return DB::transaction(function () use ($user, $trafficPackage) {
            $user = User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            if (app(UserService::class)->isNotCompleteOrderByUserId($user->id)) {
                throw new ApiException(__('You have an unpaid or pending order, please try again later or cancel it'));
            }
            $order = new Order([
                'user_id' => $user->id,
                'plan_id' => null,
                'traffic_package_id' => $trafficPackage->id,
                'period' => Order::PERIOD_TRAFFIC_PACKAGE,
                'type' => Order::TYPE_TRAFFIC_PACKAGE,
                'trade_no' => Helper::generateOrderNo(),
                'total_amount' => (int) round($trafficPackage->price * 100),
            ]);

            $orderService = new self($order);
            $orderService->setVipDiscount($user);
            $orderService->setInvite(user: $user);

            if ($user->balance && $order->total_amount > 0) {
                $orderService->handleUserBalance($user, app(UserService::class));
            }

            if (!$order->save()) {
                throw new ApiException(__('Failed to create order'));
            }

            HookManager::call('order.create.after', $order);
            HookManager::call('order.after_create', $order);

            return $order;
        });
    }

    public static function createRechargeFromRequest(User $user, int $amount): Order
    {
        if (!in_array($amount, Order::RECHARGE_AMOUNTS, true)) {
            throw new ApiException('充值金额仅支持 100、200、500 元');
        }

        return DB::transaction(function () use ($user, $amount) {
            $user = User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            if (app(UserService::class)->isNotCompleteOrderByUserId($user->id)) {
                throw new ApiException(__('You have an unpaid or pending order, please try again later or cancel it'));
            }

            return Order::create([
                'user_id' => $user->id,
                'plan_id' => null,
                'period' => Order::PERIOD_RECHARGE,
                'type' => Order::TYPE_RECHARGE,
                'trade_no' => Helper::generateOrderNo(),
                'total_amount' => $amount,
                'balance_amount' => 0,
                'commission_balance' => 0,
            ]);
        });
    }

    public function open(): void
    {
        $openedOrder = DB::transaction(function () {
            $order = Order::whereKey($this->order->id)
                ->where('status', Order::STATUS_PROCESSING)
                ->lockForUpdate()
                ->first();
            if (!$order) {
                return null;
            }

            if ($order->isRecharge()) {
                if (!in_array((int) $order->total_amount, Order::RECHARGE_AMOUNTS, true)
                    || $order->plan_id || $order->traffic_package_id || $order->balance_amount) {
                    throw new ApiException('充值订单金额或关联信息无效');
                }
                $user = User::whereKey($order->user_id)->lockForUpdate()->firstOrFail();
                $user->balance = (int) $user->balance + (int) $order->total_amount;
                if (!$user->save()) {
                    throw new \RuntimeException('充值余额保存失败');
                }
                $order->status = Order::STATUS_COMPLETED;
                if (!$order->save()) {
                    throw new \RuntimeException('充值订单保存失败');
                }
                return $order;
            }

            $plan = $order->plan_id ? Plan::find($order->plan_id) : null;
            $trafficPackage = $order->traffic_package_id
                ? TrafficPackage::find($order->traffic_package_id)
                : null;
            $this->user = User::whereKey($order->user_id)->lockForUpdate()->firstOrFail();
            HookManager::call('order.open.before', $order);

            if ($plan?->isExclusive() && ((int) $plan->owner_user_id !== (int) $this->user->id
                || (int) $this->user->plan_id !== (int) $plan->id)) {
                throw new ApiException('专属套餐归属已变更，订单不能开通，请联系管理员');
            }
            if ((string) $order->period === Order::PERIOD_TRAFFIC_PACKAGE && !$trafficPackage) {
                throw new ApiException(__('Subscription plan does not exist'));
            }

            if ($order->refund_amount) {
                $this->user->balance += $order->refund_amount;
            }

            if ($order->surplus_order_ids) {
                Order::whereIn('id', $order->surplus_order_ids)
                    ->update(['status' => Order::STATUS_DISCOUNTED]);
            }

            match (true) {
                (string) $order->period === Order::PERIOD_TRAFFIC_PACKAGE => $this->buyTrafficPackage($order, $trafficPackage),
                (string) $order->period === Plan::PERIOD_ONETIME => $this->buyLegacyTrafficPackage($order, $plan),
                (string) $order->period === Plan::PERIOD_RESET_TRAFFIC => app(TrafficResetService::class)->performReset($this->user, TrafficResetLog::SOURCE_ORDER),
                default => $this->buyByPeriod($order, $plan),
            };

            if ((string) $order->period !== Plan::PERIOD_ONETIME && (int) $order->type !== Order::TYPE_TRAFFIC_PACKAGE && $plan) {
                $this->setSpeedLimit($plan->speed_limit);
                $this->setDeviceLimit($plan->device_limit);
            }

            if (!$this->user->save()) {
                throw new \RuntimeException('用户信息保存失败');
            }

            if ($this->user->access_override_plan_id) {
                app(TrafficPackageService::class)->syncAccessProfile($this->user);
            }

            $order->status = Order::STATUS_COMPLETED;
            if (!$order->save()) {
                throw new \RuntimeException('订单信息保存失败');
            }
            app(TelegramGroupEligibilityService::class)->grantFromOrder($order);
            return $order;
        });

        if (!$openedOrder) {
            return;
        }

        $order = $this->order = $openedOrder;

        // Recharge has no subscription, commission or entitlement side effects.
        if ($order->isRecharge()) {
            return;
        }

        $eventId = match ((int) $order->type) {
            Order::TYPE_NEW_PURCHASE => admin_setting('new_order_event_id', 0),
            Order::TYPE_RENEWAL => admin_setting('renew_order_event_id', 0),
            Order::TYPE_UPGRADE => admin_setting('change_order_event_id', 0),
            default => 0,
        };

        if ($this->shouldSkipOpenEvent($order)) {
            $eventId = 0;
        }

        if ($eventId && (string) $order->period !== Plan::PERIOD_ONETIME && (int) $order->type !== Order::TYPE_TRAFFIC_PACKAGE) {
            $this->openEvent($eventId);
        }

        HookManager::call('order.open.after', $order);
    }


    public function setOrderType(User $user)
    {
        $order = $this->order;
        if ($order->period === Order::PERIOD_TRAFFIC_PACKAGE) {
            $order->type = Order::TYPE_TRAFFIC_PACKAGE;
        } else if ($order->period === Plan::PERIOD_ONETIME) {
            $order->type = Order::TYPE_TRAFFIC_PACKAGE;
        } else if ($order->period === Plan::PERIOD_RESET_TRAFFIC) {
            $order->type = Order::TYPE_RESET_TRAFFIC;
        } else if ($user->plan_id !== NULL && (int) $order->plan_id !== (int) $user->plan_id
            && ($user->custom_pending_order_id || $user->expired_at > Carbon::now()->timestamp || $user->expired_at === NULL)) {
            if (!(int) admin_setting('plan_change_enable', 1))
                throw new ApiException('目前不允许更改订阅，请联系客服或提交工单操作');
            $order->type = Order::TYPE_UPGRADE;
            if ((int) admin_setting('surplus_enable', 1) && !Plan::find($user->plan_id)?->isPrivate())
                $this->getSurplusValue($user, $order);
            if ($order->surplus_amount >= $order->total_amount) {
                $order->refund_amount = (int) ($order->surplus_amount - $order->total_amount);
                $order->total_amount = 0;
            } else {
                $order->total_amount = (int) ($order->total_amount - $order->surplus_amount);
            }
        } else if ($order->no_proration && (int) $order->plan_id === (int) $user->plan_id) {
            $order->type = Order::TYPE_RENEWAL;
        } else if ($this->isProratedRenewalCandidate($user, $order)) {
            $order->type = Order::TYPE_RENEWAL;
            $this->applyRenewalSurplusCredit($user, $order);
            $this->applyCappedSurplusCredit($order);
        } else if (($user->expired_at === null || $user->expired_at > Carbon::now()->timestamp) && $order->plan_id == $user->plan_id) { // 用户订阅未过期或按流量订阅 且购买订阅与当前订阅相同 === 续费
            $order->type = Order::TYPE_RENEWAL;
        } else { // 新购
            $order->type = Order::TYPE_NEW_PURCHASE;
        }
    }

    public function setVipDiscount(User $user)
    {
        $order = $this->order;
        if ($user->discount) {
            $order->discount_amount = $order->discount_amount + ($order->total_amount * ($user->discount / 100));
        }
        $order->total_amount = $order->total_amount - $order->discount_amount;
    }

    public function setInvite(User $user): void
    {
        $order = $this->order;
        if ($user->invite_user_id && ($order->total_amount <= 0))
            return;
        $order->invite_user_id = $user->invite_user_id;
        $inviter = User::find($user->invite_user_id);
        if (!$inviter)
            return;
        $commissionType = (int) $inviter->commission_type;
        if ($commissionType === User::COMMISSION_TYPE_SYSTEM) {
            $commissionType = (bool) admin_setting('commission_first_time_enable', true) ? User::COMMISSION_TYPE_ONETIME : User::COMMISSION_TYPE_PERIOD;
        }
        $isCommission = false;
        switch ($commissionType) {
            case User::COMMISSION_TYPE_PERIOD:
                $isCommission = true;
                break;
            case User::COMMISSION_TYPE_ONETIME:
                $isCommission = !$this->haveValidOrder($user);
                break;
        }

        if (!$isCommission)
            return;
        if ($inviter->commission_rate) {
            $order->commission_balance = $order->total_amount * ($inviter->commission_rate / 100);
        } else {
            $order->commission_balance = $order->total_amount * (admin_setting('invite_commission', 10) / 100);
        }
    }

    private function haveValidOrder(User $user): Order|null
    {
        return Order::where('user_id', $user->id)
            ->where('type', '!=', Order::TYPE_RECHARGE)
            ->whereNotIn('status', [Order::STATUS_PENDING, Order::STATUS_CANCELLED, Order::STATUS_REFUNDED])
            ->first();
    }

    /**
     * 计算支付方式手续费/优惠调整额与最终实付金额（单位：分）。
     * 正数表示加收手续费，负数表示支付优惠；折后实付金额保底不少于 1 分（¥0.01）。
     */
    public static function calculatePaymentAdjustment(
        int $orderAmount,
        float|int|string|null $percent,
        int|string|null $fixed
    ): array {
        if ($orderAmount <= 0) {
            return ['handling_amount' => null, 'payable_amount' => max(0, $orderAmount)];
        }
        $percentValue = is_numeric($percent) ? (float) $percent : 0.0;
        $fixedValue = is_numeric($fixed) ? (int) $fixed : 0;
        if ($percentValue == 0.0 && $fixedValue === 0) {
            return ['handling_amount' => null, 'payable_amount' => $orderAmount];
        }
        $rawHandling = (int) round(($orderAmount * ($percentValue / 100)) + $fixedValue);
        $payableAmount = max(1, $orderAmount + $rawHandling);
        $effectiveHandling = $payableAmount - $orderAmount;
        return [
            'handling_amount' => $effectiveHandling === 0 ? null : $effectiveHandling,
            'payable_amount' => $payableAmount,
        ];
    }

    /**
     * 获取订单扣除支付方式优惠后的实际现金支付额（正数手续费不计入折抵/退款基数）。
     */
    public static function effectivePaidAmount(Order $order): int
    {
        return max(0, (int) $order->total_amount + min(0, (int) ($order->handling_amount ?? 0)));
    }

    /** Use exactly the same remaining-value calculation as a change of subscription. */
    public static function subscriptionSurplus(User $user, ?int $calculatedAt = null): array
    {
        $value = new Order();
        if ((int) admin_setting('surplus_enable', 1) && !Plan::find($user->plan_id)?->isPrivate()) {
            (new self($value))->getSurplusValue($user, $value, $calculatedAt);
        }
        return [
            'amount' => (int) ($value->surplus_amount ?? 0),
            'order_ids' => $value->surplus_order_ids ?? [],
        ];
    }

    private function getSurplusValue(User $user, Order $order, ?int $calculatedAt = null)
    {
        if ($user->expired_at === NULL) {
            $lastOneTimeOrder = Order::where('user_id', $user->id)
                ->where('period', Plan::PERIOD_ONETIME)
                ->where('status', Order::STATUS_COMPLETED)
                ->where('no_proration', false)
                ->orderBy('id', 'DESC')
                ->first();
            if (!$lastOneTimeOrder)
                return;
            $nowUserTraffic = Helper::transferToGB($user->transfer_enable);
            if (!$nowUserTraffic)
                return;
            $paidTotalAmount = (self::effectivePaidAmount($lastOneTimeOrder) + $lastOneTimeOrder->balance_amount);
            if (!$paidTotalAmount)
                return;
            $trafficUnitPrice = $paidTotalAmount / $nowUserTraffic;
            $notUsedTraffic = $nowUserTraffic - Helper::transferToGB($user->u + $user->d);
            $result = $trafficUnitPrice * $notUsedTraffic;
            $order->surplus_amount = (int) ($result > 0 ? $result : 0);
            $order->surplus_order_ids = Order::where('user_id', $user->id)
                ->where('period', '!=', Plan::PERIOD_RESET_TRAFFIC)
                ->where('status', Order::STATUS_COMPLETED)
                ->where('no_proration', false)
                ->pluck('id')
                ->all();
        } else {
            $orders = self::currentPeriodOrders($user);

            if ($orders->isEmpty()) {
                $order->surplus_amount = 0;
                $order->surplus_order_ids = [];
                return;
            }

            $orderAmountSum = $orders->sum(fn($item) => self::effectivePaidAmount($item) + $item->balance_amount + $item->surplus_amount - $item->refund_amount);
            $orderMonthSum = $orders->sum(fn($item) => self::STR_TO_TIME[PlanService::getPeriodKey($item->period)] ?? 0);
            $firstOrderAt = $orders->min('created_at');
            $expiredAt = Carbon::createFromTimestamp($firstOrderAt)->addMonths($orderMonthSum);

            $now = $calculatedAt === null ? now() : Carbon::createFromTimestamp($calculatedAt);
            $totalSeconds = $expiredAt->timestamp - $firstOrderAt;
            $remainSeconds = max(0, $expiredAt->timestamp - $now->timestamp);
            $cycleRatio = $totalSeconds > 0 ? $remainSeconds / $totalSeconds : 0;

            $plan = Plan::find($user->plan_id);
            $totalTraffic = $plan?->transfer_enable * $orderMonthSum;
            $usedTraffic = Helper::transferToGB($user->u + $user->d);
            $remainTraffic = max(0, $totalTraffic - $usedTraffic);
            $trafficRatio = $totalTraffic > 0 ? $remainTraffic / $totalTraffic : 0;

            $ratio = $cycleRatio;
            if (admin_setting('change_order_event_id', 0) == 1) {
                $ratio = min($cycleRatio, $trafficRatio);
            }


            $order->surplus_amount = (int) max(0, $orderAmountSum * $ratio);
            $order->surplus_order_ids = $orders->pluck('id')->all();
        }
    }

    private function isProratedRenewalCandidate(User $user, Order $order): bool
    {
        return $user->plan_id !== null
            && (int) $order->plan_id === (int) $user->plan_id
            && $user->expired_at !== null
            && (int) $user->expired_at > Carbon::now()->timestamp
            && isset(self::STR_TO_TIME[PlanService::getPeriodKey((string) $order->period)]);
    }

    public static function currentPeriodOrders(User $user): \Illuminate\Database\Eloquent\Collection
    {
        $query = Order::query()
            ->where('user_id', $user->id)
            ->whereNotIn('period', [Plan::PERIOD_RESET_TRAFFIC, Plan::PERIOD_ONETIME])
            ->where('type', '!=', Order::TYPE_TRAFFIC_PACKAGE)
            ->where('status', Order::STATUS_COMPLETED)
            ->where('no_proration', false);
        $scope = $user->support_plan_order_scope;
        if ($scope && (int) $scope['plan_id'] === (int) $user->plan_id) {
            // Carry only the original entitlement across a support switch. Earlier
            // purchases of the destination plan may still have completed status.
            $query->where(function ($matched) use ($scope, $user) {
                $matched->whereIn('id', $scope['order_ids'])
                    ->orWhere(function ($subsequent) use ($scope, $user) {
                        $subsequent->where('id', '>', $scope['through_id'])->where('plan_id', $user->plan_id);
                    });
            });
        } else {
            $query->where('plan_id', $user->plan_id);
        }
        // Expiry does not close historical orders. A new purchase starts a new
        // entitlement; its earlier orders must not contribute value or commission.
        $startId = (clone $query)->whereIn('type', [Order::TYPE_NEW_PURCHASE, Order::TYPE_UPGRADE])->max('id');
        if ($startId !== null) $query->where('id', '>=', $startId);
        return $query->orderBy('id')->get();
    }

    private function applyRenewalSurplusCredit(User $user, Order $order): void
    {
        $orders = self::currentPeriodOrders($user);

        if ($orders->isEmpty()) {
            $order->surplus_amount = 0;
            $order->surplus_order_ids = [];
            return;
        }

        $orderAmountSum = $orders->sum(fn($item) => self::effectivePaidAmount($item) + $item->balance_amount + $item->surplus_amount - $item->refund_amount);
        $orderMonthSum = $orders->sum(fn($item) => self::STR_TO_TIME[PlanService::getPeriodKey($item->period)] ?? 0);
        $firstOrderAt = $orders->min('created_at');
        $expiredAt = Carbon::createFromTimestamp($firstOrderAt)->addMonths($orderMonthSum);

        $now = now();
        $totalSeconds = $expiredAt->timestamp - $firstOrderAt;
        $remainSeconds = max(0, $expiredAt->timestamp - $now->timestamp);
        $cycleRatio = $totalSeconds > 0 ? $remainSeconds / $totalSeconds : 0;

        $plan = Plan::find($user->plan_id);
        $totalTraffic = $plan?->transfer_enable * $orderMonthSum;
        $usedTraffic = Helper::transferToGB($user->u + $user->d);
        $remainTraffic = max(0, $totalTraffic - $usedTraffic);
        $trafficRatio = $totalTraffic > 0 ? $remainTraffic / $totalTraffic : 0;

        $ratio = min($cycleRatio, $trafficRatio);

        $order->surplus_amount = (int) max(0, $orderAmountSum * $ratio);
        $order->surplus_order_ids = $orders->pluck('id')->all();
    }

    private function applyCappedSurplusCredit(Order $order): void
    {
        $order->surplus_amount = (int) max(0, $order->surplus_amount ?? 0);

        if ($order->surplus_amount <= 0) {
            $order->refund_amount = 0;
            return;
        }

        $cappedSurplus = (int) min($order->surplus_amount, $order->total_amount);
        $order->surplus_amount = $cappedSurplus;
        $order->total_amount = (int) max(0, $order->total_amount - $cappedSurplus);
        $order->refund_amount = 0;
    }

    public function paid(string $callbackNo)
    {
        $this->paymentApplied = false;
        $order = $this->order;
        if ($order->status !== Order::STATUS_PENDING)
            return true;
        // A repeated callback holding a stale model must not reopen a completed order.
        $updated = Order::whereKey($order->id)->where('status', Order::STATUS_PENDING)->update([
            'status' => Order::STATUS_PROCESSING,
            'paid_at' => time(),
            'callback_no' => $callbackNo,
        ]);
        if (!$updated) return true;
        $this->paymentApplied = true;
        $order->refresh();
        try {
            OrderHandleJob::dispatchSync($order->trade_no);
        } catch (\Exception $e) {
            Log::error($e);
            return false;
        }
        return true;
    }

    public function wasPaymentApplied(): bool
    {
        return $this->paymentApplied;
    }

    public function cancel(): bool
    {
        try {
            $cancelledOrder = DB::transaction(function () {
                $order = $this->lockCurrentOrderWhenStatus(Order::STATUS_PENDING);
                if (!$order) {
                    return null;
                }

                HookManager::call('order.cancel.before', $order);
                $order->status = Order::STATUS_CANCELLED;
                if (!$order->save()) {
                    throw new \RuntimeException('Failed to save order status.');
                }
                if ($order->balance_amount) {
                    $userService = new UserService();
                    if (!$userService->addBalance($order->user_id, $order->balance_amount)) {
                        throw new \RuntimeException('Failed to add balance.');
                    }
                }

                return $order;
            });

            if (!$cancelledOrder) {
                return false;
            }

            $this->order = $cancelledOrder;
            HookManager::call('order.cancel.after', $cancelledOrder);
            return true;
        } catch (\Exception $e) {
            Log::error($e);
            return false;
        }
    }

    private function setSpeedLimit($speedLimit)
    {
        $this->user->speed_limit = $speedLimit;
    }

    private function setDeviceLimit($deviceLimit)
    {
        $this->user->device_limit = $deviceLimit;
    }

    private function buyByPeriod(Order $order, ?Plan $plan)
    {
        if (!$plan) {
            throw new ApiException(__('Subscription plan does not exist'));
        }

        // Close the former entitlement even when it has no transferable credit.
        if ((int) $this->user->plan_id !== (int) $plan->id
            && ($plan->isPrivate() || Plan::find($this->user->plan_id)?->isPrivate())) {
            Order::where('user_id', $this->user->id)
                ->where('id', '!=', $order->id)
                ->where('status', Order::STATUS_COMPLETED)
                ->whereIn('period', array_keys(self::STR_TO_TIME))
                ->update(['status' => Order::STATUS_DISCOUNTED]);
        }
        if ($plan->isCustom()) {
            $this->user->fill([
                'plan_id' => $plan->id,
                'group_id' => null,
                'expired_at' => 0,
                'transfer_enable' => 0,
                'u' => 0,
                'd' => 0,
                'next_reset_at' => null,
                'custom_pending_order_id' => $order->id,
            ]);
            return;
        }
        $this->user->custom_pending_order_id = null;
        if ($plan->isExclusive() && (int) $order->type === Order::TYPE_RENEWAL) {
            $this->user->group_id = $plan->group_id;
            $wasExpired = (int) $this->user->expired_at <= time();
            $this->user->expired_at = $this->getTime($order->period, max(time(), (int) $this->user->expired_at));
            if ($wasExpired) {
                $this->user->transfer_enable = $plan->transfer_enable * 1073741824;
                app(TrafficResetService::class)->performReset($this->user, TrafficResetLog::SOURCE_ORDER);
            }
            return;
        }

        // change plan process
        if ((int) $order->type === Order::TYPE_UPGRADE) {
            $this->user->expired_at = time();
        }

        if ($this->shouldRestartPeriodOnRenewal($order)) {
            $this->user->expired_at = time();
        }
        $this->user->transfer_enable = $plan->transfer_enable * 1073741824;
        // 从一次性转换到循环或者新购的时候，重置流量
        if ($this->shouldRestartPeriodOnRenewal($order)) {
            app(TrafficResetService::class)->performReset($this->user, TrafficResetLog::SOURCE_ORDER);
        } else if ($this->user->expired_at === NULL || $order->type === Order::TYPE_NEW_PURCHASE) {
            app(TrafficResetService::class)->performReset($this->user, TrafficResetLog::SOURCE_ORDER);
        }
        $this->user->plan_id = $plan->id;
        $this->user->group_id = $plan->group_id;
        $this->user->expired_at = $this->getTime($order->period, $this->user->expired_at);
    }

    private function shouldRestartPeriodOnRenewal(Order $order): bool
    {
        return !$order->no_proration && (int) $order->type === Order::TYPE_RENEWAL
            && is_array($order->surplus_order_ids);
    }

    private function shouldSkipOpenEvent(Order $order): bool
    {
        return $order->no_proration || $this->shouldRestartPeriodOnRenewal($order);
    }

    private function buyTrafficPackage(Order $order, TrafficPackage $trafficPackage): void
    {
        app(TrafficPackageService::class)->createFromOrder($order, $this->user, $trafficPackage);
    }

    private function buyLegacyTrafficPackage(Order $order, ?Plan $plan): void
    {
        if (!$plan) {
            throw new ApiException(__('Subscription plan does not exist'));
        }

        app(TrafficPackageService::class)->createFromLegacyPlanOrder($order, $this->user, $plan);
    }

    /**
     * 计算套餐到期时间
     * @param string $periodKey
     * @param int $timestamp
     * @return int
     * @throws ApiException
     */
    private function getTime(string $periodKey, ?int $timestamp = null): int
    {
        $timestamp = $timestamp < time() ? time() : $timestamp;
        $periodKey = PlanService::getPeriodKey($periodKey);

        if (isset(self::STR_TO_TIME[$periodKey])) {
            $months = self::STR_TO_TIME[$periodKey];
            return Carbon::createFromTimestamp($timestamp)->addMonths($months)->timestamp;
        }

        throw new ApiException('无效的套餐周期');
    }

    private function openEvent($eventId)
    {
        switch ((int) $eventId) {
            case 0:
                break;
            case 1:
                app(TrafficResetService::class)->performReset($this->user, TrafficResetLog::SOURCE_ORDER);
                break;
        }
    }

    protected function applyCoupon(string $couponCode): void
    {
        $couponService = new CouponService($couponCode);
        if (!$couponService->use($this->order)) {
            throw new ApiException(__('Coupon failed'));
        }
        $this->order->coupon_id = $couponService->getId();
    }

    /**
     * Summary of handleUserBalance
     * @param User $user
     * @param UserService $userService
     * @return void
     */
    protected function handleUserBalance(User $user, UserService $userService): void
    {
        $remainingBalance = $user->balance - $this->order->total_amount;

        if ($remainingBalance >= 0) {
            if (!$userService->addBalance($this->order->user_id, -$this->order->total_amount)) {
                throw new ApiException(__('Insufficient balance'));
            }
            $this->order->balance_amount = $this->order->total_amount;
            $this->order->total_amount = 0;
        } else {
            if (!$userService->addBalance($this->order->user_id, -$user->balance)) {
                throw new ApiException(__('Insufficient balance'));
            }
            $this->order->balance_amount = $user->balance;
            $this->order->total_amount = $this->order->total_amount - $user->balance;
        }
    }
}
