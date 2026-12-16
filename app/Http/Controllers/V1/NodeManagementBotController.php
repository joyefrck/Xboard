<?php

namespace App\Http\Controllers\V1;

use App\Models\{Server, ServerGroup, ServerRoute};
use App\Services\{NodeManagementBotService, ServerService};
use Illuminate\Http\{JsonResponse, Request};
use Illuminate\Support\{Arr, Collection};
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;

class NodeManagementBotController
{
    public function options(): JsonResponse
    {
        return response()->json(['data' => [
            'types' => Server::VALID_TYPES,
            'groups' => ServerGroup::orderBy('id')->get(['id', 'name']),
            'routes' => ServerRoute::orderBy('id')->get(['id', 'remarks']),
        ]]);
    }

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'q' => 'sometimes|string|max:255',
            'type' => ['sometimes', 'string', Rule::in(Server::VALID_TYPES)],
            'group_id' => 'sometimes|integer|min:1',
            'show' => 'sometimes|boolean',
        ]);
        $query = Server::query();
        if (isset($filters['type'])) $query->where('type', $filters['type']);
        if (isset($filters['show'])) $query->where('show', (bool) $filters['show']);
        if (isset($filters['group_id'])) {
            $id = (int) $filters['group_id'];
            $query->where(fn ($q) => $q->whereJsonContains('group_ids', (string) $id)->orWhereJsonContains('group_ids', $id));
        }
        $nodes = ServerService::sortByDisplayNodeId($query->get());
        if (isset($filters['q'])) {
            $term = $filters['q'];
            $nodes = $nodes->filter(fn (Server $node) => (string) $node->id === $term
                || (string) $node->code === $term || mb_stripos($node->name, $term) !== false
                || mb_stripos($node->host, $term) !== false);
        }
        $groups = ServerGroup::get(['id', 'name'])->toBase()->keyBy('id');
        return response()->json(['data' => $nodes->map(fn (Server $node) => $this->summary($node, $groups))->values()]);
    }

    public function show(int $id): JsonResponse
    {
        return response()->json(['data' => $this->detail(Server::find($id) ?? abort(404, '节点不存在'))]);
    }

    public function save(Request $request, NodeManagementBotService $service, ?int $id = null): JsonResponse
    {
        if (!$request->isJson()) abort(415, '请使用 JSON 请求体');
        $body = $request->json()->all();
        $node = $service->save($body, $id);
        Log::info('node-management-bot', [
            'action' => $id ? 'update' : 'create', 'node_id' => $node->id,
            'fields' => array_keys(Arr::except($body, 'version')), 'ip' => $request->ip(),
        ]);
        return response()->json(['data' => $this->detail($node)], $id ? 200 : 201);
    }

    private function summary(Server $node, Collection $groups): array
    {
        return $node->only(['id', 'code', 'name', 'type', 'host', 'port', 'server_port', 'show', 'rate', 'tags',
            'parent_id', 'group_ids', 'online', 'is_online', 'last_check_at', 'last_push_at']) + [
            'display_id' => $node->code ?: $node->id,
            'groups' => $groups->only($node->group_ids ?? [])->values(),
            'version' => NodeManagementBotService::version($node),
        ];
    }

    private function detail(Server $node): array
    {
        // Only export known scalar fields. Opaque settings may contain credentials, even inside headers.
        $public = [];
        $settings = $node->protocol_settings;
        foreach (['network', 'tls', 'flow', 'version', 'cipher', 'transport', 'multiplexing', 'congestion_control',
            'tls.server_name', 'tls.allow_insecure', 'tls_settings.server_name', 'tls_settings.allow_insecure',
            'server_name', 'allow_insecure', 'utls.enabled', 'utls.fingerprint', 'encryption.enabled',
            'backend.core', 'backend.release', 'reality_settings.server_name', 'reality_settings.server_port',
            'reality_settings.dest', 'reality_settings.support_x25519mlkem768', 'obfs.open',
            'bandwidth.up', 'bandwidth.down', 'hop_interval'] as $path) {
            $value = Arr::get($settings, $path);
            if (is_scalar($value)) Arr::set($public, $path, $value);
        }
        $groups = ServerGroup::whereKey($node->group_ids ?? [])->get(['id', 'name'])->toBase()->keyBy('id');
        return $this->summary($node, $groups)
            + $node->only(['route_ids', 'rate_time_enable', 'rate_time_ranges'])
            + ['protocol_settings' => (object) $public];
    }
}
