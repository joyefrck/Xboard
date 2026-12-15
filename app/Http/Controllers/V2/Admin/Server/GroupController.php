<?php

namespace App\Http\Controllers\V2\Admin\Server;

use App\Http\Controllers\Controller;
use App\Models\Plan;
use App\Models\ServerGroup;
use App\Models\TrafficPackage;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

class GroupController extends Controller
{
    public function fetch(Request $request): JsonResponse
    {
        $serverGroups = ServerGroup::query()
            ->orderByDesc('id')
            ->withCount('users')
            ->get();

        // 只在需要时手动加载server_count
        $serverGroups->each(function ($group) {
            $group->setAttribute('server_count', $group->server_count);
        });

        return $this->success($serverGroups);
    }

    public function save(Request $request)
    {
        if (empty($request->input('name'))) {
            return $this->fail([422, '组名不能为空']);
        }

        if ($request->input('id')) {
            $serverGroup = ServerGroup::find($request->input('id'));
        } else {
            $serverGroup = new ServerGroup();
        }

        $serverGroup->name = $request->input('name');
        return $this->success($serverGroup->save());
    }

    public function drop(Request $request): JsonResponse
    {
        $id = $request->input('id');
        if ((!is_int($id) && !is_string($id)) || !filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])) {
            return $this->fail([422, '权限组 ID 无效']);
        }

        return DB::transaction(function () use ($id) {
            $group = ServerGroup::whereKey((int) $id)->lockForUpdate()->first();
            if (!$group) {
                return $this->fail([400202, '组不存在']);
            }
            if ($group->serverQuery()->exists()) {
                return $this->fail([400, '该组已被节点所使用，无法删除']);
            }
            if (Plan::where('group_id', $group->id)->exists()) {
                return $this->fail([400, '该组已被订阅所使用，无法删除']);
            }
            if (TrafficPackage::where('group_id', $group->id)->exists()) {
                return $this->fail([400, '该组已被独立流量包使用，无法删除']);
            }
            if ($group->users()->exists()) {
                return $this->fail([400, '该组已被用户所使用，无法删除']);
            }
            return $this->success($group->delete());
        }, 3);
    }
}
