<?php

declare(strict_types=1);

// Isolated SQLite only. The application configuration and live database are never loaded.
require dirname(__DIR__) . '/vendor/autoload.php';

use App\Http\Controllers\V2\Admin\Server\GroupController;
use App\Models\ServerGroup;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Facade;

$app = new Container();
Container::setInstance($app);
Facade::setFacadeApplication($app);
$app->instance(Illuminate\Contracts\Routing\ResponseFactory::class, new class extends Illuminate\Routing\ResponseFactory {
    public function __construct() {}
});
$db = new Capsule($app);
$db->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
$db->setAsGlobal();
$db->bootEloquent();
$app->instance('db', $db->getDatabaseManager());
$schema = $db->schema();
$schema->create('v2_server_group', function (Blueprint $table) {
    $table->increments('id');
});
$schema->create('v2_server', function (Blueprint $table) {
    $table->increments('id');
    $table->json('group_ids')->nullable();
    $table->boolean('show')->default(false);
});
foreach (['v2_plan', 'v2_user', 'v2_traffic_packages'] as $name) {
    $schema->create($name, function (Blueprint $table) {
        $table->increments('id');
        $table->integer('group_id')->nullable();
    });
}
foreach (range(1, 9) as $id) {
    Capsule::table('v2_server_group')->insert(['id' => $id]);
}
foreach ([['2'], [3], [4, '4', '5'], ['12', 13], [], null] as $ids) {
    Capsule::table('v2_server')->insert(['group_ids' => $ids === null ? null : json_encode($ids)]);
}
Capsule::table('v2_plan')->insert(['group_id' => 6]);
Capsule::table('v2_user')->insert(['group_id' => 7]);
Capsule::table('v2_traffic_packages')->insert(['group_id' => 8]);

$controller = new GroupController();
$drop = fn ($id) => $controller->drop(new Request(['id' => $id]))->getData();
$checks = 0;
function check(bool $condition, string $message): void
{
    global $checks;
    ++$checks;
    if (!$condition) throw new RuntimeException($message);
}

$rows = collect($controller->fetch(new Request())->getData()->data)->keyBy('id');
foreach ([2 => '节点', 3 => '节点', 4 => '节点', 5 => '节点', 6 => '订阅', 7 => '用户', 8 => '流量包'] as $id => $reason) {
    foreach ([$id, (string) $id] as $input) {
        $response = $drop($input);
        check($response->status === 'fail' && str_contains($response->message, $reason), "must block $reason group $id for " . gettype($input));
        check(ServerGroup::find($id) !== null, "group $id must remain");
    }
    $count = $id <= 5 ? 1 : 0;
    check($rows[$id]->server_count === $count, "list count for group $id");
    check(ServerGroup::find($id)->servers()->count() === $count, "model count for group $id");
}
foreach ([null, true, 0, '1x', [1], 999] as $badId) {
    check($drop($badId)->status === 'fail' && ServerGroup::find(1) !== null, 'invalid or missing group must not delete anything');
}
check($rows[1]->server_count === 0 && $drop('1')->data === true && !ServerGroup::find(1), 'unused group can be deleted without matching 12 or 13');
check($drop(9)->data === true && !ServerGroup::find(9), 'numeric ID can delete an unused group');
Capsule::table('v2_traffic_packages')->where('group_id', 8)->update(['group_id' => null]);
check($drop(8)->data === true && !ServerGroup::find(8), 'group is free once its last reference is removed');
check(Capsule::table('v2_traffic_packages')->count() === 1 && Capsule::table('v2_server')->count() === 6, 'related records are never deleted');
echo "Server group deletion: $checks checks passed.\n";
