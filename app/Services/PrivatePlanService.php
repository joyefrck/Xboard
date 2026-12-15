<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Models\Order;
use App\Models\Plan;
use App\Models\Server;
use App\Models\ServerGroup;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/** Private plans reuse normal orders and the existing admin user editor. */
class PrivatePlanService
{
    /** Save and deliver in one transaction, so a failed delivery never leaves a half-bound plan. */
    public function savePlan(array $params, bool $forceUpdate = false): Plan
    {
        return DB::transaction(function () use ($params, $forceUpdate) {
            $existing = !empty($params['id']) ? Plan::find($params['id']) : null;
            if (!empty($params['id']) && !$existing) {
                throw new ApiException('该订阅不存在');
            }
            $type = $params['plan_type'] ?? $existing?->plan_type ?? Plan::TYPE_STANDARD;
            $owner = null;
            if ($type === Plan::TYPE_EXCLUSIVE) {
                if (array_key_exists('owner_email', $params)) {
                    $owner = $this->lockOwner((string) $params['owner_email']);
                    $params['owner_user_id'] = $owner->id;
                } else {
                    $owner = User::whereKey($params['owner_user_id'] ?? $existing?->owner_user_id)
                        ->lockForUpdate()->first();
                }
                if (!$owner) throw new ApiException('请选择专属套餐绑定的用户');
            }
            unset($params['owner_email']);
            // Match the user editor's user -> plan lock order.
            $existing = $existing ? Plan::whereKey($existing->id)->lockForUpdate()->firstOrFail() : null;
            $prepared = $this->preparePlan($params, $existing);
            $plan = $existing ?? new Plan();
            $plan->fill($prepared);
            $plan->save();

            if ($plan->isExclusive()) {
                if ($owner->custom_pending_order_id || (int) $owner->plan_id !== (int) $plan->id) {
                    $this->deliver($owner, $plan);
                }
            }
            if ($forceUpdate && !$plan->isCustom()) {
                User::where('plan_id', $plan->id)->update([
                    'group_id' => $plan->group_id,
                    'transfer_enable' => $plan->transfer_enable * 1073741824,
                    'speed_limit' => $plan->speed_limit,
                    'device_limit' => $plan->device_limit,
                ]);
            }
            return $plan;
        });
    }

    private function lockOwner(string $email): User
    {
        $email = trim($email);
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new ApiException('请填写有效的绑定用户邮箱');
        }
        $matches = User::whereRaw('LOWER(email) = ?', [strtolower($email)])
            ->lockForUpdate()->limit(2)->get();
        if ($matches->count() !== 1) {
            throw new ApiException('未找到唯一对应的用户，请检查绑定邮箱');
        }
        return $matches->first();
    }

    private function deliver(User $owner, Plan $plan): void
    {
        if (!$owner->update($this->assignment($owner, ['plan_id' => $plan->id]))) {
            throw new ApiException('开通专属套餐失败，请重试');
        }
        $owner->unsetRelation('plan');
        app(TrafficResetService::class)->setInitialResetTime($owner);
    }

    /** Rebind only through an explicit admin action, never through an ordinary edit. */
    public function reusePlan(int $id, int $expectedOwnerId, int $expectedGroupId, string $email): Plan
    {
        return DB::transaction(function () use ($id, $expectedOwnerId, $expectedGroupId, $email) {
            $owner = $this->lockOwner($email);
            $previous = $expectedOwnerId ? User::whereKey($expectedOwnerId)->lockForUpdate()->first() : null;
            $plan = Plan::whereKey($id)->lockForUpdate()->first();
            if (!$plan?->isExclusive() || (int) $plan->owner_user_id !== $expectedOwnerId
                || (int) $plan->group_id !== $expectedGroupId) {
                throw new ApiException('套餐归属或权限组已变更，请刷新后重试');
            }
            if (!$owner->custom_pending_order_id || !Plan::whereKey($owner->plan_id)->lockForUpdate()->first()?->isCustom()) {
                throw new ApiException('新用户没有待开通的私人定制订单');
            }
            if ($owner->banned) {
                throw new ApiException('新用户已被封禁，无法开通专属套餐');
            }
            if (Order::where('plan_id', $id)->whereIn('status', [Order::STATUS_PENDING, Order::STATUS_PROCESSING])
                ->lockForUpdate()->first(['id'])) {
                throw new ApiException('该套餐有待支付或开通中的订单，请先处理订单');
            }
            if (User::where('plan_id', $id)->where('id', '!=', $expectedOwnerId)->lockForUpdate()->first(['id'])) {
                throw new ApiException('该套餐仍有其他关联用户，请先核对用户归属');
            }
            if ($previous && (int) $previous->plan_id === $id) {
                if ($previous->expired_at === null || $previous->expired_at > time() || $previous->custom_pending_order_id) {
                    throw new ApiException('原用户的套餐仍有效，暂不能复用');
                }
                if (!$previous->update([
                    'plan_id' => null, 'group_id' => null, 'transfer_enable' => 0,
                    'speed_limit' => null, 'device_limit' => null, 'next_reset_at' => null,
                ])) {
                    throw new ApiException('解除原用户绑定失败，请重试');
                }
                // Preserve any access granted by a separately purchased traffic package.
                app(TrafficPackageService::class)->syncAccessProfile($previous);
            }

            // The admin list displays the current owner separately. Keep the reusable name neutral.
            $oldAddresses = array_filter([$previous?->email]);
            if (str_contains($plan->name, '@')) {
                // The original account may have changed its email or been deleted.
                preg_match_all('/[a-z0-9._%+\-]+@[a-z0-9.\-]+\.[a-z]{2,}/i', $plan->name, $matches);
                $oldAddresses = array_unique(array_merge($oldAddresses, $matches[0]));
                $plan->name = '专属套餐 #' . $id;
            }
            if ($oldAddresses) {
                $plan->content = $plan->content === null ? null : str_ireplace($oldAddresses, '', $plan->content);
                $plan->tags = $plan->tags === null ? null : array_values(array_filter(
                    str_ireplace($oldAddresses, '', $plan->tags), fn ($tag) => trim($tag) !== ''
                ));
            }
            if (!$plan->update(['owner_user_id' => $owner->id, 'show' => false, 'sell' => false])) {
                throw new ApiException('保存专属套餐失败，请重试');
            }
            // Rechecks exclusive group, visible nodes and the paid order before committing.
            $this->deliver($owner, $plan);
            return $plan;
        }, 3);
    }

    public function preparePlan(array $params, ?Plan $existing = null): array
    {
        $plan = $existing ? clone $existing : new Plan();
        $plan->fill($params);
        $plan->plan_type ??= Plan::TYPE_STANDARD;
        if ($existing && $existing->plan_type !== $plan->plan_type
            && ($existing->users()->exists() || $existing->orders()->exists())) {
            throw new ApiException('已有用户或订单的套餐不能修改套餐类型');
        }
        if ($existing?->isExclusive() && (int) $existing->owner_user_id !== (int) $plan->owner_user_id) {
            throw new ApiException('如需更换绑定用户，请在用户专属列表点击「复用」');
        }
        if ($plan->isPrivate() && (float) ($plan->prices[Plan::PERIOD_ONETIME] ?? 0) > 0) {
            throw new ApiException('私人定制和专属套餐仅支持周期订阅，不支持一次性流量包');
        }
        if ($plan->isCustom()) {
            $params['capacity_limit'] = null;
            $params['group_id'] = null;
            $params['owner_user_id'] = null;
            if ((float) ($plan->prices[Plan::PERIOD_RESET_TRAFFIC] ?? 0) > 0) {
                throw new ApiException('待人工开通的定制商品不支持购买流量重置');
            }
        } elseif ($plan->isExclusive()) {
            if (!$plan->owner_user_id || !User::whereKey($plan->owner_user_id)->exists()) {
                throw new ApiException('请选择专属套餐绑定的用户');
            }
            $this->assertExclusiveGroup($plan);
            $params['show'] = false;
            $params['sell'] = false;
        } else {
            $params['owner_user_id'] = null;
            if ($plan->group_id && Plan::where('plan_type', Plan::TYPE_EXCLUSIVE)
                ->where('group_id', $plan->group_id)->where('id', '!=', $plan->id ?? 0)->exists()) {
                throw new ApiException('该权限组已用于专属套餐，不能分配给普通套餐');
            }
        }
        return $params;
    }

    public function assertExclusiveGroup(Plan $plan, bool $requireNode = false): void
    {
        if (!$plan->group_id) {
            throw new ApiException('专属套餐必须使用独立权限组');
        }
        if (!ServerGroup::whereKey($plan->group_id)->lockForUpdate()->first()) {
            throw new ApiException('专属权限组不存在');
        }
        if (Plan::where('group_id', $plan->group_id)->where('id', '!=', $plan->id ?? 0)->exists()
            || User::where('group_id', $plan->group_id)->where('id', '!=', $plan->owner_user_id)->exists()) {
            throw new ApiException('该权限组已被其他套餐或用户使用，请创建独立权限组');
        }
        $nodes = Server::whereJsonContains('group_ids', (string) $plan->group_id)->get();
        if ($requireNode && !$nodes->contains(fn ($node) => (bool) $node->show)) {
            throw new ApiException('请先为专属权限组配置可用节点');
        }
        if ($nodes->contains(fn ($node) => count($node->group_ids ?? []) !== 1)) {
            throw new ApiException('专属节点不能同时绑定其他权限组');
        }
    }

    /** Called with the user locked, in the same transaction as the admin update. */
    public function assignment(User $user, array $params): array
    {
        if (array_key_exists('expected_custom_order_id', $params)) {
            if ((int) $params['expected_custom_order_id'] !== (int) $user->custom_pending_order_id) {
                throw new ApiException('用户定制状态已变更，请刷新后重试');
            }
            unset($params['expected_custom_order_id']);
        }
        if (!array_key_exists('plan_id', $params)) {
            if ($user->custom_pending_order_id) {
                return array_merge($params, $this->pendingAttributes($user));
            }
            return $params;
        }
        $plan = $params['plan_id'] ? Plan::lockForUpdate()->find($params['plan_id']) : null;
        if ($params['plan_id'] && !$plan) {
            throw new ApiException('订阅计划不存在');
        }
        if ($plan?->isExclusive()) {
            if ((int) $plan->owner_user_id !== (int) $user->id) {
                throw new ApiException('该专属套餐仅能分配给绑定用户');
            }
            if (!$user->custom_pending_order_id && (int) $user->plan_id !== (int) $plan->id) {
                throw new ApiException('该用户没有待开通的定制订单，请先购买私人定制');
            }
            $this->assertExclusiveGroup($plan, true);
        }
        if ($plan?->isCustom()) {
            if ((int) $user->plan_id !== (int) $plan->id || !$user->custom_pending_order_id) {
                throw new ApiException('私人定制商品须通过订单购买，开通时请选择用户专属套餐');
            }
            return array_merge($params, $this->pendingAttributes($user));
        }
        if ($user->custom_pending_order_id) {
            if (!$plan?->isExclusive()) {
                throw new ApiException('该用户正在等待定制开通，请选择绑定此用户的专属套餐；换购普通套餐请通过订单完成');
            }
            $order = Order::whereKey($user->custom_pending_order_id)->lockForUpdate()->first();
            if (!$order || (int) $order->user_id !== (int) $user->id
                || (int) $order->plan_id !== (int) $user->plan_id
                || (int) $order->status !== Order::STATUS_COMPLETED || !$order->no_proration) {
                throw new ApiException('待开通订单无效，请检查订单状态');
            }
            $months = OrderService::STR_TO_TIME[PlanService::getPeriodKey($order->period)] ?? null;
            if (!$months) {
                throw new ApiException('待开通订单的购买周期无效');
            }
            $params = array_merge($params, [
                'expired_at' => Carbon::now()->addMonths($months)->timestamp,
                'transfer_enable' => $plan->transfer_enable * 1073741824,
                'speed_limit' => $plan->speed_limit,
                'device_limit' => $plan->device_limit,
                'u' => 0,
                'd' => 0,
                'next_reset_at' => null,
                'last_reset_at' => time(),
                'custom_pending_order_id' => null,
            ]);
        }
        $params['group_id'] = $plan?->group_id;
        return $params;
    }

    private function pendingAttributes(User $user): array
    {
        return [
            'plan_id' => $user->plan_id,
            'group_id' => null,
            'transfer_enable' => 0,
            'expired_at' => 0,
            'next_reset_at' => null,
        ];
    }
}
