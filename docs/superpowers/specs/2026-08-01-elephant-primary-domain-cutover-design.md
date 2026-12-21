# 大象网络主域名切换设计

## 目标

将大象网络主域名从 `https://www.elephant111.com` 切换为
`https://www.elephant111.org`，让面板生成的链接使用新域名，同时保留旧域名作为兼容入口。

## 当前状态

- `www.elephant111.org` 和裸域名 `elephant111.org` 已解析到
  `47.238.145.117`。
- OpenResty 已为 `.org` 提供 HTTPS；证书 SAN 同时覆盖裸域名和 `www`。
- 裸域名 HTTP/HTTPS 均 301 到 `https://www.elephant111.org`；`www` 登录页和
  `/api/v1/guest/domain/check` 已可用。
- 线上 Laravel `.env` 的 `APP_URL` 和数据库 `app_url` 仍为 `.com`，`.org`
  只是 `app_url_aliases` 中的备用地址。
- 动态域名分发已启用 `.org` 并赋予最高权重。

## 方案选择

采用兼容切换，不做旧域名硬下线：

1. 将线上 `APP_URL` 与数据库 `app_url` 改为 `.org`。
2. 从 `app_url_aliases` 删除已成为主值的 `.org`，加入原主域名 `.com`；其他别名
   保持原顺序和内容。
3. 不修改动态域名服务中的其他入口和权重，保留测试中用于模拟多域名选择的 `.com` 场景。

该方案让新生成的登录链接、邮件链接、订阅链接以及 Laravel 资源 URL 优先使用
`.org`，同时让尚未升级的客户端和历史 `.com` 链接继续通过安全模式校验。

## 变更边界

### 线上配置

- 变更服务器站点目录中的 `.env`，并在变更前创建带时间戳备份。
- 通过 Xboard 的 `admin_setting` 写接口原子更新 `app_url` 与
  `app_url_aliases`，由现有设置层清理 Redis 设置缓存。
- 清理 Laravel 配置缓存并重启 Web/Horizon 容器，使常驻进程同时读取新
  `APP_URL`；不修改数据库连接、业务数据、OpenResty vhost 或证书。

## 数据流

服务端生成订阅、
邮件登录、支付相关站点地址时优先读取数据库 `app_url`，Laravel 自身 URL 与存储
资源地址读取 `.env` 的 `APP_URL`，两处统一后不会产生混合域名。

## 失败处理与回滚

- 写入前记录 `.env`、`app_url` 和 `app_url_aliases` 原值。
- 线上任何配置检查或健康检查失败时，立即恢复 `.env` 备份和原数据库设置，再
  清缓存并重启相关容器。
- 保留动态域名和旧 `.com` 别名，确保已安装的客户端可以继续访问。
- 不删除 DNS、证书、vhost 或旧域名，因此回滚不依赖外部 DNS 传播。

## 验证标准

- 线上 `config('app.url')` 与 `admin_setting('app_url')` 都为
  `https://www.elephant111.org`。
- `app_url_aliases` 包含旧 `.com` 和既有三个备用域名，不重复包含 `.org`。
- `https://www.elephant111.org/` 302 到 `/app#/login`，`/app` 与
  `/api/v1/guest/domain/check` 返回 200；裸域名继续 301 到 `www`。
- 旧 `.com` 根路径仍通过安全模式并进入登录页，其他既有别名也保持可用。
- Web、Horizon、Redis、MariaDB 和 OpenResty 容器健康，Horizon 状态正常。
