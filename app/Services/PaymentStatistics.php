<?php

namespace App\Services;

use App\Models\Order;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class PaymentStatistics
{
    private const ARCHIVE = 'v2_archived_payments';
    private const EXCLUDED = [Order::STATUS_PENDING, Order::STATUS_CANCELLED];

    /**
     * 调用方须在同一事务中锁定用户并删除账号。锁住所有订单，避免待支付订单在归档后变成已支付。
     */
    public static function archiveAndDeleteOrders(User $user): void
    {
        if (DB::transactionLevel() === 0) {
            throw new \LogicException('订单归档必须与账号删除在同一事务中执行');
        }

        $orders = $user->orders()->orderBy('paid_at')->orderBy('id')
            ->lockForUpdate()->get(['paid_at', 'status', 'total_amount']);
        $hasPaid = false;
        $payments = [];
        foreach ($orders as $order) {
            if ($order->paid_at === null || in_array((int) $order->status, self::EXCLUDED, true)) {
                continue;
            }
            // 与实时统计一致，零元订单保留笔数，但不占用首购。
            $first = !$hasPaid && $order->total_amount > 0;
            $payments[] = [
                'paid_at' => $order->paid_at,
                'total_amount' => $order->total_amount,
                'is_first' => $first,
            ];
            $hasPaid = $hasPaid || $first;
        }

        foreach (array_chunk($payments, 250) as $batch) {
            DB::table(self::ARCHIVE)->insert($batch);
        }
        $user->orders()->delete();
    }

    /** 单条 SQL 读取同一个快照，避免并发注销时重复或漏算。金额单位为分。 */
    public static function payments(int $startAt, int $endAt, bool $withFirstPayment = false): Builder
    {
        $live = Order::where('paid_at', '>=', $startAt)
            ->where('paid_at', '<', $endAt)
            ->whereNotIn('status', self::EXCLUDED)
            ->select(['paid_at', 'total_amount']);
        $archive = DB::table(self::ARCHIVE)
            ->where('paid_at', '>=', $startAt)
            ->where('paid_at', '<', $endAt)
            ->select(['paid_at', 'total_amount']);

        if ($withFirstPayment) {
            // 全历史首笔正金额付款，同秒支付按订单 ID 排序。
            $firstPayment = Order::from('v2_order as history')
                ->selectRaw('CASE WHEN history.id = v2_order.id THEN 1 ELSE 0 END')
                ->whereColumn('history.user_id', 'v2_order.user_id')
                ->whereNotNull('history.paid_at')
                ->whereNotIn('history.status', self::EXCLUDED)
                ->where('history.total_amount', '>', 0)
                ->orderBy('history.paid_at')
                ->orderBy('history.id')
                ->limit(1);
            $live->selectSub($firstPayment, 'is_first');
            $archive->addSelect('is_first');
        }

        return DB::query()->fromSub($live->toBase()->unionAll($archive), 'payments');
    }

    public static function total(int $startAt, int $endAt): int
    {
        return (int) self::payments($startAt, $endAt)->sum('total_amount');
    }
}
