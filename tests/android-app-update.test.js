const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const assert = require('node:assert/strict');

const repoRoot = path.resolve(__dirname, '..');

function readRepoFile(relativePath) {
  return fs.readFileSync(path.join(repoRoot, relativePath), 'utf8');
}

test('guest app update endpoint scopes updates by app key and returns the direct external URL', () => {
  const controller = readRepoFile('app/Http/Controllers/V1/Guest/AppUpdateController.php');
  const version = readRepoFile('app/Models/AppVersion.php');

  assert.match(controller, /use App\\Models\\DistributionApp;/);
  assert.match(controller, /'app_key'\s*=>\s*'nullable\|string\|max:64'/);
  assert.match(controller, /DistributionApp::where\('app_key',\s*\$appKey\)/);
  assert.match(controller, /->where\('is_active',\s*true\)/);
  assert.match(controller, /->where\('app_id',\s*\$app->id\)/);
  assert.match(controller, /whereNotNull\('download_url'\)/);
  assert.doesNotMatch(controller, /whereHas\('artifact'\)/);
  assert.match(controller, /\$latestPayload\s*=\s*\$latest->toClientArray\(\)/);
  assert.match(version, /'download_url'\s*=>\s*\$this->download_url/);
  assert.doesNotMatch(controller, /temporarySignedRoute|app-downloads\.download|download_handle/);
});

test('guest app update endpoint uses build number only for equal or invalid versions', () => {
  const controller = readRepoFile('app/Http/Controllers/V1/Guest/AppUpdateController.php');

  assert.match(controller, /private function normalizeVersionParts\(string \s*\$version\): \?array/);
  assert.match(controller, /private function compareVersions\(string \s*\$left,\s*string \s*\$right\): \?int/);
  assert.match(controller, /\$versionComparison = \$this->compareVersions\(\$latest->version,\s*\$currentVersion\);/);
  assert.match(controller, /if \(\$versionComparison === null \|\| \$versionComparison === 0\)/);
  assert.match(controller, /\$hasUpdate = \$latest->build_number > \$currentBuild;/);
  assert.match(controller, /else \{\s*\$hasUpdate = \$versionComparison > 0;/);
  assert.match(controller, /Collection::make\(\$candidates\)->sort\(function \(AppVersion \$left,\s*AppVersion \$right\) \{/);
  assert.match(controller, /return \$this->compareVersions\(\$right->version,\s*\$left->version\)/);
});
