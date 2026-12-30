<?php
declare(strict_types=1);

function admin_setting($key = null, $default = null) {
    return $GLOBALS['passwall_subscription_settings'][$key] ?? $default;
}

require dirname(__DIR__) . '/vendor/autoload.php';

use App\Http\Controllers\V1\Client\ClientController;
use App\Models\User;
use App\Protocols\General;
use App\Services\Plugin\HookManager;
use App\Services\UserService;
use App\Services\VlessConfigService;
use App\Support\ProtocolManager;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Facade;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Yaml\Yaml;

$checks = 0;
function check(bool $condition, string $message): void {
    global $checks;
    if (!$condition) throw new RuntimeException($message);
    $checks++;
}

function passwallSubscription(
    string $ua,
    array $nodes,
    ?string $flag = null,
    bool $reuseContainer = false,
    array $headers = [],
    array $query = []
): Response {
    $app = $reuseContainer ? Facade::getFacadeApplication() : new Application(dirname(__DIR__));
    if (!$reuseContainer) Facade::clearResolvedInstances();
    Facade::setFacadeApplication($app);
    $app->instance('files', new Illuminate\Filesystem\Filesystem());
    $app->instance('hook.filters', []);
    $manager = new ProtocolManager($app);
    $manager->registerAllProtocols();
    $app->instance('protocols.manager', $manager);
    $app->instance('protocols.flags', $manager->getAllFlags());
    $app->instance(Illuminate\Contracts\Routing\ResponseFactory::class, new class extends Illuminate\Routing\ResponseFactory {
        public function __construct() {}
    });
    $app->instance(UserService::class, new class extends UserService {
        public function getTrafficSummary(User $user): array {
            return ['effective_transfer_enable' => 1073741824, 'effective_expired_at' => 2000000000];
        }
    });
    $GLOBALS['passwall_subscription_settings'] = [
        'app_name' => 'Passwall fixture',
        'subscribe_template_clashmeta' => Yaml::dump([
            'proxies' => [],
            'proxy-groups' => [['name' => 'select', 'type' => 'select', 'proxies' => []]],
            'rules' => ['MATCH,select'],
        ], 10),
    ];
    if ($flag !== null) $query['flag'] = $flag;
    $request = Request::create('https://subscription.example.test/s/private-fixture-token', 'GET', $query, [], [], [
        'HTTP_USER_AGENT' => $ua, 'HTTP_ACCEPT' => '*/*', ...$headers,
    ]);
    $app->instance('request', $request);
    $user = (new User())->forceFill(['uuid' => '11111111-1111-4111-8111-111111111111', 'u' => 17, 'd' => 29]);
    return (new ClientController())->doSubscribe($request, $user, $nodes);
}

if (($argv[1] ?? '') === '--render') {
    $input = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
    $response = passwallSubscription($input['ua'], $input['nodes'], $input['flag'] ?? null, headers: $input['headers'] ?? []);
    echo json_encode(['status' => $response->getStatusCode(), 'headers' => $response->headers->all(), 'body' => $response->getContent()], JSON_THROW_ON_ERROR);
    exit;
}

$settings = [
    'tls' => 2, 'network' => 'tcp', 'flow' => 'xtls-rprx-vision',
    'reality_settings' => ['server_name' => 'fixture.test', 'public_key' => 'fixture-public-key', 'private_key' => 'server-private-never-export', 'short_id' => '0123456789abcdef', 'support_x25519mlkem768' => true],
];
$modern = ['name' => '东京 # & 03', 'type' => 'vless', 'host' => '2001:db8::1', 'port' => 3001, 'password' => '11111111-1111-4111-8111-111111111111', 'protocol_settings' => $settings];
$legacy = $modern;
$legacy['protocol_settings']['reality_settings']['support_x25519mlkem768'] = false;
$encrypted = $modern;
$encrypted['protocol_settings']['encryption'] = ['enabled' => true, 'encryption' => 'client-encryption', 'decryption' => 'server-decryption-never-export'];
$xhttp = $modern;
$xhttp['protocol_settings']['network'] = 'xhttp';
$xhttp['protocol_settings']['flow'] = '';
$fixtureNodes = [$modern, $encrypted, $xhttp, $legacy];

foreach (['passwall', 'passwall/26.10.1', 'PassWall/25.12.1-r1', 'passwall2', 'passwall2/26.10.1'] as $ua) {
    foreach ([null, 'general', 'passwall', 'passwall2'] as $flag) {
        $response = passwallSubscription($ua, $fixtureNodes, $flag);
        check($response->getStatusCode() === 200, 'native Passwall subscription succeeds');
        $body = base64_decode($response->getContent(), true);
        $lines = array_values(array_filter(explode("\r\n", (string) $body)));
        check(count($lines) === 2, 'only standard modern and legacy REALITY returned');
        parse_str(parse_url($lines[0], PHP_URL_QUERY), $params);
        check($params['security'] === 'reality' && $params['type'] === 'tcp' && $params['flow'] === 'xtls-rprx-vision', 'standard TCP REALITY Vision URI');
        check($params['fp'] === 'chrome' && $params['pbk'] === 'fixture-public-key' && $params['sid'] === '0123456789abcdef' && $params['sni'] === 'fixture.test', 'Chrome and REALITY authentication survive rendering');
        check($params['encryption'] === 'none', 'enhanced encryption never downgraded');
        check(parse_url($lines[0], PHP_URL_HOST) === '[2001:db8::1]' && rawurldecode(parse_url($lines[0], PHP_URL_FRAGMENT)) === $modern['name'], 'IPv6 and special display names preserved');
        check(!str_contains($body, 'server-private-never-export') && !str_contains($body, 'server-decryption-never-export') && !str_contains($body, 'backend'), 'server secrets excluded');
        check($response->headers->get('X-Subscription-Compatible-Nodes') === '2' && $response->headers->get('X-Subscription-Filtered-Nodes') === '2', 'filter diagnostics accurate');
    }
}
foreach (['curl/8.0', 'Other/26.10.1 passwall2', 'notpasswall/26.10.1', 'passwallish/26.10.1', 'passwall2evil/26.10.1'] as $ua) {
    check(passwallSubscription($ua, [$modern], 'passwall2')->getStatusCode() === 422, 'format or embedded token cannot grant native identity');
}
check(passwallSubscription('', [$modern], 'passwall2')->getStatusCode() === 422, 'empty UA cannot opt in using a format flag');
foreach (['passwall', 'passwall2'] as $ua) {
    $response = passwallSubscription($ua, [$modern]);
    check($response->getStatusCode() === 200 && $response->headers->get('X-Subscription-Compatible-Nodes') === '1', 'all-modern subscription no longer returns 422');
}
foreach ([$encrypted, $xhttp] as $node) {
    check(passwallSubscription('passwall2', [$node])->getStatusCode() === 422, 'enhanced node stays filtered');
}
foreach (['ws', 'grpc', 'httpupgrade', 'kcp'] as $transport) {
    $node = $modern;
    $node['protocol_settings']['network'] = $transport;
    $node['protocol_settings']['flow'] = '';
    check(passwallSubscription('passwall2', [$node])->getStatusCode() === 422, 'unverified modern transport stays filtered');
}
$http = $modern;
$http['protocol_settings']['network_settings']['header']['type'] = 'http';
check(passwallSubscription('passwall', [$http])->getStatusCode() === 422, 'HTTP camouflage stays filtered');
check(!VlessConfigService::supportsClient($settings, 'ClashMeta', 'passwall2', '26.10.1'), 'foreign renderer stays filtered');
$registered = $modern;
unset($registered['protocol_settings']['reality_settings']['support_x25519mlkem768']);
$registered['protocol_settings']['backend'] = ['core' => 'xray', 'release' => 'core-v1.1.0'];
check(passwallSubscription('passwall2', [$registered])->getStatusCode() === 200, 'registered backend gets same policy');
check(passwallSubscription('curl/8.0', [$legacy])->getStatusCode() === 200, 'legacy import unchanged');

// The downloader's UA can be a preset unrelated to the installed proxy core.
$downloads = [
    'curl/8.12.1' => 'uri',
    'curl/7.88.1' => 'uri',
    'v2rayN/9.99' => 'uri',
    'clash-verge/v2.4.5' => 'yaml',
    'clash.meta/1.19.20' => 'yaml',
    'OpenClash' => 'yaml',
    'OpenClash/v0.47.0' => 'yaml',
];
$ws = $modern;
$ws['protocol_settings']['network'] = 'ws';
$unsupported = [$encrypted, $xhttp, $http, $ws];
$legacy['name'] = 'legacy';
foreach ($downloads as $ua => $format) {
    $headers = $ua === 'v2rayN/9.99' ? ['HTTP_ACCEPT_ENCODING' => 'identity'] : [];
    $response = passwallSubscription($ua, [$modern, ...$unsupported], headers: $headers);
    check($response->getStatusCode() === 200, "router download succeeds: $ua");
    check($response->headers->get('X-Subscription-Compatible-Nodes') === '1'
        && $response->headers->get('X-Subscription-Filtered-Nodes') === '4'
        && $response->headers->get('X-Subscription-Vless-Filtered-Nodes') === '4', "accurate router counts: $ua");
    $body = $response->getContent();
    if ($format === 'uri') {
        check($body === passwallSubscription('passwall', [$modern])->getContent(), "native PassWall URI preserved: $ua");
        $body = base64_decode($body, true);
    } else {
        $config = Yaml::parse($body);
        check(array_column($config['proxies'], 'name') === [$modern['name']]
            && $config['proxy-groups'][0]['proxies'] === [$modern['name']], "OpenClash proxy and selector: $ua");
        $proxy = $config['proxies'][0];
        check($proxy['client-fingerprint'] === 'chrome' && $proxy['reality-opts']['support-x25519mlkem768'] === true
            && $proxy['flow'] === 'xtls-rprx-vision' && $proxy['reality-opts']['public-key'] === 'fixture-public-key'
            && $proxy['reality-opts']['short-id'] === '0123456789abcdef', "OpenClash REALITY parameters: $ua");
        check($response->headers->get('subscription-userinfo') === 'upload=17; download=29; total=1073741824; expire=2000000000', "OpenClash traffic metadata: $ua");
    }
    check(!str_contains($body, 'never-export') && !str_contains($body, 'backend'), "no private material: $ua");
    check(passwallSubscription($ua, [$registered], headers: $headers)->getStatusCode() === 200, "backend-inferred REALITY: $ua");
    $failed = passwallSubscription($ua, $unsupported, headers: $headers);
    check($failed->getStatusCode() === 422 && json_decode($failed->getContent(), true)['code'] === 'NO_COMPATIBLE_NODES', "unsupported transports stay rejected: $ua");
    $mixed = passwallSubscription($ua, [$modern, $legacy], headers: $headers);
    check($mixed->headers->get('X-Subscription-Compatible-Nodes') === '1'
        && $mixed->headers->get('X-Subscription-Filtered-Nodes') === '1'
        && str_contains($format === 'uri' ? base64_decode($mixed->getContent(), true) : $mixed->getContent(), 'legacy'), "existing successful download unchanged: $ua");
}
foreach (['', 'curl', 'curl/8.12.1 other', 'Other/1.0 curl/8.12.1', 'v2rayN', 'v2rayN/9.98',
    'clash-verge/v2.4.4', 'clash-verge/v2.4.5 Platform/windows', 'clash.meta/1.19.19', 'mihomo/1.19.20',
    'OpenClashExtra', 'Other/1.0 OpenClash', 'Clash', 'Mozilla/5.0'] as $ua) {
    check(passwallSubscription($ua, [$modern])->getStatusCode() === 422, "unrelated client stays filtered: $ua");
}
$batch = array_map(fn($i) => array_replace($modern, ['name' => "node-$i"]), range(1, 44));
foreach ($downloads as $ua => $format) {
    foreach (['general', 'meta', 'passwall2', 'openclash'] as $flag) {
        check(passwallSubscription($ua, [$modern], $flag)->getStatusCode() === 422, "explicit format cannot enable fallback: $ua $flag");
    }
    foreach ([['types' => 'vless'], ['filter' => '东京']] as $query) {
        check(passwallSubscription($ua, [$modern], query: $query)->getStatusCode() === 422, "filtered request keeps normal policy: $ua");
    }
    foreach ([['HTTP_ACCEPT' => 'application/json'], ['HTTP_ACCEPT_ENCODING' => 'gzip']] as $headers) {
        check(passwallSubscription($ua, [$modern], headers: $headers)->getStatusCode() === 422, "non-downloader headers retain original policy: $ua");
    }
    $response = passwallSubscription($ua, $batch, reuseContainer: true);
    $body = $response->getContent();
    $count = $format === 'uri' ? substr_count(base64_decode($body, true), 'vless://') : count(Yaml::parse($body)['proxies']);
    check($response->headers->get('X-Subscription-Compatible-Nodes') === '44' && $count === 44, "all 44 router nodes emitted: $ua");
    check(passwallSubscription('mihomo/1.19.31', [$modern], reuseContainer: true)->getStatusCode() === 422, 'no fallback leaks to the next request');
}
$hookCalls = 0;
HookManager::registerFilter('protocol.servers.filtered', static function ($servers) use (&$hookCalls) {
    $hookCalls++;
    return array_slice($servers, 1);
});
$protocol = new General([], [$modern, $encrypted], allowRouterFallback: true);
check($hookCalls === 1 && $protocol->subscriptionDiagnostics()['compatible_nodes'] === 0, 'fallback respects plugin removals without rerunning hooks');
foreach ([false, true, true] as $reuse) {
    $response = passwallSubscription('passwall2', array_fill(0, 18, $modern), null, $reuse);
    check($response->getStatusCode() === 200 && substr_count(base64_decode($response->getContent(), true), 'vless://') === 18, '18 nodes retained on import and consecutive refreshes');
    check($response->headers->get('X-Subscription-Filtered-Nodes') === '0', 'refresh diagnostics independent');
}
echo "Passwall REALITY actual subscription pipeline: {$checks} checks passed\n";
