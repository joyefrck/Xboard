<?php

namespace App\Services;

use App\Models\Server;
use App\Models\ServerRoute;
use App\Models\User;
use App\Models\Plan;
use App\Models\UserTrafficPackage;
use App\Services\Plugin\HookManager;
use App\Utils\Helper;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Collection;

class ServerService
{

    /**
     * 获取所有服务器列表
     * @return Collection
     */
    public static function getAllServers(): Collection
    {
        return self::sortByDisplayNodeId(Server::query()->get())->append([
            'last_check_at',
            'last_push_at',
            'online',
            'is_online',
            'available_status',
            'cache_key',
            'load_status'
        ]);
    }

    /**
     * 获取指定用户可用的服务器列表
     * @param User $user
     * @return array
     */
    public static function getAvailableServers(User $user): array
    {
        if ($user->custom_pending_order_id) return [];
        $servers = Server::whereJsonContains('group_ids', (string) $user->group_id)
            ->where('show', true)
            ->get();

        $privateGroup = Plan::where('plan_type', Plan::TYPE_EXCLUSIVE)
            ->where('group_id', $user->group_id)->first();
        if ($privateGroup) {
            if ((int) $privateGroup->owner_user_id !== (int) $user->id
                || (int) $user->plan_id !== (int) $privateGroup->id) return [];
            $servers = $servers->filter(fn ($node) => count($node->group_ids ?? []) === 1);
        }
        $servers = self::sortByDisplayNodeId($servers)
            ->append(['last_check_at', 'last_push_at', 'online', 'is_online', 'available_status', 'cache_key', 'server_key']);

        $servers = collect($servers)->map(function ($server) use ($user) {
            // 判断动态端口
            if (str_contains($server->port, '-')) {
                $port = $server->port;
                $server->port = (int) Helper::randomPort($port);
                $server->ports = $port;
            } else {
                $server->port = (int) $server->port;
            }
            $server->password = $server->generateServerPassword($user);
            return $server;
        })->toArray();

        return $servers;
    }

    /** Shared display order for node management, subscriptions, and automation groups. */
    public static function sortByDisplayNodeId(Collection $servers): Collection
    {
        return $servers->sort(function (Server $left, Server $right): int {
            $leftDisplayId = (string) ($left->code ?: $left->id);
            $rightDisplayId = (string) ($right->code ?: $right->id);
            $displayIdComparison = strnatcasecmp($leftDisplayId, $rightDisplayId);

            return $displayIdComparison !== 0
                ? $displayIdComparison
                : $left->id <=> $right->id;
        })->values();
    }

    /** Apply the same live eligibility check to both node endpoints, including private ownership. */
    private static function nodeUsersQuery(Server $node, ?array $candidateIds = null): Builder
    {
        $groups = $node->group_ids ?? [];
        // One aggregate row even for a public group. Mixed or ambiguous ownership fails closed.
        $owners = Plan::query()->where('plan_type', Plan::TYPE_EXCLUSIVE)
            ->whereIn('group_id', $groups)
            ->selectRaw('COUNT(*) AS owner_count, MIN(id) AS private_plan, MIN(owner_user_id) AS private_user');

        return User::query()
            ->crossJoinSub($owners, 'ownership')
            ->whereIn('v2_user.group_id', $groups)
            ->when($candidateIds !== null, fn ($query) => $query->whereIn('v2_user.id', $candidateIds))
            ->where('v2_user.banned', 0)
            ->where(fn ($q) => $q->whereNull('v2_user.custom_pending_order_id')->orWhere('v2_user.custom_pending_order_id', 0))
            ->where(function ($query) use ($groups) {
                $query->where('ownership.owner_count', 0);
                if (count($groups) === 1) {
                    $query->orWhere(fn ($q) => $q->where('ownership.owner_count', 1)
                        ->whereColumn('v2_user.id', 'ownership.private_user')
                        ->whereColumn('v2_user.plan_id', 'ownership.private_plan'));
                }
            })
            ->where(fn ($q) => $q->whereRaw(
                '((v2_user.expired_at >= ? OR v2_user.expired_at IS NULL) AND v2_user.u + v2_user.d < v2_user.transfer_enable)',
                [time()]
            )->orWhereExists(self::activePackages()->selectRaw('1')));
    }

    private static function activePackages(): \Illuminate\Database\Query\Builder
    {
        return DB::table('v2_user_traffic_packages')
            ->whereColumn('user_id', 'v2_user.id')
            ->where('status', UserTrafficPackage::STATUS_ACTIVE)
            ->where('remaining_bytes', '>', 0);
    }

    private static function nodeUserDetails(Server $node, ?array $candidateIds = null): Builder
    {
        return self::nodeUsersQuery($node, $candidateIds)
            ->select([
                'v2_user.id', 'v2_user.custom_pending_order_id', 'v2_user.plan_id',
                'v2_user.uuid', 'v2_user.speed_limit', 'v2_user.device_limit',
            ])
            ->selectSub(self::activePackages()->selectRaw('COALESCE(SUM(remaining_bytes), 0)'), 'package_remaining')
            ->orderBy('v2_user.id');
    }

    public static function getAvailableUsers(Server $node, ?array $candidateIds = null)
    {
        $users = self::nodeUserDetails($node, $candidateIds)->get();
        return HookManager::filter('server.users.get', $users, $node);
    }

    /** Only hydrate Eloquent models when a plugin needs them. Never cache node credentials. */
    public static function nodeUserRows(Server $node)
    {
        if (isset(HookManager::getFilters()['server.users.get'])) {
            return self::getAvailableUsers($node);
        }

        return self::nodeUserDetails($node)->toBase()->get();
    }

    public static function deviceLimitedUsers(Server $node): Collection
    {
        if (isset(HookManager::getFilters()['server.users.get'])) {
            return self::getAvailableUsers($node)->where('device_limit', '>', 0);
        }

        return self::nodeUsersQuery($node)->where('v2_user.device_limit', '>', 0)
            ->toBase()->get(['v2_user.id']);
    }

    // 获取路由规则
    public static function getRoutes(array $routeIds)
    {
        $routes = ServerRoute::select(['id', 'match', 'action', 'action_value'])->whereIn('id', $routeIds)->get();
        return $routes;
    }

    /**
     * 根据协议类型和标识获取服务器
     * @param int $serverId
     * @param string $serverType
     * @return Server|null
     */
    public static function getServer($serverId, ?string $serverType)
    {
        return Server::query()
            ->when($serverType, function ($query) use ($serverType) {
                $query->where('type', Server::normalizeType($serverType));
            })
            ->where(function ($query) use ($serverId) {
                $query->where('code', $serverId)
                    ->orWhere('id', $serverId);
            })
            ->orderByRaw('CASE WHEN code = ? THEN 0 ELSE 1 END', [$serverId])
            ->first();
    }
}
