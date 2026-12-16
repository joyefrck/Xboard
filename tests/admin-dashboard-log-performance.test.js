const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');
const { spawnSync } = require('node:child_process');

const repoRoot = path.resolve(__dirname, '..');
const read = (relativePath) => fs.readFileSync(path.join(repoRoot, relativePath), 'utf8');

test('Horizon retention minutes are displayed as hours in the admin dashboard', () => {
  const source = read('public/assets/admin/assets/index.js');
  const expression = source.match(/dashboard:queue\.details\.retentionPeriod",\{hours:([^}]+)\}/)?.[1];
  assert.ok(expression, 'retention display expression exists');
  assert.equal(vm.runInNewContext(expression, { ke: { periods: { failedJobs: 10080 } } }), 168);
  assert.equal(vm.runInNewContext(expression, { ke: undefined }), 0);
});

test('admin system log list caps pagination and returns trimmed heavy fields', () => {
  const controller = read('app/Http/Controllers/V2/Admin/SystemController.php');

  assert.match(controller, /private const MAX_LOG_PAGE_SIZE = 50;/);
  assert.match(controller, /min\(self::MAX_LOG_PAGE_SIZE,\s*max\(10,\s*\(int\) \$request->input\('page_size', 20\)\)\)/);
  assert.match(controller, /DB::raw\('LEFT\(`data`, ' \. self::LOG_FIELD_PREVIEW_LENGTH \. '\) as data'\)/);
  assert.match(controller, /DB::raw\('LEFT\(`context`, ' \. self::LOG_FIELD_PREVIEW_LENGTH \. '\) as context'\)/);
  assert.doesNotMatch(controller, /\$res = \$builder->forPage\(\$current,\s*\$pageSize\)\s*->get\(\)/);
  assert.match(controller, /'page_size'\s*=>\s*\$pageSize/);
});

test('admin horizon failed jobs uses repository pagination and trims heavy payloads', () => {
  const controller = read('app/Http/Controllers/V2/Admin/SystemController.php');

  assert.match(controller, /private const MAX_FAILED_JOB_PAGE_SIZE = 50;/);
  assert.match(controller, /\$jobRepository->getFailed\(\$offset - 1\)/);
  assert.doesNotMatch(controller, /collect\(\$jobRepository->getFailed\(\)\)[\s\S]{0,160}->sortByDesc\('failed_at'\)[\s\S]{0,160}->slice\(\$offset, \$pageSize\)/);
  assert.match(controller, /'payload'\s*=>\s*\$this->truncateText\(\$job->payload \?\? null, self::FAILED_JOB_PAYLOAD_PREVIEW_LENGTH\)/);
  assert.match(controller, /'exception'\s*=>\s*\$this->truncateText\(\$job->exception \?\? null\)/);
});

test('dashboard uses indexed log levels, incremental counting and shared snapshots', () => {
  const migration = read('database/migrations/2026_07_04_000001_add_level_index_to_v2_log_table.php');
  assert.match(migration, /\$table->index\('level', 'v2_log_level_index'\)/);
  const run = spawnSync('php', ['tests/admin-dashboard-performance.php'], { cwd: repoRoot, encoding: 'utf8' });
  assert.equal(run.status, 0, run.stdout + run.stderr);
  assert.match(run.stdout, /dashboard performance: \d+ checks passed/);
});
