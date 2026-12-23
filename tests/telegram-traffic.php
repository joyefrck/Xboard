<?php

declare(strict_types=1);

use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Plugin\Telegram\Plugin;

require dirname(__DIR__) . '/vendor/autoload.php';

// Run the real binding lookup and command without loading .env or contacting Telegram.
$db = new Capsule();
$db->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
$db->bootEloquent();
Container::setInstance($db->getContainer());
$sql = $db->getConnection();
$sql->statement('CREATE TABLE v2_user (id INTEGER, telegram_id INTEGER, banned INTEGER,
    plan_id INTEGER, expired_at INTEGER, transfer_enable INTEGER, u INTEGER, d INTEGER)');
$sql->statement('CREATE TABLE v2_user_traffic_packages (user_id INTEGER, status TEXT,
    total_bytes INTEGER, remaining_bytes INTEGER)');

$plugin = new class('telegram') extends Plugin {
    public string $reply = '';

    protected function sendMessage(object $msg, string $message): void
    {
        $this->reply = $message;
    }
};

$gb = 1073741824;
$cases = [
    // Plan, upload, download, expiry, banned, packages [total, remaining], expected [used, total, remaining, percent].
    'package only' => [0, 0, 0, null, 0, [[100, 60]], [40, 100, 60, 40]],
    'plan only' => [100, 10, 20, null, 0, [], [30, 100, 70, 30]],
    'mixed' => [100, 10, 20, time() + 3600, 0, [[100, 60]], [70, 200, 130, 35]],
    'expired plan' => [100, 10, 20, time() - 60, 0, [[100, 60]], [40, 100, 60, 40]],
    'multiple packages' => [0, 0, 0, null, 0, [[100, 60], [50, 20]], [70, 150, 80, 46.67]],
    'spent plan' => [100, 20, 80, null, 0, [[100, 60]], [140, 200, 60, 70]],
    'depleted history' => [0, 0, 0, null, 0, [[100, 0], [100, 60]], [140, 200, 60, 70]],
    'all depleted' => [0, 0, 0, null, 0, [[30, 0]], [30, 30, 0, 100]],
    'banned plan' => [100, 10, 20, null, 1, [], [0, 0, 0, 0]],
    'no quota' => [0, 0, 0, null, 0, [], [0, 0, 0, 0]],
];

$id = 0;
foreach ($cases as $name => [$plan, $up, $down, $expiry, $banned, $packages, $expected]) {
    ++$id;
    $sql->insert('INSERT INTO v2_user VALUES (?, ?, ?, ?, ?, ?, ?, ?)', [
        $id, $id, $banned, $plan ? 1 : null, $expiry, $plan * $gb, $up * $gb, $down * $gb,
    ]);
    foreach ($packages as [$total, $left]) {
        $sql->insert('INSERT INTO v2_user_traffic_packages VALUES (?, ?, ?, ?)', [
            $id, $left ? 'active' : 'depleted', $total * $gb, $left * $gb,
        ]);
    }

    $plugin->reply = '';
    $plugin->handleTrafficCommand((object) ['is_private' => true, 'chat_id' => $id]);
    $message = sprintf("📊 流量使用情况\n\n已用流量：%.2fG\n总流量：%.2fG\n剩余流量：%.2fG\n使用率：%.2f%%", ...$expected);
    if ($plugin->reply !== $message) {
        throw new RuntimeException("{$name}: expected {$message}, received {$plugin->reply}");
    }
}

echo "Telegram traffic: {$id} cases passed\n";
