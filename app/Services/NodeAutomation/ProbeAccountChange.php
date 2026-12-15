<?php

namespace App\Services\NodeAutomation;

use App\Jobs\ProbeAccountChangeJob;
use App\Models\{NodeAutomationBackup as Backup, NodeAutomationCheck as Observation, NodeAutomationGroup as Group,
    NodeAutomationLog as Event, NodeAutomationSetting as Setting, Server, User};
use Illuminate\Support\Facades\{Cache, DB};
use Illuminate\Support\Str;

class ProbeAccountChange
{
    public function __construct(private ProxyProbe $probe) {}

    private static function key(int $id): string { return "node-automation:account-change:$id"; }

    public static function statuses(array $ids): array
    {
        $rows = [];
        foreach (Cache::many(array_map(self::key(...), $ids)) as $value) {
            if ($value) $rows[] = array_intersect_key($value, array_flip(['group_id', 'user_id', 'status', 'message']));
        }
        return $rows;
    }

    public function submit(int $id, ?int $userId): array
    {
        $key = self::key($id);
        $lock = Cache::lock("$key:writer", 600);
        if (!$lock->get()) throw new AutomationException('该权限组正在更新，请稍后再试');
        try {
            if ((Cache::get($key)['status'] ?? null) === 'pending') throw new AutomationException('该权限组正在验证，请等待结果');
            $old = Setting::find(1)?->probe_users_by_group ?? [];
            $next = $this->mapping($old, $id, $userId);
            $user = $userId ? $this->probe->candidate($next)->account($id) : null;
            $result = ['group_id' => $id, 'account' => $user ? ['id' => $user->id, 'email' => $user->email] : null];
            $previous = $old[$id] ?? null;
            if ($previous === $userId || $this->apply($id, $old, $next, [])) {
                Cache::forget($key);
                return $result + ['status' => 'completed'];
            }

            $token = (string) Str::uuid();
            Cache::put($key, ['group_id' => $id, 'user_id' => $userId, 'previous' => $previous, 'token' => $token,
                'status' => 'pending', 'message' => '等待相关任务完成并验证，原配置继续生效', 'verified' => []], 3600);
            try { ProbeAccountChangeJob::dispatch($id, $token); }
            catch (\Throwable $e) { Cache::forget($key); throw $e; }
            return $result + ['status' => 'pending'];
        } finally { $lock->release(); }
    }

    private function mapping(array $old, int $id, ?int $userId): array
    {
        if ($userId) $old[$id] = $userId;
        else unset($old[$id]);
        return $old;
    }

    /** Only domains with a changed effective identity need a new baseline. */
    private function affected(int $id, array $old, array $next, bool $stopAtFirstActive = false): array
    {
        $nodes = Server::all()->groupBy(fn ($n) => AutomationService::normalizeDomain($n->host))
            ->filter(fn ($items) => $items->contains(fn ($n) => in_array($id, array_map('intval', $n->group_ids ?? []), true)));
        $changes = [];
        $previous = isset($old[$id]) ? User::find($old[$id]) : null;
        foreach (Group::whereIn('domain', $nodes->keys())->orderBy('id')->get() as $group) {
            $items = $nodes[$group->domain]->values()->all();
            $candidate = $this->probe->candidate($next, $items);
            $current = $this->probe->candidate($old, $items);
            try { $hash = $candidate->identityHash($group); }
            catch (AutomationException $e) {
                if ($group->enabled) {
                    $reason = isset($next[$id]) ? $e->getMessage() : '清除后没有可用检测账号，请直接更换账号';
                    throw new AutomationException("$group->domain · $reason");
                }
                $hash = null;
            }
            if ($hash && $hash === $group->config_hash) continue;
            try { $before = $current->identityHash($group); }
            catch (AutomationException $e) { $before = null; }
            if ($hash && $hash === $before && !$group->enabled) continue;
            // Never approve unrelated changes to the node, port or protocol.
            $approved = $group->config_hash && $before === $group->config_hash;
            if (!$approved && $group->config_hash && $previous && (int) $previous->group_id === $id) {
                try { $approved = $current->identityHash($group, $previous) === $group->config_hash; }
                catch (AutomationException $e) { $approved = false; }
            }
            if ($group->enabled && (!$approved || !$group->current_ip)) {
                throw new AutomationException("$group->domain 的节点配置已变化，请先验证该域名配置");
            }
            $changes[$group->id] = [$group, $approved ? $hash : null, $candidate];
            // The HTTP request can hand off to the worker as soon as a live probe is required.
            if ($stopAtFirstActive && $group->enabled) break;
        }
        return $changes;
    }

    /** A pass runs outside the write locks. Recheck the IP and fingerprint before committing. */
    public function advance(int $id, string $token): bool
    {
        $key = self::key($id);
        $lock = Cache::lock("$key:writer", 600);
        if (!$lock->get()) return false;
        try {
            $job = Cache::get($key);
            if (($job['token'] ?? null) !== $token || $job['status'] !== 'pending') return true;
            $old = Setting::find(1)?->probe_users_by_group ?? [];
            if (($old[$id] ?? null) !== $job['previous']) throw new AutomationException('原账号已变更，请重新选择');
            $next = $this->mapping($old, $id, $job['user_id']);
            if ($job['user_id']) $this->probe->candidate($next)->account($id);
            $changes = $this->affected($id, $old, $next);
            $active = array_filter($changes, fn ($change) => $change[0]->enabled);
            // Yield to the regular detection queue between batches, keeping only successful evidence.
            $deadline = time() + 25;
            $done = 0;
            foreach ($active as $groupId => [$group, $hash, $candidate]) {
                if (($job['verified'][$groupId] ?? null) !== [$group->current_ip, $hash]) {
                    if (time() >= $deadline) return false;
                    $domainLock = Cache::lock("node-automation:group:$groupId", 600);
                    if (!$domainLock->get()) return false;
                    try {
                        $fresh = $group->fresh();
                        if (!$fresh?->enabled || $fresh->current_ip !== $group->current_ip || $this->pending([$groupId])) return false;
                        $job['message'] = '正在验证 ' . ($done + 1) . '/' . count($active) . ' 个域名，原配置继续生效';
                        Cache::put($key, $job, 3600);
                        $targets ??= $candidate->targets();
                        if (!$candidate->check($group, $group->current_ip, $targets)['ok']) {
                            throw new AutomationException("$group->domain 的当前 VPS 检测未通过");
                        }
                    } finally { $domainLock->release(); }
                    $job['verified'][$groupId] = [$group->current_ip, $hash];
                    Cache::put($key, $job, 3600);
                }
                $done++;
            }
            if (!$this->apply($id, $old, $next, $job['verified'])) {
                $job['message'] = '等待相关任务完成，原配置继续生效';
                Cache::put($key, $job, 3600);
                return false;
            }
            Cache::forget($key);
            return true;
        } catch (AutomationException $e) {
            $this->fail($id, $token, $e->getMessage());
            return true;
        } finally { $lock->release(); }
    }

    public function fail(int $id, string $token, string $message): void
    {
        $key = self::key($id);
        $job = Cache::get($key);
        if (($job['token'] ?? null) !== $token) return;
        Cache::put($key, ['group_id' => $id, 'user_id' => $job['user_id'], 'status' => 'failed',
            'message' => $message . '，未更改原配置'], 3600);
    }

    private function pending(array $ids): bool
    {
        return Event::whereIn('group_id', $ids)->whereIn('status', AutomationService::PENDING)->exists();
    }

    private function apply(int $id, array $old, array $next, array $verified): bool
    {
        $changes = $this->affected($id, $old, $next, $verified === []);
        foreach ($changes as $groupId => [$group, $hash]) {
            if ($group->enabled && ($verified[$groupId] ?? null) !== [$group->current_ip, $hash]) return false;
        }
        $lock = Cache::lock('node-automation:connection', 120);
        if (!$lock->get()) return false;
        $locks = [];
        try {
            foreach (array_keys($changes) as $groupId) {
                $domainLock = Cache::lock("node-automation:group:$groupId", 600);
                if (!$domainLock->get()) return false;
                $locks[] = $domainLock;
            }
            $ids = array_keys($changes);
            if ($this->pending($ids)) return false;
            $groups = Group::whereIn('id', $ids)->get()->keyBy('id');
            foreach ($changes as $groupId => [$group]) {
                $fresh = $groups->get($groupId);
                if (!$fresh || $fresh->enabled !== $group->enabled || $fresh->current_ip !== $group->current_ip
                    || $fresh->config_hash !== $group->config_hash) return false;
                $changes[$groupId][0] = $fresh;
            }
            return DB::transaction(function () use ($id, $old, $next, $changes, $ids) {
                $setting = Setting::lockForUpdate()->find(1) ?? new Setting();
                if (($setting->probe_users_by_group ?? []) != $old) return false;
                if (isset($next[$id])) $this->probe->candidate($next)->account($id);
                $setting->forceFill(['id' => 1, 'probe_user_id' => null, 'probe_users_by_group' => $next])->save();
                foreach ($changes as [$group, $hash]) {
                    $group->update(['config_hash' => $hash, 'failures' => 0, 'last_checked_at' => null]);
                }
                Backup::whereIn('group_id', $ids)->whereNotIn('state', ['active', 'needs_review'])
                    ->update(['state' => 'unchecked', 'tested_at' => null, 'tested_hash' => null, 'reason' => null]);
                Observation::whereIn('group_id', $ids)->delete();
                return true;
            });
        } finally {
            foreach ($locks as $domainLock) $domainLock->release();
            $lock->release();
        }
    }
}
