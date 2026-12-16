const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const assert = require('node:assert/strict');

const repoRoot = path.resolve(__dirname, '..');

function readRepoFile(relativePath) {
  return fs.readFileSync(path.join(repoRoot, relativePath), 'utf8');
}

function extractBetween(source, startMarker, endMarker) {
  const start = source.indexOf(startMarker);
  assert.notEqual(start, -1, `${startMarker} exists`);

  const end = source.indexOf(endMarker, start);
  assert.notEqual(end, -1, `${endMarker} exists after ${startMarker}`);

  return source.slice(start, end);
}

test('all realtime income periods read live and archived payments by paid_at', () => {
  const controller = readRepoFile('app/Http/Controllers/V2/Admin/StatController.php');
  const service = readRepoFile('app/Services/PaymentStatistics.php');
  const payments = extractBetween(service, 'public static function payments(', 'public static function total(');
  assert.equal(payments.match(/where\('paid_at', '>=', \$startAt\)/g)?.length, 2);
  assert.equal(payments.match(/where\('paid_at', '<', \$endAt\)/g)?.length, 2);
  assert.match(payments, /unionAll\(\$archive\)/);
  assert.doesNotMatch(payments, /created_at/);

  const override = extractBetween(controller, 'public function getOverride', 'public function getOrder');
  for (const field of ['month_income', 'day_income', 'last_month_income']) {
    assert.ok(override.includes(`'${field}' => PaymentStatistics::total(`));
  }
  assert.match(controller, /PaymentStatistics::payments\(\$monthStart, \$now, withFirstPayment: true\)/);
  const stats = extractBetween(controller, 'public function getStats', 'public function getTrafficRank');
  assert.match(stats, /incomeBreakdown\(\$currentMonthStart, \$todayStart, time\(\)\)/);
  for (const variable of ['yesterdayIncome', 'lastMonthIncome', 'twoMonthsAgoIncome']) {
    assert.ok(stats.includes(`$${variable} = PaymentStatistics::total(`));
  }
});

test('non-income dashboard creation metrics keep using created_at', () => {
  const controller = readRepoFile('app/Http/Controllers/V2/Admin/StatController.php');

  assert.match(controller, /'month_register_total'\s*=>\s*User::where\('created_at'/);
  assert.match(controller, /\$currentMonthNewUsers\s*=\s*User::where\('created_at'/);
  assert.match(controller, /\$lastMonthNewUsers\s*=\s*User::where\('created_at'/);
});

test('payment history splits both totals, including same-second payments and month boundaries', () => {
  const result = require('node:child_process').spawnSync('php', ['tests/admin-dashboard-breakdown.php'], {
    cwd: repoRoot, encoding: 'utf8',
  });
  assert.equal(result.status, 0, result.stderr);
});

test('both income cards format first and repeat amounts, including zero', () => {
  const source = readRepoFile('public/assets/admin/assets/index.js');
  assert.match(extractBetween(source, 'function nt({details', 'function Xm('), /e\.jsx\(IncomeAmount,\{value:n,details\}\)/);
  const jsx = (type, props) => props.children;
  const details = require('node:vm').runInNewContext(
    extractBetween(source, 'function Qs(', 'function lt(') +
    extractBetween(source, 'function incomeDetails(', 'function nt(') + 'incomeDetails',
    { e: { jsx, jsxs: jsx } },
  );
  const translate = key => key.split('.').pop();
  for (const period of ['today', 'currentMonth']) {
    assert.ok(source.includes(`value:Qs(l.${period}Income),details:incomeDetails(t,l.${period}NewIncome,l.${period}RepeatIncome)`));
  }
  assert.equal(details(translate, 0, 12345).flat(Infinity).join(''), '｜newIncome¥0.00repeatIncome¥123.45');
  assert.equal(details(translate, undefined, undefined), null);
});

test('income details place each amount next to its label in two rows', () => {
  const source = readRepoFile('public/assets/admin/assets/index.js');
  const jsx = (type, props) => props;
  const details = require('node:vm').runInNewContext(
    extractBetween(source, 'function Qs(', 'function lt(') +
    extractBetween(source, 'function incomeDetails(', 'function nt(') + 'incomeDetails',
    { e: { jsx, jsxs: jsx } },
  );
  const [divider, rows] = details(key => key.split('.').pop(), 7350000, 5180000).children;
  assert.equal(divider.children, '｜');
  assert.equal(rows.style.gridTemplateColumns, 'max-content max-content');
  assert.equal(rows.children.length, 2);
  const [first, repeat] = rows.children;
  assert.equal(first.children[0].children, 'newIncome');
  assert.equal(first.children[1].children, '¥73500.00');
  assert.equal(repeat.children[0].children, 'repeatIncome');
  assert.equal(repeat.children[1].children, '¥51800.00');
});
