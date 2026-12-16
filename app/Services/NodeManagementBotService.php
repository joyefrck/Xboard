<?php

namespace App\Services;

use App\Http\Requests\Admin\ServerSave;
use App\Models\{Server, ServerGroup, ServerRoute};
use Illuminate\Database\{QueryException, UniqueConstraintViolationException};
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\{DB, Log, Validator};
use Illuminate\Validation\ValidationException;

class NodeManagementBotService
{
    private const FIELDS = ['type', 'code', 'name', 'host', 'port', 'server_port', 'show', 'rate', 'tags',
        'group_ids', 'route_ids', 'parent_id', 'rate_time_enable', 'rate_time_ranges', 'protocol_settings'];

    public static function version(Server $node): string
    {
        // updated_at alone misses changes in the same second. Exclude live cache counters.
        return hash_hmac('sha256', json_encode($node->getRawOriginal(), JSON_THROW_ON_ERROR), config('app.key'));
    }

    public function save(array $input, ?int $id): Server
    {
        $version = Arr::pull($input, 'version');
        if (!$input || array_diff(array_keys($input), self::FIELDS)) {
            throw ValidationException::withMessages(['body' => '请只提交可写的节点字段，至少一项']);
        }
        if ($id && !is_string($version)) {
            throw ValidationException::withMessages(['version' => '请先读取节点并提交 version']);
        }

        try {
            return DB::transaction(function () use ($id, $input, $version) {
                $node = $id ? Server::lockForUpdate()->find($id) : new Server();
                if (!$node) abort(404, '节点不存在');
                if ($id && !hash_equals(self::version($node), $version)) {
                    abort(409, '节点已变更，请重新读取并核对修改内容');
                }
                $changes = $this->validate($node, $input);
                // The protocol mutator reads type at assignment time, regardless of JSON property order.
                $node->type = $changes['type'] ?? $node->type;
                $node->fill($changes);
                $checkCode = !$id || $node->isDirty(['type', 'code']);
                $node->saveOrFail();
                if ($checkCode) $this->checkDisplayId($node);
                return $node->refresh();
            }, 3);
        } catch (UniqueConstraintViolationException) {
            abort(409, '同类型节点编号已存在，请核对已有节点');
        } catch (QueryException $error) {
            // A database error message can include SQL bindings containing private keys.
            Log::error('node-management-bot database error', ['node_id' => $id, 'sqlstate' => $error->getCode()]);
            abort(500, '节点保存失败');
        }
    }

    private function checkDisplayId(Server $node): void
    {
        // ServerService::getServer resolves a code before falling back to the numeric ID.
        $others = Server::where('type', $node->type)->whereKeyNot($node->id);
        if (!$node->code) {
            $conflict = $others->where('code', (string) $node->id)->exists();
        } elseif (ctype_digit($node->code)) {
            $conflict = $others->whereKey($node->code)
                ->where(fn ($q) => $q->whereNull('code')->orWhereIn('code', ['', '0']))->exists();
        } else {
            return;
        }
        if ($conflict) abort(409, '编号与同协议节点的默认 ID 冲突，请指定其他编号');
    }

    private function validate(Server $node, array $input): array
    {
        $existing = $node->exists ? $node->only(self::FIELDS) : [
            'show' => false, 'group_ids' => [], 'route_ids' => [], 'protocol_settings' => [],
        ];
        $type = array_key_exists('type', $input) ? $input['type'] : $node->type;
        if (!is_string($type) || !in_array($type, Server::VALID_TYPES, true)) {
            throw ValidationException::withMessages(['type' => '节点协议类型无效']);
        }
        $switching = $node->exists && $type !== $node->type;
        if ($switching) {
            $existing['protocol_settings'] = [];
            if (Server::where('parent_id', $node->id)->exists()) {
                throw ValidationException::withMessages(['type' => '请先解除子节点关联']);
            }
        }
        if (isset($input['protocol_settings']) && is_array($input['protocol_settings'])) {
            $this->checkSettings($input['protocol_settings'], Server::protocolConfiguration($type));
            $input['protocol_settings'] = $this->mergeSettings($existing['protocol_settings'], $input['protocol_settings']);
        }
        $data = array_replace($existing, $input);
        if ($node->exists) $data['id'] = $node->id;

        // Apply the same protocol rules and VLESS/automation checks as the admin form.
        $form = ServerSave::create('/', 'POST', $data);
        $rules = [
            'name' => 'required|string|max:255',
            'code' => 'nullable|string|max:255|not_in:0',
            'host' => ['bail', 'required', 'string', 'max:255', function ($field, $host, $fail) {
                if (!filter_var($host, FILTER_VALIDATE_IP) && !filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)) {
                    $fail('请填写有效的域名或 IP');
                }
            }],
            'port' => ['required', function ($field, $port, $fail) {
                if ((!is_int($port) && !is_string($port)) || !preg_match('/^([1-9]\d{0,4})(?:-([1-9]\d{0,4}))?$/D', (string) $port, $m)
                    || $m[1] > ($m[2] ?? $m[1]) || ($m[2] ?? $m[1]) > 65535) {
                    $fail('请输入 1–65535 的端口或递增端口范围');
                }
            }],
            'server_port' => 'required|integer|between:1,65535|regex:/^[1-9][0-9]*$/D',
            'show' => 'boolean', 'rate' => 'required|numeric|decimal:0,2|between:0,999999.99',
            'rate_time_enable' => 'boolean', 'rate_time_ranges' => 'nullable|array|list',
            'rate_time_ranges.*' => 'array:start,end,rate',
            'group_ids' => 'nullable|array|list', 'group_ids.*' => 'required|integer|min:1|distinct|regex:/^[1-9][0-9]*$/D',
            'route_ids' => 'nullable|array|list', 'route_ids.*' => 'required|integer|min:1|distinct|regex:/^[1-9][0-9]*$/D',
            'tags' => 'nullable|array|list', 'tags.*' => 'string|max:255',
            'parent_id' => 'nullable|integer|min:1|regex:/^[1-9][0-9]*$/D',
            'protocol_settings' => 'present|array',
        ] + $form->rules();
        $validator = Validator::make($data, $rules, $form->messages());
        $form->withValidator($validator);
        $validator->validate();

        foreach (['group_ids' => ServerGroup::class, 'route_ids' => ServerRoute::class] as $field => $model) {
            if (!array_key_exists($field, $input)) continue;
            // Subscriptions use whereJsonContains with string IDs, even for integer input.
            $ids = array_map('strval', $input[$field] ?? []);
            if ($model::whereKey($ids)->orderBy('id')->lockForUpdate()->pluck('id')->count() !== count($ids)) {
                throw ValidationException::withMessages([$field => '包含不存在的 ID']);
            }
            $data[$field] = $ids;
        }
        if (isset($data['parent_id']) && ($switching || isset($input['parent_id']))) {
            $parent = Server::lockForUpdate()->find($data['parent_id']);
            if (!$parent || $parent->type !== $type || $parent->parent_id || $parent->is($node)
                || ($node->exists && Server::where('parent_id', $node->id)->exists())) {
                throw ValidationException::withMessages(['parent_id' => '请选择同协议的根节点，不能循环或多级关联']);
            }
        }
        if (!$node->exists && !isset($data['code']) && Server::where(Arr::only($data, ['type', 'name', 'host', 'port']))->exists()) {
            abort(409, '同名同地址节点已存在，请核对已有节点');
        }
        if (!$node->exists) return Arr::only($data, self::FIELDS);
        if ($switching) $input['protocol_settings'] = $data['protocol_settings'];
        return Arr::only($data, array_keys($input));
    }

    // Reject unknown fields and invalid shapes before the model silently drops or casts them.
    private function checkSettings(array $settings, array $schema, string $path = 'protocol_settings'): void
    {
        foreach ($settings as $key => $value) {
            $field = $schema[$key] ?? null;
            if (!$field) throw ValidationException::withMessages([$path => '包含当前协议不支持的字段']);
            if ($value === null) continue;
            $valid = match ($field['type']) {
                'object', 'array' => is_array($value),
                'integer' => is_int($value) || (is_string($value) && filter_var($value, FILTER_VALIDATE_INT) !== false),
                'boolean' => in_array($value, [true, false, 0, 1, '0', '1'], true),
                'string' => is_string($value) || ($key === 'server_port' && is_int($value)),
            };
            if (!$valid) throw ValidationException::withMessages(["$path.$key" => '协议字段类型错误']);
            if ($field['type'] === 'object') $this->checkSettings($value, $field['fields'], "$path.$key");
        }
    }

    // Merge object fields without requiring the assistant to read back credentials. Lists replace as a unit.
    private function mergeSettings(array $stored, array $changes): array
    {
        foreach ($changes as $key => $value) {
            // JSON {} and [] both decode to []. Only clear lists implicitly, never a credential object.
            if ($value === [] && is_array($stored[$key] ?? null) && !array_is_list($stored[$key])) continue;
            $stored[$key] = is_array($value) && !array_is_list($value) && is_array($stored[$key] ?? null)
                ? $this->mergeSettings($stored[$key], $value) : $value;
        }
        return $stored;
    }
}
