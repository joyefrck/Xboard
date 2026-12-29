<?php

declare(strict_types=1);

use App\Http\Controllers\V1\Client\ClientController;
use App\Models\User;
use App\Support\ProtocolManager;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Facade;
use Symfony\Component\Yaml\Yaml;

function admin_setting($key = null, $default = null)
{
    return match ($key) {
        'show_info_to_server_enable' => $GLOBALS['showInfo'],
        'subscribe_template_clashmeta' => "proxies: []\nproxy-groups: [{name: Select, type: select, proxies: []}]\nrules: []",
        default => $default,
    };
}

require dirname(__DIR__) . '/vendor/autoload.php';

// Use the real traffic summary and protocol renderers without loading .env.
$capsule = new Capsule();
$capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
$capsule->bootEloquent();
$db = $capsule->getConnection();
$db->statement('CREATE TABLE v2_plan (id INTEGER PRIMARY KEY, name TEXT)');
$db->statement('CREATE TABLE v2_traffic_packages (id INTEGER PRIMARY KEY, name TEXT)');
$db->statement('CREATE TABLE v2_user_traffic_packages (id INTEGER PRIMARY KEY, user_id INTEGER,
    plan_id INTEGER, traffic_package_id INTEGER, total_bytes INTEGER, remaining_bytes INTEGER, status TEXT)');
$db->table('v2_plan')->insert([['id' => 1, 'name' => 'Plan'], ['id' => 2, 'name' => 'Legacy package']]);
$db->table('v2_traffic_packages')->insert(['id' => 1, 'name' => 'Package']);

$app = new Application(dirname(__DIR__));
Facade::setFacadeApplication($app);
$app->instance('files', new Illuminate\Filesystem\Filesystem());
$app->instance('hook.filters', []);
$app->instance('translator', new Illuminate\Translation\Translator(new Illuminate\Translation\ArrayLoader(), 'zh-CN'));
$app->instance(Illuminate\Contracts\Routing\ResponseFactory::class, new class extends Illuminate\Routing\ResponseFactory {
    public function __construct() {}
});
$manager = new ProtocolManager($app);
$app->instance('protocols.manager', $manager);
$app->instance('protocols.flags', $manager->getAllFlags());

function renderSubscription(User $user, string $ua, array $nodes = [], bool $showInfo = false)
{
    $GLOBALS['showInfo'] = $showInfo;
    $request = Request::create('https://fixture.test/subscribe', 'GET', [], [], [], ['HTTP_USER_AGENT' => $ua]);
    app()->instance('request', $request);
    return (new ClientController())->doSubscribe($request, $user, $nodes);
}

function expectEqual($expected, $actual, string $label): void
{
    if ($actual !== $expected) {
        throw new RuntimeException($label . ' expected ' . json_encode($expected) . ', received ' . json_encode($actual));
    }
}

$gb = 1073741824;
$future = time() + 86400;
$past = time() - 86400;
$verge = 'clash-verge/v2.6.0';
$cases = [
    // Plan quota, upload, download, expiry, packages [quota, remaining], expected [upload, download, total, expiry].
    'expired plan and new package' => [300 * $gb, 5983574452, 88618236292, $past,
        [[180 * $gb, 192679594596]], [0, 593933724, 180 * $gb, null]],
    'unused repurchase' => [0, 10, 20, null, [[50, 0], [180, 180]], [0, 0, 180, null]],
    'stacked packages' => [0, 0, 0, null, [[50, 0], [180, 179], [20, 13]], [0, 8, 200, null]],
    'plan only' => [100, 15, 30, $future, [], [15, 30, 100, $future]],
    'plan and package' => [100, 15, 30, $future, [[50, 20]], [15, 60, 150, $future]],
    'spent plan' => [100, 15, 85, null, [[50, 20]], [15, 115, 150, null]],
    'plan above quota' => [100, 15, 100, $future, [[50, 20]], [15, 115, 150, $future]],
];

$id = 0;
foreach ($cases as $label => [$quota, $up, $down, $expiry, $packages, $expected]) {
    $legacy = $label === 'expired plan and new package';
    $user = (new User())->forceFill([
        'id' => ++$id, 'plan_id' => $quota ? 1 : null, 'transfer_enable' => $quota,
        'u' => $up, 'd' => $down, 'expired_at' => $expiry,
    ]);
    foreach ($packages as [$total, $remaining]) {
        $db->table('v2_user_traffic_packages')->insert([
            'user_id' => $id, 'plan_id' => $legacy ? 2 : null, 'traffic_package_id' => $legacy ? null : 1,
            'total_bytes' => $total, 'remaining_bytes' => $remaining, 'status' => $remaining ? 'active' : 'depleted',
        ]);
    }
    [$upload, $download, $total, $expire] = $expected;
    $header = "upload={$upload}; download={$download}; total={$total}; expire={$expire}";
    $before = $user->getAttributes();
    $response = renderSubscription($user, $verge);
    expectEqual($header, $response->headers->get('subscription-userinfo'), $label);
    expectEqual($before, $user->getAttributes(), 'Rendering must not change the account');
    if ($legacy) {
        $expiredUser = $user;
        $packageHeader = $header;
    }
}

foreach (['Clash/1.18.0', 'sing-box/1.12.0', 'Stash/3.6.5', 'v2rayN/7.15.0', 'Loon/3.3.0', 'Quantumult X/1.5.0'] as $ua) {
    $response = renderSubscription($expiredUser, $ua);
    expectEqual($packageHeader, $response->headers->get('subscription-userinfo'), $ua);
}

$node = ['name' => 'fixture', 'type' => 'shadowsocks', 'host' => '127.0.0.1', 'port' => 443,
    'password' => 'fixture', 'protocol_settings' => ['cipher' => 'aes-128-gcm']];
$response = renderSubscription($expiredUser, $verge, [$node], true);
$config = Yaml::parse($response->getContent());
expectEqual('剩余流量：179.45 GB', $config['proxies'][0]['name'], 'Clash information node');
$response = renderSubscription($expiredUser, 'Clash/1.18.0', [['type' => 'vless', 'name' => 'unsupported']]);
expectEqual(422, $response->getStatusCode(), 'Incompatible subscription');
expectEqual($packageHeader, $response->headers->get('subscription-userinfo'), 'Incompatible subscription header');
$response = renderSubscription($expiredUser, 'shadowsocks');
expectEqual(593933724, $response->getData()->bytes_used, 'Shadowsocks used');
expectEqual(192679594596, $response->getData()->bytes_remaining, 'Shadowsocks remaining');

// Another refresh after more consumption must retain the purchased total.
$db->table('v2_user_traffic_packages')->where('user_id', $expiredUser->id)->decrement('remaining_bytes', 1024);
$response = renderSubscription($expiredUser, $verge);
expectEqual('upload=0; download=593934748; total=193273528320; expire=',
    $response->headers->get('subscription-userinfo'), 'Clash Verge refresh');

echo "Subscription package traffic checks passed\n";
