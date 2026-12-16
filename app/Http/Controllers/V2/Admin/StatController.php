<?php

namespace App\Http\Controllers\V2\Admin;

use App\Http\Controllers\Controller;
use App\Models\CommissionLog;
use App\Models\Order;
use App\Models\Server;
use App\Models\Stat;
use App\Models\StatServer;
use App\Models\StatUser;
use App\Models\Ticket;
use App\Models\User;
use App\Services\DashboardCache;
use App\Services\NodeAutomation\AutomationService;
use App\Services\PaymentStatistics;
use App\Services\StatisticalService;
use App\Services\UserService;
use Illuminate\Http\Request;

class StatController extends Controller
{
    private $service;
    public function __construct(StatisticalService $service)
    {
        $this->service = $service;
    }
    public function getOverride(Request $request)
    {
        // 获取在线节点数
        $onlineNodes = Server::all()->filter(function ($server) {
            return !!$server->is_online;
        })->count();
        // 获取在线设备数和在线用户数
        $onlineDevices = User::where('t', '>=', time() - 600)
            ->sum('online_count');
        $onlineUsers = User::where('t', '>=', time() - 600)
            ->count();

        // 获取今日流量统计
        $todayStart = strtotime('today');
        $todayTraffic = StatServer::where('record_at', '>=', $todayStart)
            ->where('record_at', '<', time())
            ->selectRaw('SUM(u) as upload, SUM(d) as download, SUM(u + d) as total')
            ->first();

        // 获取本月流量统计
        $monthStart = strtotime(date('Y-m-1'));
        $monthTraffic = StatServer::where('record_at', '>=', $monthStart)
            ->where('record_at', '<', time())
            ->selectRaw('SUM(u) as upload, SUM(d) as download, SUM(u + d) as total')
            ->first();

        // 获取总流量统计
        $totalTraffic = StatServer::selectRaw('SUM(u) as upload, SUM(d) as download, SUM(u + d) as total')
            ->first();

        return [
            'data' => [
                'month_income' => PaymentStatistics::total($monthStart, time()),
                'month_register_total' => User::where('created_at', '>=', strtotime(date('Y-m-1')))
                    ->where('created_at', '<', time())
                    ->count(),
                'ticket_pending_total' => Ticket::awaitingAdminReply()
                    ->count(),
                'commission_pending_total' => Order::where('commission_status', 0)
                    ->where('invite_user_id', '!=', NULL)
                    ->whereNotIn('status', [0, 2])
                    ->where('commission_balance', '>', 0)
                    ->count(),
                'day_income' => PaymentStatistics::total($todayStart, time()),
                'last_month_income' => PaymentStatistics::total(strtotime('-1 month', $monthStart), $monthStart),
                'commission_month_payout' => CommissionLog::where('created_at', '>=', strtotime(date('Y-m-1')))
                    ->where('created_at', '<', time())
                    ->sum('get_amount'),
                'commission_last_month_payout' => CommissionLog::where('created_at', '>=', strtotime('-1 month', strtotime(date('Y-m-1'))))
                    ->where('created_at', '<', strtotime(date('Y-m-1')))
                    ->sum('get_amount'),
                // 新增统计数据
                'online_nodes' => $onlineNodes,
                'online_devices' => $onlineDevices,
                'online_users' => $onlineUsers,
                'today_traffic' => [
                    'upload' => $todayTraffic->upload ?? 0,
                    'download' => $todayTraffic->download ?? 0,
                    'total' => $todayTraffic->total ?? 0
                ],
                'month_traffic' => [
                    'upload' => $monthTraffic->upload ?? 0,
                    'download' => $monthTraffic->download ?? 0,
                    'total' => $monthTraffic->total ?? 0
                ],
                'total_traffic' => [
                    'upload' => $totalTraffic->upload ?? 0,
                    'download' => $totalTraffic->download ?? 0,
                    'total' => $totalTraffic->total ?? 0
                ]
            ]
        ];
    }

    /**
     * Get order statistics grouped by calendar day, month or year
     *
     * @param Request $request
     * @return array
     */
    public function getOrder(Request $request)
    {
        $request->validate([
            'start_date' => 'nullable|date_format:Y-m-d',
            'end_date' => ['nullable', 'date_format:Y-m-d', ...($request->filled('start_date') ? ['after_or_equal:start_date'] : [])],
            'period' => 'nullable|in:day,month,year',
            'type' => 'nullable|in:paid_total,paid_count,commission_total,commission_count',
        ]);

        $period = $request->input('period') ?: 'day';
        $format = match ($period) {
            'month' => 'Y-m',
            'year' => 'Y',
            default => 'Y-m-d',
        };
        $startDate = $request->input('start_date');
        $endDate = $request->input('end_date');

        // Expand month/year selections to complete calendar periods in the app timezone.
        if ($startDate) {
            $startDate = match ($period) {
                'month' => date('Y-m-01', strtotime($startDate)),
                'year' => date('Y-01-01', strtotime($startDate)),
                default => $startDate,
            };
        }
        if ($endDate) {
            $endDate = match ($period) {
                'month' => date('Y-m-t', strtotime($endDate)),
                'year' => date('Y-12-31', strtotime($endDate)),
                default => $endDate,
            };
        }

        $query = Stat::where('record_type', 'd');
        if ($startDate) {
            $query->where('record_at', '>=', strtotime($startDate));
        }
        if ($endDate) {
            $query->where('record_at', '<', strtotime($endDate . ' +1 day'));
        }
        $statistics = $query->orderBy('record_at', 'ASC')->get();

        $summary = [
            'paid_total' => 0,
            'paid_count' => 0,
            'commission_total' => 0,
            'commission_count' => 0,
            'start_date' => $startDate ?: date('Y-m-d', $statistics->first()?->record_at ?? time()),
            'end_date' => $endDate ?: date('Y-m-d', $statistics->last()?->record_at ?? time()),
            'avg_paid_amount' => 0,
            'avg_commission_amount' => 0,
        ];

        $periodStats = [];
        foreach ($statistics as $statistic) {
            $date = date($format, $statistic->record_at);
            if (!isset($periodStats[$date])) {
                $periodStats[$date] = [
                    'date' => $date,
                    'paid_total' => 0,
                    'paid_count' => 0,
                    'commission_total' => 0,
                    'commission_count' => 0,
                ];
            }
            foreach (['paid_total', 'paid_count', 'commission_total', 'commission_count'] as $field) {
                $value = (int) $statistic[$field];
                $periodStats[$date][$field] += $value;
                $summary[$field] += $value;
            }
        }

        $list = [];
        foreach ($periodStats as $data) {
            if ($type = $request->input('type')) {
                $list[] = [
                    'date' => $data['date'],
                    'value' => $data[$type],
                    'type' => $this->getTypeLabel($type),
                ];
            } else {
                $data['avg_order_amount'] = $data['paid_count'] > 0
                    ? round($data['paid_total'] / $data['paid_count'], 2) : 0;
                $data['avg_commission_amount'] = $data['commission_count'] > 0
                    ? round($data['commission_total'] / $data['commission_count'], 2) : 0;
                $list[] = $data;
            }
        }

        // Calculate averages for summary
        if ($summary['paid_count'] > 0) {
            $summary['avg_paid_amount'] = round($summary['paid_total'] / $summary['paid_count'], 2);
        }
        if ($summary['commission_count'] > 0) {
            $summary['avg_commission_amount'] = round($summary['commission_total'] / $summary['commission_count'], 2);
        }

        // Add percentage calculations to summary
        $summary['commission_rate'] = $summary['paid_total'] > 0
            ? round(($summary['commission_total'] / $summary['paid_total']) * 100, 2)
            : 0;

        return [
            'code' => 0,
            'message' => 'success',
            'data' => [
                'list' => $list,
                'period' => $period,
                'summary' => $summary,
            ]
        ];
    }

    /**
     * Get human readable label for statistic type
     *
     * @param string $type
     * @return string
     */
    private function getTypeLabel(string $type): string
    {
        return match ($type) {
            'paid_total' => '收款金额',
            'paid_count' => '收款笔数',
            'commission_total' => '佣金金额(已发放)',
            'commission_count' => '佣金笔数(已发放)',
            default => $type
        };
    }

    // 获取当日实时流量排行
    public function getServerLastRank()
    {
        $data = $this->service->getServerRank();
        return $this->success(data: $data);
    }
    // 获取昨日节点流量排行
    public function getServerYesterdayRank()
    {
        $data = $this->service->getServerRank('yesterday');
        return $this->success($data);
    }

    public function getStatUser(Request $request)
    {
        $request->validate([
            'user_id' => 'required|integer'
        ]);

        $pageSize = $request->input('pageSize', 10);
        $records = StatUser::orderBy('record_at', 'DESC')
            ->where('user_id', $request->input('user_id'))
            ->paginate($pageSize);

        $data = $records->items();
        return [
            'data' => $data,
            'total' => $records->total(),
        ];
    }

    public function getStatRecord(Request $request)
    {
        return [
            'data' => $this->service->getStatRecord($request->input('type'))
        ];
    }

    private function incomeBreakdown(int $monthStart, int $todayStart, int $now): array
    {
        $rows = PaymentStatistics::payments($monthStart, $now, withFirstPayment: true)
            ->selectRaw('CASE WHEN paid_at >= ? THEN 1 ELSE 0 END AS is_today', [$todayStart])
            ->selectRaw('SUM(total_amount) AS total, SUM(CASE WHEN is_first = 1 THEN total_amount ELSE 0 END) AS first_total')
            ->groupBy('is_today')
            ->get();

        $today = $rows->firstWhere('is_today', 1);
        $dayTotal = (int) ($today->total ?? 0);
        $dayNew = (int) ($today->first_total ?? 0);
        $monthTotal = (int) $rows->sum('total');
        $monthNew = (int) $rows->sum('first_total');

        return [
            'todayIncome' => $dayTotal,
            'todayNewIncome' => $dayNew,
            'todayRepeatIncome' => $dayTotal - $dayNew,
            'currentMonthIncome' => $monthTotal,
            'currentMonthNewIncome' => $monthNew,
            'currentMonthRepeatIncome' => $monthTotal - $monthNew,
        ];
    }

    /**
     * Get comprehensive statistics data including income, users, and growth rates
     */
    public function getStats()
    {
        $todayStart = now()->startOfDay()->timestamp;
        return DashboardCache::remember('stats', (string) $todayStart, fn () => $this->dashboardStats($todayStart));
    }

    /** Only closed periods are reused across polls. Late corrections appear within five minutes. */
    private function comparisonStats(int $todayStart, int $currentMonthStart): array
    {
        $yesterdayStart = strtotime('-1 day', $todayStart);
        $lastMonthStart = strtotime('-1 month', $currentMonthStart);
        $twoMonthsAgoStart = strtotime('-2 months', $currentMonthStart);
        $yesterdayIncome = PaymentStatistics::total($yesterdayStart, $todayStart);
        $lastMonthIncome = PaymentStatistics::total($lastMonthStart, $currentMonthStart);
        $twoMonthsAgoIncome = PaymentStatistics::total($twoMonthsAgoStart, $lastMonthStart);
        $lastMonthCommissionPayout = CommissionLog::where('created_at', '>=', $lastMonthStart)
            ->where('created_at', '<', $currentMonthStart)
            ->sum('get_amount');
        $twoMonthsAgoCommission = CommissionLog::where('created_at', '>=', $twoMonthsAgoStart)
            ->where('created_at', '<', $lastMonthStart)
            ->sum('get_amount');
        $lastMonthNewUsers = User::where('created_at', '>=', $lastMonthStart)
            ->where('created_at', '<', $currentMonthStart)
            ->count();

        return compact('yesterdayIncome', 'lastMonthIncome', 'twoMonthsAgoIncome',
            'lastMonthCommissionPayout', 'twoMonthsAgoCommission', 'lastMonthNewUsers');
    }

    private function dashboardStats(int $todayStart): array
    {
        $currentMonthStart = strtotime(date('Y-m-01', $todayStart));
        $comparison = DashboardCache::remember('comparisons', (string) $todayStart,
            fn () => $this->comparisonStats($todayStart, $currentMonthStart), 300);
        $yesterdayIncome = $comparison['yesterdayIncome'];
        $lastMonthIncome = $comparison['lastMonthIncome'];
        $twoMonthsAgoIncome = $comparison['twoMonthsAgoIncome'];
        $lastMonthCommissionPayout = $comparison['lastMonthCommissionPayout'];
        $twoMonthsAgoCommission = $comparison['twoMonthsAgoCommission'];
        $lastMonthNewUsers = $comparison['lastMonthNewUsers'];

        $servers = Server::all(['id', 'parent_id', 'type', 'host']);
        $onlineNodes = $servers->filter(fn ($server) => $server->is_online)->count();

        // 获取在线设备数和在线用户数
        $online = User::where('t', '>=', time() - 600)
            ->selectRaw('COUNT(*) AS users, SUM(online_count) AS devices')->first();
        $onlineDevices = $online->devices ?? 0;
        $onlineUsers = (int) $online->users;

        // 获取今日流量统计
        $todayTraffic = StatServer::where('record_at', '>=', $todayStart)
            ->where('record_at', '<', time())
            ->selectRaw('SUM(u) as upload, SUM(d) as download, SUM(u + d) as total')
            ->first();

        // 获取本月流量统计
        $monthTraffic = StatServer::where('record_at', '>=', $currentMonthStart)
            ->where('record_at', '<', time())
            ->selectRaw('SUM(u) as upload, SUM(d) as download, SUM(u + d) as total')
            ->first();

        // 获取总流量统计
        $totalTraffic = StatServer::selectRaw('SUM(u) as upload, SUM(d) as download, SUM(u + d) as total')
            ->first();

        $income = $this->incomeBreakdown($currentMonthStart, $todayStart, time());
        $todayIncome = $income['todayIncome'];
        $currentMonthIncome = $income['currentMonthIncome'];

        // Current month commission payout
        $currentMonthCommissionPayout = CommissionLog::where('created_at', '>=', $currentMonthStart)
            ->where('created_at', '<', time())
            ->sum('get_amount');

        // Current month new users
        $currentMonthNewUsers = User::where('created_at', '>=', $currentMonthStart)
            ->where('created_at', '<', time())
            ->count();

        // Total users
        $totalUsers = User::count();

        // Keep the API field compatible; count currently usable plan/package access.
        $activeUsers = app(UserService::class)->getAvailableUsersQuery()->count();

        // Calculate growth rates
        $monthIncomeGrowth = $lastMonthIncome > 0 ? round(($currentMonthIncome - $lastMonthIncome) / $lastMonthIncome * 100, 1) : 0;
        $lastMonthIncomeGrowth = $twoMonthsAgoIncome > 0 ? round(($lastMonthIncome - $twoMonthsAgoIncome) / $twoMonthsAgoIncome * 100, 1) : 0;
        $commissionGrowth = $twoMonthsAgoCommission > 0 ? round(($lastMonthCommissionPayout - $twoMonthsAgoCommission) / $twoMonthsAgoCommission * 100, 1) : 0;
        $userGrowth = $lastMonthNewUsers > 0 ? round(($currentMonthNewUsers - $lastMonthNewUsers) / $lastMonthNewUsers * 100, 1) : 0;
        $dayIncomeGrowth = $yesterdayIncome > 0 ? round(($todayIncome - $yesterdayIncome) / $yesterdayIncome * 100, 1) : 0;

        // 获取待处理工单和佣金数据
        $ticketPendingTotal = Ticket::awaitingAdminReply()->count();
        $ticketTodayTotal = Ticket::where('created_at', '>=', $todayStart)
            ->where('created_at', '<', strtotime('+1 day', $todayStart))
            ->count();
        $commissionPendingTotal = Order::where('commission_status', 0)
            ->where('invite_user_id', '!=', NULL)
            ->whereIn('status', [Order::STATUS_COMPLETED])
            ->where('commission_balance', '>', 0)
            ->count();

        return [
            'data' => [
                // 收入相关
                ...$income,
                'dayIncomeGrowth' => $dayIncomeGrowth,
                'lastMonthIncome' => $lastMonthIncome,
                'monthIncomeGrowth' => $monthIncomeGrowth,
                'lastMonthIncomeGrowth' => $lastMonthIncomeGrowth,

                // 佣金相关
                'currentMonthCommissionPayout' => $currentMonthCommissionPayout,
                'lastMonthCommissionPayout' => $lastMonthCommissionPayout,
                'commissionGrowth' => $commissionGrowth,
                'commissionPendingTotal' => $commissionPendingTotal,

                // 用户相关
                'currentMonthNewUsers' => $currentMonthNewUsers,
                'totalUsers' => $totalUsers,
                'activeUsers' => $activeUsers,
                'userGrowth' => $userGrowth,
                'onlineUsers' => $onlineUsers,
                'onlineDevices' => $onlineDevices,

                // 工单相关
                'ticketPendingTotal' => $ticketPendingTotal,
                'ticketTodayTotal' => $ticketTodayTotal,

                // 节点相关
                'onlineNodes' => $onlineNodes,
                'nodeAutomation' => AutomationService::dashboardCounts($servers),

                // 流量统计
                'todayTraffic' => [
                    'upload' => $todayTraffic->upload ?? 0,
                    'download' => $todayTraffic->download ?? 0,
                    'total' => $todayTraffic->total ?? 0
                ],
                'monthTraffic' => [
                    'upload' => $monthTraffic->upload ?? 0,
                    'download' => $monthTraffic->download ?? 0,
                    'total' => $monthTraffic->total ?? 0
                ],
                'totalTraffic' => [
                    'upload' => $totalTraffic->upload ?? 0,
                    'download' => $totalTraffic->download ?? 0,
                    'total' => $totalTraffic->total ?? 0
                ]
            ]
        ];
    }

    /**
     * Get traffic ranking data for nodes or users
     * 
     * @param Request $request
     * @return array
     */
    public function getTrafficRank(Request $request)
    {
        $request->validate([
            'type' => 'required|in:node,user',
            'start_time' => 'nullable|integer|min:1000000000|max:9999999999',
            'end_time' => 'nullable|integer|min:1000000000|max:9999999999'
        ]);

        $type = $request->input('type');
        $startDate = (int) ($request->input('start_time') ?? strtotime('-7 days'));
        $endDate = (int) ($request->input('end_time') ?? time());
        $range = "$startDate:$endDate";
        $slot = crc32($range) % 32;
        [$currentData, $previousData] = DashboardCache::remember("rank:$type:$slot", $range,
            fn () => $this->trafficTotals($type, $startDate, $endDate));

        // Keep user emails out of shared cache, and resolve renames/deletions on every request.
        $ids = array_keys($currentData);
        $names = $type === 'node'
            ? Server::whereIn('id', $ids)->pluck('name', 'id')
            : User::whereIn('id', $ids)->pluck('email', 'id');
        $result = [];
        foreach ($currentData as $id => $value) {
            $previousValue = $previousData[$id] ?? 0;
            $change = $previousValue > 0 ? round(($value - $previousValue) / $previousValue * 100, 1) : 0;

            $name = $names->get($id) ?? ($type === 'node' ? "Node {$id}" : "User {$id}");

            $result[] = [
                'id' => (string) $id,
                'name' => $name,
                'value' => $value,
                'previousValue' => $previousValue,
                'change' => $change,
                'timestamp' => date('c', $endDate)
            ];
        }

        return [
            'timestamp' => date('c'),
            'data' => $result
        ];
    }

    private function trafficTotals(string $type, int $start, int $end): array
    {
        [$model, $column] = $type === 'node'
            ? [StatServer::class, 'server_id']
            : [StatUser::class, 'user_id'];
        $totals = $model::query()->toBase()
            ->selectRaw("$column AS id, SUM(u + d) AS value")
            ->groupBy($column);
        $current = (clone $totals)->whereBetween('record_at', [$start, $end])
            ->orderByDesc('value')->orderBy($column)
            ->limit(10)->pluck('value', 'id')->all();
        $previous = $current ? $totals->where('record_at', '>=', $start - ($end - $start))
            ->where('record_at', '<', $start)
            ->whereIn($column, array_keys($current))
            ->pluck('value', 'id')->all() : [];

        return [$current, $previous];
    }
}
