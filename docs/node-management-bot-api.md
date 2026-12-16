# 节点管理 Bot API 接入指南（Hermes）

助理可以查看、新建和修改 Xboard 节点，包括控制节点在订阅中的显隐。令牌对所有节点生效，不授予删除、后台登录、用户管理或 DNS 切换权限。原有[节点自动化接口](node-automation-bot-api.md)继续使用自己的令牌。

## 启用

无需数据库迁移。通过密钥管理工具为助理生成一个独立的随机令牌，例如在受信任的终端执行以下命令，只打印摘要。

```sh
export NODE_MANAGEMENT_BOT_TOKEN="$(openssl rand -hex 32)"
printf '%s' "$NODE_MANAGEMENT_BOT_TOKEN" | openssl dgst -sha256
```

将原文存入助理的密钥配置，将输出中的 64 位小写十六进制摘要填入 Xboard 的 `NODE_MANAGEMENT_BOT_TOKEN_SHA256`。按部署方式刷新配置和路由缓存并重载 HTTP 服务。清空摘要并重载即可停用，换新摘要并重载可撤销旧令牌。与节点自动化或工单 Bot 共用摘要时，节点管理接口会拒绝启用。

只使用 HTTPS。令牌通过 `Authorization: Bearer <令牌>` 发送，禁止放进 URL、聊天记录或仓库。写入使用 `Content-Type: application/json`。下文路径相对 `/api/v1/node-management-bot`，成功结果在 `data` 字段内。

## 接口

| 方法和路径 | 用途 |
| --- | --- |
| `GET /options` | 查询协议 `types`、权限组 `groups` 的 ID 和名称、路由 `routes` 的 ID 和备注。 |
| `GET /nodes` | 按后台节点编号排序，含隐藏节点。可组合 `q`（名称、主机、编号或 ID）、`type`、`group_id`、`show=0或1` 筛选。 |
| `GET /nodes/{id}` | 查看单个节点，含路由、动态倍率和可公开给助理的协议字段。 |
| `POST /nodes` | 新建，返回 201 和新节点详情。默认隐藏。 |
| `PATCH /nodes/{id}` | 提交当前 `version` 和需要修改的字段，返回 200 和最新节点详情。 |

路径必须使用结果里的 **`id`**。后台编号 `display_id` 优先使用 `code`，可能和 `id` 不同。按编号查到多条结果时，用协议、名称和地址确认目标。不要把编号直接填进修改路径。

列表和详情中的 `show` 表示订阅可见性，`is_online` 表示是否在线，`online` 是在线人数，`last_check_at` 和 `last_push_at` 是 Unix 秒时间戳。显隐开关不会启停服务器进程。列表及详情不返回服务端私钥、解密参数、混淆密码、原始传输头或完整协议配置。

## 调用示例

将 `XBOARD_ORIGIN` 设为面板的 HTTPS 源地址，不含后台路径和末尾斜杠。以下示例使用 Bash、curl 和 jq。先查看选项和匹配节点。

```bash
api="${XBOARD_ORIGIN}/api/v1/node-management-bot"
headers=(-H "Authorization: Bearer ${NODE_MANAGEMENT_BOT_TOKEN}" -H 'Accept: application/json' -H 'Content-Type: application/json')
curl --fail-with-body -sS "${headers[@]}" "$api/options"
curl --fail-with-body -sS "${headers[@]}" "$api/nodes?q=example.org&type=vless"
```

以下写入示例会实际修改面板。替换示例域名、编号、端口和权限组 ID 后再调用。新建只写入面板记录，部署节点服务、配置证书和 DNS 需另行处理。

```bash
curl --fail-with-body -sS "${headers[@]}" -X POST "$api/nodes" -d '{
  "type": "vless", "code": "55", "name": "示例节点 01",
  "host": "node.example.org", "port": 443, "server_port": 8443,
  "rate": 1, "group_ids": [7], "show": false,
  "protocol_settings": {
    "network": "tcp", "tls": 1,
    "tls_settings": {"server_name": "node.example.org"}
  }
}'
```

修改前读取详情并核对目标。假设返回的真实 ID 为 123，下面只修改倍率。要上线时可单独提交 `show: true`，先核实服务可用性和权限组。

```bash
id=123
node=$(curl --fail-with-body -sS "${headers[@]}" "$api/nodes/$id") || exit 1
body=$(jq -ce '.data | select(.code == "55" and .host == "node.example.org") | {version, rate: 1.5}' <<<"$node") || exit 1
curl --fail-with-body -sS "${headers[@]}" -X PATCH "$api/nodes/$id" -d "$body"
```

## 写入约定

- 新建必填 `type`、`name`、`host`、`port`、`server_port`、`rate`，按协议填写 `protocol_settings`。连接端口可用单个端口或字符串范围（如 `1000-1010`），后端端口只允许单个端口。倍率非负，最多两位小数。
- 可选 `code`（同协议唯一的字符串）、`show`、`group_ids`、`route_ids`、`parent_id`、`tags`、`rate_time_enable` 和 `rate_time_ranges`。时间段示例为 `[{"start":"18:00","end":"22:00","rate":2}]`。父节点必须是相同协议的根节点。
- 修改只提交变化字段。权限组、路由、标签和时间段数组整体替换。同协议的配置对象按字段合并，省略私钥等字段即可保留原值。切换协议时旧协议配置会清除，需要提供新协议所需配置。不要把详情原样回传。
- 建议新建时指定稳定的 `code`。写请求超时后先查询核对，避免重复创建。未指定编号时会检查已有的同协议、同名、同主机、同端口记录，并发请求仍应串行提交。
- 写入审计在 Xboard 日志中搜索 `node-management-bot`。记录操作、节点 ID、提交的字段名和来源 IP，省略请求体。

## 失败处理

读取 `message` 和 `errors`。401 表示令牌无效，403 表示未配置独立凭据，404 表示节点不存在，415 表示需要 JSON，422 表示字段或业务校验失败。409 表示版本冲突或节点重复，重新读取、核对差异后再决定是否提交，禁止自动用新版本覆盖。每 IP 每分钟最多 60 次，收到 429 后按 `Retry-After` 等待。
