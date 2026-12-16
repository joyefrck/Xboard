<?php

declare(strict_types=1);

// Exercise the real HTTP kernel and routes with an empty environment and in-memory storage.
use App\Models\Server;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Cache, DB, Queue, Schema};

require dirname(__DIR__) . '/vendor/autoload.php';
$root = sys_get_temp_dir() . '/xboard-management-' . bin2hex(random_bytes(8));
mkdir($root, 0700);
register_shutdown_function(static fn () => rmdir($root));
$app = require dirname(__DIR__) . '/bootstrap/app.php';
$app->useEnvironmentPath($root);
$app->afterBootstrapping(LoadConfiguration::class, function ($app) {
    $app['config']->set([
        'app.key' => 'base64:' . base64_encode(random_bytes(32)), 'app.env' => 'testing',
        'app.debug' => false, 'logging.default' => 'mysql', 'database.default' => 'sqlite',
        'database.connections.sqlite.database' => ':memory:', 'database.connections.sqlite.url' => null,
        'cache.default' => 'array', 'cache.stores.redis' => ['driver' => 'array'],
        'node_management_bot.token_sha256' => null,
    ]);
});
$app->instance('request', Request::create('/'));
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();
set_exception_handler(static function (Throwable $error): void { fwrite(STDERR, $error . PHP_EOL); exit(1); });
Queue::fake();
foreach (['2025_01_18_140511_create_plugins_table', '2025_07_26_000001_add_type_to_plugins_table',
    '2026_10_08_000001_create_node_automation_tables'] as $migration) {
    (require database_path("migrations/{$migration}.php"))->up();
}
Schema::create('v2_server', function (Blueprint $t) {
    $t->id(); $t->string('type'); $t->string('code')->nullable(); $t->unique(['type', 'code']);
    $t->integer('parent_id')->nullable(); $t->json('group_ids')->nullable(); $t->json('route_ids')->nullable();
    $t->string('name'); $t->decimal('rate', 8, 2); $t->json('tags')->nullable(); $t->string('host');
    $t->string('port'); $t->integer('server_port'); $t->json('protocol_settings')->nullable();
    $t->boolean('show')->default(false); $t->integer('sort')->nullable(); $t->timestamps();
});
(require database_path('migrations/2025_07_13_224539_add_column_rate_time_ranges_to_v2_server_table.php'))->up();
Schema::create('v2_server_group', function (Blueprint $t) { $t->id(); $t->string('name'); });
Schema::create('v2_log', function (Blueprint $t) {
    $t->id();
    foreach (['title', 'level', 'host', 'uri', 'method', 'ip', 'data', 'context', 'created_at', 'updated_at'] as $key) {
        $t->text($key)->nullable();
    }
});
Schema::create('v2_server_route', function (Blueprint $t) { $t->id(); $t->string('remarks'); $t->string('action_value'); });
DB::table('v2_server_group')->insert(['id' => 7, 'name' => 'Level3']);
DB::table('v2_server_route')->insert(['id' => 4, 'remarks' => 'Default', 'action_value' => 'route-secret']);

$count = 0;
function check(bool $ok, string $message): void {
    global $count;
    if (!$ok) throw new RuntimeException($message);
    ++$count;
}
$token = bin2hex(random_bytes(32));
$automation = bin2hex(random_bytes(32));
function bot(string $method, string $path, array $body = [], int $expected = 200, ?string $auth = null): array {
    global $kernel, $token;
    $headers = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];
    if ($auth !== '') $headers['HTTP_AUTHORIZATION'] = 'Bearer ' . ($auth ?? $token);
    $url = str_starts_with($path, '/api/') ? $path : '/api/v1/node-management-bot' . $path;
    $response = $kernel->handle(Request::create($url, $method, [], [], [], $headers, json_encode($body)));
    $raw = (string) $response->getContent();
    check($response->getStatusCode() === $expected, "$method $path expected $expected, got " . $response->getStatusCode() . ' ' . substr($raw, 0, 350));
    if ($expected < 300) check($response->headers->hasCacheControlDirective('no-store'), 'cache disabled');
    check(!str_contains($raw, '-secret') && !str_contains($raw, $token), 'no secrets in response');
    return json_decode($raw, true) ?? [];
}

bot('GET', '/nodes', expected: 403);
config(['node_management_bot.token_sha256' => hash('sha256', $automation), 'node_automation.bot_token_sha256' => hash('sha256', $automation)]);
bot('GET', '/nodes', expected: 403, auth: $automation);
config(['node_management_bot.token_sha256' => hash('sha256', $token), 'node_automation.bot_token_sha256' => hash('sha256', $automation)]);
bot('GET', '/nodes', expected: 401, auth: '');
bot('GET', '/nodes', expected: 401, auth: $automation);
bot('GET', '/api/v1/node-automation-bot/domains', expected: 401);
Schema::create('personal_access_tokens', function (Blueprint $t) { $t->id(); $t->string('token'); });
$admin = admin_setting('secure_path', admin_setting('frontend_admin_path', hash('crc32b', config('app.key'))));
bot('POST', "/api/v2/{$admin}/server/manage/drop", ['id' => 1], 403);
$options = bot('GET', '/options')['data'];
check($options['groups'][0]['name'] === 'Level3' && $options['routes'][0]['id'] === 4 && in_array('vless', $options['types']), 'node options');
$input = ['type' => 'vless', 'code' => '55', 'name' => 'Test A', 'host' => 'test.example.org',
    'port' => 443, 'server_port' => 8443, 'group_ids' => [7], 'route_ids' => [4], 'rate' => 1,
    'protocol_settings' => ['network' => 'tcp', 'tls' => 1, 'tls_settings' => ['server_name' => 'test.example.org',
        'headers' => ['Authorization' => 'header-secret']], 'reality_settings' => ['private_key' => 'private-secret'],
        'encryption' => ['enabled' => false, 'decryption' => 'decrypt-secret']]];
bot('POST', '/nodes', $input, 401, $automation);
foreach (['port' => '443-80', 'server_port' => 65536, 'host' => 'http://bad.test', 'group_ids' => [9],
    'route_ids' => [99], 'parent_id' => 1, 'type' => [], 'rate' => -1, 'show' => 2, 'id' => 44, 'unknown' => 1,
    'protocol_settings' => ['network' => 'tcp', 'tls' => 0]] as $field => $value) {
    bot('POST', '/nodes', array_replace($input, [$field => $value]), 422);
}
check(Server::count() === 0, 'invalid writes rejected');
$first = bot('POST', '/nodes', $input, 201)['data'];
$log = DB::table('v2_log')->where('title', 'node-management-bot')->first();
check($log && json_decode($log->context, true)['node_id'] === 1 && str_contains($log->context, 'protocol_settings'), 'write audit includes fields');
check($log->data === '[]' && !str_contains(json_encode($log), '-secret'), 'audit excludes body and credentials');
check($first['id'] === 1 && $first['display_id'] === '55' && !$first['show'], 'real id, display id and default hidden');
check(Server::find(1)->group_ids === ['7'] && $first['groups'][0]['name'] === 'Level3', 'subscription-compatible group IDs');
bot('POST', '/nodes', $input, 409);
bot('GET', '/nodes/55', expected: 404);
bot('GET', '/nodes/1');
Cache::put('SERVER_VLESS_ONLINE_USER_1', 81);
Cache::put('SERVER_VLESS_LAST_CHECK_AT_1', time());
$second = bot('POST', '/nodes', array_replace($input, ['code' => '8', 'name' => 'Test B', 'port' => '1000-1010', 'parent_id' => 1]), 201)['data'];
$list = bot('GET', '/nodes')['data'];
check(array_column($list, 'id') === [2, 1] && $list[0]['online'] === 81 && $list[1]['is_online'] === 1, 'admin order and live counters');
check(count(bot('GET', '/nodes?q=Test%20A&group_id=7&type=vless')['data']) === 1, 'search and filters');
bot('PATCH', '/nodes/1', ['name' => 'no version'], 422);
$version = ['version' => $first['version']];
bot('PATCH', '/nodes/1', $version + ['parent_id' => 2], 422);
bot('PATCH', '/nodes/1', $version + ['id' => 2], 422);
bot('PATCH', '/nodes/1', $version + ['code' => '8'], 409);
$before = Server::find(1)->getRawOriginal('protocol_settings');
$changed = bot('PATCH', '/nodes/1', $version + ['show' => true, 'rate' => 2, 'name' => 'Renamed'])['data'];
check($changed['show'] && $changed['name'] === 'Renamed' && (float) $changed['rate'] === 2.0, 'patch saved');
check(Server::find(1)->getRawOriginal('protocol_settings') === $before, 'untouched protocol remains byte identical');
bot('PATCH', '/nodes/1', $version + ['show' => false], 409);
check(Server::find(1)->show, 'stale patch cannot overwrite a change');
$next = ['version' => $changed['version']];
bot('PATCH', '/nodes/1', $next + ['protocol_settings' => ['tls' => 0]], 422);
bot('PATCH', '/nodes/1', $next + ['protocol_settings' => ['tls_settings' => ['server_name' => 'new.example.org']]]);
$settings = Server::find(1)->protocol_settings;
check($settings['tls_settings']['server_name'] === 'new.example.org' && $settings['tls_settings']['headers']['Authorization'] === 'header-secret'
    && $settings['reality_settings']['private_key'] === 'private-secret' && $settings['encryption']['decryption'] === 'decrypt-secret', 'nested patch preserves hidden data');
$detail = bot('GET', '/nodes/1')['data'];
bot('PATCH', '/nodes/1', ['version' => $detail['version'], 'protocol_settings' => ['reality_settings' => []]]);
check(Server::find(1)->protocol_settings['reality_settings']['private_key'] === 'private-secret', 'empty object cannot erase private key');
bot('DELETE', '/nodes/1', expected: 405);
check(Server::count() === 2 && Server::find(2)->name === 'Test B', 'no deletion or unrelated changes');
DB::table('v2_node_automation_groups')->insert(['domain' => $input['host'], 'enabled' => true]);
$conflict = bot('POST', '/nodes', array_replace($input, ['code' => '30', 'protocol_settings' => [
    'network' => 'xhttp', 'tls' => 1, 'backend' => ['core' => 'xray', 'release' => 'core-v1.1.0'],
]]), 422);
check(isset($conflict['errors']['protocol_settings.encryption.enabled']), 'admin automation conflict enforced');
bot('POST', '/nodes', array_replace($input, ['protocol_settings' => ['network' => 'tcp', 'tls' => 1, 'typo' => true]]), 422);
DB::table('v2_server')->where('id', 2)->update(['group_ids' => null]);
check(bot('GET', '/nodes/2')['data']['groups'] === [], 'legacy nodes with null groups');
bot('PATCH', '/nodes/2', ['version' => $second['version'], 'rate' => 3], 409);
Cache::flush(); // Array store only.
$variants = [
    'hysteria' => ['version' => 2, 'obfs' => ['password' => 'obfs-secret']],
    'trojan' => ['network' => 'tcp'], 'vmess' => ['network' => 'ws', 'tls' => 1],
    'tuic' => ['version' => 5], 'shadowsocks' => ['cipher' => 'aes-256-gcm', 'plugin_opts' => 'plugin-secret'],
    'anytls' => ['tls' => ['server_name' => 'test.example.org']], 'socks' => [],
    'naive' => ['tls' => 1], 'http' => ['tls' => 1],
    'mieru' => ['transport' => 'tcp', 'multiplexing' => 'MULTIPLEXING_LOW'],
];
foreach ($variants as $type => $settings) {
    $body = ['protocol_settings' => $settings, 'type' => $type, 'code' => $type . '-01'] + $input;
    $created = bot('POST', '/nodes', $body, 201)['data'];
    check($created['type'] === $type, "created $type");
    bot('PATCH', '/nodes/' . $created['id'], ['version' => $created['version'], 'show' => true]);
}
check(!str_contains(json_encode(DB::table('v2_log')->get()), '-secret'), 'no credentials in audit trail');
$withoutCode = array_replace($input, ['code' => null, 'name' => 'No code']);
$auto = bot('POST', '/nodes', $withoutCode, 201)['data'];
bot('POST', '/nodes', $withoutCode, 409);
bot('POST', '/nodes', array_replace($input, ['code' => (string) $auto['id']]), 409);
bot('PATCH', '/nodes/' . $auto['id'], ['type' => 'trojan', 'version' => $auto['version'], 'protocol_settings' => ['network' => 'tcp']]);
check(!str_contains(Server::find($auto['id'])->getRawOriginal('protocol_settings'), '-secret'), 'protocol switch discards previous settings');
Cache::flush();
for ($i = 0; $i < 60; ++$i) bot('GET', '/options');
bot('GET', '/options', expected: 429);
check(Queue::pushedJobs() === [], 'no jobs queued');
echo "Node management Bot API: {$count} checks passed.\n";
