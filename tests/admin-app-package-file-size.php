<?php

declare(strict_types=1);

// In-memory fixtures only; never bootstrap Laravel or read .env.
require dirname(__DIR__) . '/vendor/autoload.php';

use App\Http\Controllers\V2\Admin\AppPackageController;
use App\Models\AppVersion;
use App\Models\DistributionApp;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Facade;
use Illuminate\Validation\ValidationException;

$app = new Container();
Container::setInstance($app);
Facade::setFacadeApplication($app);
$app->instance('config', new Illuminate\Config\Repository());
$app->instance(Illuminate\Contracts\Routing\ResponseFactory::class, new class extends Illuminate\Routing\ResponseFactory {
    public function __construct() {}
});
$errors = [];
$app->instance('log', new class($errors) {
    public function __construct(private array &$errors) {}
    public function error($error): void { $this->errors[] = (string) $error; }
});
if (!class_exists('Log')) {
    class_alias(Illuminate\Support\Facades\Log::class, 'Log');
}
$db = new Capsule($app);
$db->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
$db->setAsGlobal();
$db->bootEloquent();
$app->instance('db', $db->getDatabaseManager());
$validation = new Illuminate\Validation\Factory(
    new Illuminate\Translation\Translator(new Illuminate\Translation\ArrayLoader(), 'en'), $app
);
$validation->setPresenceVerifier(new Illuminate\Validation\DatabasePresenceVerifier($db->getDatabaseManager()));
$app->instance(Illuminate\Contracts\Validation\Factory::class, $validation);
Request::macro('validate', function (array $rules, ...$params) {
    return validator($this->all(), $rules, ...$params)->validate();
});

$db->schema()->create('v2_distribution_apps', function (Blueprint $table): void {
    $table->id();
    $table->string('name');
    $table->string('app_key')->unique();
    $table->text('description')->nullable();
    $table->string('distribution_scope')->default('download_only');
    $table->boolean('is_active')->default(true);
    $table->timestamps();
});
$db->schema()->create('v2_app_versions', function (Blueprint $table): void {
    $table->id();
    $table->unsignedBigInteger('app_id')->nullable();
    $table->string('platform', 32);
    $table->string('channel', 32)->default('stable');
    $table->string('arch', 32)->nullable();
    $table->string('version', 32);
    $table->unsignedInteger('build_number');
    $table->unsignedInteger('min_supported_build')->default(0);
    $table->string('download_url', 2048)->nullable();
    $table->unsignedBigInteger('file_size')->nullable();
    $table->string('sha256', 64)->nullable();
    $table->text('release_notes')->nullable();
    $table->boolean('is_force')->default(false);
    $table->boolean('is_enabled')->default(false);
    $table->unsignedInteger('published_at')->nullable();
    $table->timestamps();
});

$official = DistributionApp::create([
    'name' => '大象网络官方App桌面版',
    'app_key' => 'elephant-route-desktop',
    'distribution_scope' => DistributionApp::SCOPE_OFFICIAL_UPDATE,
    'is_active' => true,
]);
$thirdParty = DistributionApp::create([
    'name' => 'Example Client',
    'app_key' => 'example-client',
    'distribution_scope' => DistributionApp::SCOPE_DOWNLOAD_ONLY,
    'is_active' => true,
]);

$controller = new AppPackageController();
$checks = 0;
$expect = function (bool $condition, string $message) use (&$checks, &$errors): void {
    if (!$condition) {
        throw new RuntimeException($message . ($errors ? ' | logged: ' . implode(' | ', $errors) : ''));
    }
    $checks++;
};
$call = function (string $method, array $payload) use ($controller): Illuminate\Http\JsonResponse {
    $request = new Request();
    $request->replace($payload);

    return $controller->{$method}($request);
};
$sha = str_repeat('a', 64);
$build = 30000;
$publish = function (array $size, array $overrides = []) use ($call, $official, $sha, &$build): AppVersion {
    $response = $call('saveVersion', array_merge([
        'app_id' => $official->id,
        'platform' => 'macos',
        'arch' => 'arm64',
        'version' => '3.0.0',
        'build_number' => ++$build,
        'is_enabled' => 1,
        'download_url' => 'https://downloads.example.test/elephant-3.0.0.dmg',
        'sha256' => $sha,
    ], $size, $overrides));
    if ($response->getStatusCode() !== 200) {
        throw new RuntimeException('saveVersion failed: ' . $response->getContent());
    }

    return AppVersion::findOrFail($response->getData(true)['data']['id']);
};
$edit = function (AppVersion $version, array $changes) use ($call): Illuminate\Http\JsonResponse {
    return $call('updateVersion', array_merge([
        'id' => $version->id,
        'version' => $version->version,
        'build_number' => $version->build_number,
        'release_notes' => $version->release_notes,
        'download_url' => $version->download_url,
        'sha256' => $version->sha256,
    ], $changes));
};

// Publishing stores the exact byte count from the new field, from JSON ints or form strings.
$exact = $publish(['file_size' => 58873453]);
$expect($exact->file_size === 58873453, 'Exact file_size integer is stored as-is');
$fromString = $publish(['file_size' => '58877542']);
$expect($fromString->file_size === 58877542, 'Exact file_size string is stored as-is');
$both = $publish(['file_size' => 58873453, 'file_size_mb' => '56.15']);
$expect($both->file_size === 58873453, 'Exact file_size wins over legacy file_size_mb');

// Legacy MB input keeps working for older callers.
$legacy = $publish(['file_size_mb' => '85.5']);
$expect($legacy->file_size === 89653248, 'Legacy file_size_mb is converted to bytes');
$legacyFine = $publish(['file_size_mb' => 56.1461]);
$expect($legacyFine->file_size === 58873453, 'Legacy high-precision MB still resolves to exact bytes');
$noSize = $publish([]);
$expect($noSize->file_size === null, 'Size stays optional when publishing');
$third = $publish(['file_size' => 1234567], [
    'app_id' => $thirdParty->id,
    'platform' => 'android',
    'arch' => null,
    'sha256' => null,
    'download_url' => 'https://downloads.example.test/example.apk',
]);
$expect($third->file_size === 1234567, 'Third-party packages accept exact bytes too');

// Invalid byte counts are rejected before anything is written.
foreach (['56.15', -1, 'abc'] as $invalid) {
    try {
        $publish(['file_size' => $invalid]);
        throw new RuntimeException('Invalid file_size must be rejected: ' . var_export($invalid, true));
    } catch (ValidationException) {
        $expect(true, 'Invalid file_size is rejected');
    }
}

// Editing other fields with the prefilled exact value keeps the bytes unchanged.
$response = $edit($exact, ['release_notes' => '修复更新校验', 'file_size' => (string) $exact->file_size]);
$expect($response->getStatusCode() === 200, 'Update with unchanged exact size succeeds');
$exact->refresh();
$expect($exact->file_size === 58873453, 'Unchanged exact size survives an edit');
$expect($exact->release_notes === '修复更新校验', 'Release notes edit is applied');

// Callers that omit the size entirely never touch the stored bytes.
$expect($edit($exact, ['release_notes' => '只改说明'])->getStatusCode() === 200, 'Update without size succeeds');
$expect($exact->refresh()->file_size === 58873453, 'Omitting size keeps the exact bytes');

// A stale page sending the rounded MB it was shown keeps the exact bytes.
$expect($edit($exact, ['file_size_mb' => '56.15'])->getStatusCode() === 200, 'Legacy rounded MB update succeeds');
$expect($exact->refresh()->file_size === 58873453, 'Rounded legacy MB matching the stored size keeps exact bytes');
$expect($edit($exact, ['file_size_mb' => 56.1461])->getStatusCode() === 200, 'Legacy precise MB update succeeds');
$expect($exact->refresh()->file_size === 58873453, 'Legacy MB at higher precision that matches keeps exact bytes');

// Deliberate changes still apply, through either field.
$expect($edit($exact, ['file_size_mb' => '56.1500'])->getStatusCode() === 200, 'Legacy MB correction succeeds');
$expect($exact->refresh()->file_size === 58877542, 'Legacy MB that differs at its precision updates the size');
$expect($edit($exact, ['file_size' => 58873453])->getStatusCode() === 200, 'Exact size correction succeeds');
$expect($exact->refresh()->file_size === 58873453, 'Exact file_size update replaces the stored bytes');

// Clearing the field explicitly removes the size, as before.
$expect($edit($exact, ['file_size' => ''])->getStatusCode() === 200, 'Clearing size succeeds');
$expect($exact->refresh()->file_size === null, 'Explicitly empty size clears the stored bytes');

$expect($errors === [], 'No unexpected server errors were logged');

echo "admin app package file size: {$checks} checks passed\n";
