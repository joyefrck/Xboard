<?php

namespace App\Http\Controllers\V2\Admin\Server;

use App\Http\Controllers\Controller;
use App\Models\{NodeAutomationConnection as Connection, NodeAutomationGroup as Group,
    NodeAutomationBackup as Backup, NodeAutomationLog as Event, NodeAutomationCheck as Observation,
    NodeAutomationSetting as Setting, Server, ServerGroup, User};
use App\Services\NodeAutomation\{AutomationService, AutomationException, CloudflareDns, ProbeAccountChange};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class AutomationController extends Controller
{
    public function __construct(protected AutomationService $service, protected CloudflareDns $dns) {}

    private function respond(callable $action)
    {
        try { return $this->success($action()); }
        catch (AutomationException $e) { return $this->fail([422, $e->getMessage()]); }
    }

    public function fetch(Request $request)
    {
        $data = $request->validate(['operation_ids' => 'sometimes|array', 'operation_ids.*' => 'integer|min:1']);
        return $this->respond(function () use ($data) {
            // Read tracked jobs before the groups so a terminal response includes the committed state.
            $operations = empty($data['operation_ids']) ? [] : Event::whereIn('id', $data['operation_ids'])
                ->orderBy('id')->get(['id', 'group_id', 'action', 'status', 'message']);
            $domains = $this->service->domains();
            $groups = Group::with('backups')->get()->keyBy('domain');
            $pending = Event::whereIn('status', AutomationService::PENDING)
                ->oldest('id')->get(['id', 'group_id', 'action', 'status', 'message'])->keyBy('group_id');
            $checks = Observation::all()->groupBy('group_id');
            $rows = [];
            foreach ($domains as $domain => $items) {
                $group = $groups->get($domain);
                $rows[] = array_merge($group?->toArray() ?? ['id' => null, 'domain' => $domain, 'enabled' => false,
                    'state' => 'unconfigured', 'failures' => 0, 'backups' => []],
                    ['pending_operation' => $group ? $pending->get($group->id) : null,
                        'latest_check' => $group ? $checks->get($group->id)?->firstWhere('ip', $group->current_ip) : null,
                        'nodes' => $items->map(fn ($n) => ['id' => $n->id, 'display_id' => $n->code ?: $n->id,
                        'name' => $n->name, 'port' => $n->port, 'type' => $n->type, 'group_ids' => $n->group_ids])->values()->all()]);
            }
            $mapping = Setting::find(1)?->probe_users_by_group ?? [];
            $users = User::whereIn('id', array_values($mapping))->get(['id', 'email', 'group_id'])->keyBy('id');
            $accounts = [];
            foreach ($mapping as $groupId => $userId) {
                $user = $users->get($userId);
                $accounts[] = ['group_id' => (int) $groupId, 'id' => (int) $userId, 'email' => $user?->email];
            }
            $permissions = ServerGroup::orderBy('id')->get(['id', 'name']);
            return ['connection' => Connection::first(), 'groups' => $rows, 'operations' => $operations,
                'probe_accounts' => $accounts, 'permission_groups' => $permissions,
                'account_changes' => ProbeAccountChange::statuses($permissions->modelKeys()),
                'interval' => 60, 'threshold' => 3, 'cooldown' => 600];
        });
    }

    private function validDomain(string $domain): bool
    {
        return AutomationService::validDomain($domain);
    }

    public function connectionSave(Request $request)
    {
        $data = $request->validate(['zone_name' => 'required|string|max:253', 'api_token' => 'nullable|string|min:16|max:512']);
        return $this->respond(function () use ($data) {
            $lock = Cache::lock('node-automation:connection', 30);
            if (!$lock->get()) throw new AutomationException('连接配置正在更新');
            $locks = [];
            try {
                foreach (Group::orderBy('id')->get() as $group) {
                    $groupLock = Cache::lock('node-automation:group:' . $group->id, 600);
                    if (!$groupLock->get()) throw new AutomationException('请等待检测任务完成后再更新连接');
                    $locks[] = $groupLock;
                    $this->service->requireEditable($group);
                }
                $zone = strtolower(rtrim($data['zone_name'], '.'));
                if (!$this->validDomain($zone)) throw new AutomationException('Zone 域名格式不正确');
                $connection = Connection::first() ?? new Connection();
                if (!empty($data['api_token'])) $connection->api_token = trim($data['api_token']);
                if (!$connection->api_token) throw new AutomationException('首次配置必须填写 API Token');
                $connection->zone_name = $zone;
                $connection->zone_id = null;
                $connection->verified_at = null;
                $connection->save();
                Group::query()->update(['record_id' => null, 'state' => 'unconfigured', 'reason' => '连接已更新，请验证并重新匹配']);
                return $connection;
            } finally {
                foreach ($locks as $groupLock) $groupLock->release();
                $lock->release();
            }
        });
    }

    public function connectionVerify()
    {
        return $this->respond(function () {
            $lock = Cache::lock('node-automation:connection', 30);
            if (!$lock->get()) throw new AutomationException('连接配置正在更新');
            try {
                $connection = Connection::first();
                if (!$connection) throw new AutomationException('请先保存 Cloudflare 连接');
                $connection->update(['zone_id' => $this->dns->verify($connection), 'verified_at' => now()]);
                return $connection;
            } finally { $lock->release(); }
        });
    }

    public function save(Request $request)
    {
        $data = $request->validate(['domain' => 'required|string|max:253', 'probe_users' => 'prohibited']);
        return $this->respond(function () use ($data) {
            $domain = AutomationService::normalizeDomain($data['domain']);
            if (!$this->validDomain($domain) || !Server::all(['host'])->contains(fn ($n) => strtolower(rtrim($n->host, '.')) === $domain)) {
                throw new AutomationException('只能配置节点管理中已有的域名');
            }
            $connection = Connection::first();
            if (!$connection?->verified_at) throw new AutomationException('请先验证 Cloudflare 连接');
            $group = Group::firstOrCreate(['domain' => $domain]);
            return $this->service->locked($group->id, function (Group $group) use ($data, $connection) {
                $this->service->requireEditable($group);
                $group->connection_id = $connection->id;
                $group->config_hash = $this->service->configurationHash($group);
                $group->save();
                Backup::where('group_id', $group->id)->whereNotIn('state', ['active', 'needs_review'])
                    ->update(['state' => 'unchecked', 'tested_at' => null, 'tested_hash' => null]);
                $this->service->reconcileBinding($group);
                return $group;
            });
        });
    }

    public function probeUserSave(Request $request)
    {
        $data = $request->validate(['group_id' => 'required|integer|min:1|exists:v2_server_group,id',
            'user_id' => 'present|nullable|integer|min:1|exists:v2_user,id']);
        return $this->respond(fn () => app(ProbeAccountChange::class)->submit(
            (int) $data['group_id'], isset($data['user_id']) ? (int) $data['user_id'] : null
        ));
    }

    public function match(Request $request)
    {
        $id = $request->validate(['id' => 'required|integer|exists:v2_node_automation_groups,id'])['id'];
        return $this->respond(fn () => $this->service->locked($id, fn ($g) => $this->service->reconcileBinding($g)));
    }

    public function users(Request $request)
    {
        $data = $request->validate(['search' => 'required|string|min:1|max:100',
            'group_id' => 'required|integer|min:1|exists:v2_server_group,id']);
        // This endpoint returns identifiers for admin selection, never auth material.
        $exactId = ctype_digit($data['search']) ? (int) $data['search'] : -1;
        $users = User::query()->where('group_id', $data['group_id'])->where(function ($query) use ($data, $exactId) {
            $query->where('email', 'like', '%' . $data['search'] . '%')->orWhere('id', $exactId);
        })->orderByRaw('CASE WHEN id = ? OR email = ? THEN 0 ELSE 1 END', [$exactId, $data['search']])
            ->orderBy('id')->limit(20)->get(['id', 'email', 'banned', 'expired_at', 'group_id']);
        return $this->success($users);
    }

    public function backupSave(Request $request)
    {
        $data = $request->validate(['group_id' => 'required|integer|exists:v2_node_automation_groups,id',
            'id' => 'nullable|integer', 'name' => 'required|string|max:80', 'ip' => 'required|ipv4',
            'priority' => 'required|integer|min:0|max:999', 'enabled' => 'required|boolean', 'rearm' => 'sometimes|boolean']);
        return $this->respond(fn () => $this->service->locked($data['group_id'],
            fn (Group $group) => $this->service->saveBackup($group, $data)));
    }

    public function backupDrop(Request $request)
    {
        $data = $request->validate(['group_id' => 'required|integer|exists:v2_node_automation_groups,id', 'id' => 'required|integer']);
        return $this->respond(fn () => $this->service->locked($data['group_id'], function (Group $group) use ($data) {
            $this->service->requireEditable($group);
            $backup = $group->backups()->findOrFail($data['id']);
            if ($backup->ip === $group->current_ip) throw new AutomationException('不能删除当前 VPS');
            Observation::where('group_id', $group->id)->where('ip', $backup->ip)->delete();
            return $backup->delete();
        }));
    }

    public function pause(Request $request)
    {
        $id = $request->validate(['id' => 'required|integer|exists:v2_node_automation_groups,id'])['id'];
        return $this->respond(fn () => $this->service->locked($id, function (Group $group) {
            // A prepared DNS intent must be reconciled even when the policy is paused.
            $this->service->pause($group);
            return $group;
        }));
    }

    public function operation(Request $request)
    {
        $data = $request->validate(['id' => 'required|integer|exists:v2_node_automation_groups,id',
            'action' => 'required|in:enable,test,manual', 'backup_id' => 'nullable|integer', 'request_id' => 'required|uuid']);
        return $this->respond(fn () => $this->service->locked($data['id'],
            fn (Group $group) => $this->service->queueOperation($group, $data, $request->user()?->id)));
    }

    public function logs(Request $request)
    {
        $data = $request->validate(['id' => 'sometimes|integer|min:1', 'page' => 'sometimes|integer|min:1']);
        return $this->success(Event::query()
            ->leftJoin('v2_node_automation_groups as groups', 'groups.id', '=', 'v2_node_automation_logs.group_id')
            ->select('v2_node_automation_logs.*', 'groups.domain')
            ->when(isset($data['id']), fn ($query) => $query->where('v2_node_automation_logs.group_id', $data['id']))
            ->orderByDesc('v2_node_automation_logs.id')->paginate(20, ['*'], 'page', $data['page'] ?? 1));
    }
}
