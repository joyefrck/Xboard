const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');
const read = name => fs.readFileSync(path.resolve(__dirname, '../public/assets/admin', name), 'utf8');
const source = read('assets/index.js');
const section = (start, end) => source.slice(source.indexOf(start), source.indexOf(end, source.indexOf(start)));

test('dashboard shows automation counts, including zero, and links to the configuration page', () => {
  let target;
  const jsx = (type, props) => props;
  const card = vm.runInNewContext(section('function DashboardAutomationCard(', 'function nt(') + 'DashboardAutomationCard', {
    e: { jsx, jsxs: jsx }, M: () => ({ t: key => key.split('.').pop() }),
    et: () => path => { target = path; }, Jc: 'icon', nt: 'card'
  });
  const result = card({ counts: { healthyNoBackup: 12, error: 0, processing: 2 } });
  assert.equal(result.value.children[0], 12);
  assert.equal(result.value.children[1].children, 'healthyNoBackup');
  assert.equal(result.description.children[0].children[2].children, 0);
  assert.equal(result.description.children[1].children[2].children, 2);
  assert.equal(card({}).value.children[0], '—');
  result.onClick();
  assert.equal(target, '/server/automation');
  const dashboard = section('function Xm(', 'const Ct=');
  assert.match(dashboard, /DashboardAutomationCard,\{counts:l.nodeAutomation/);
  assert.doesNotMatch(dashboard, /monthlyUpload/);
  assert.match(dashboard, /ticketTodayTotal\?\?"—"/);
  assert.match(dashboard, /value:l.ticketPendingTotal/);
});

test('all dashboard languages include the status labels and today ticket total', () => {
  for (const locale of ['zh-CN', 'en-US', 'ko-KR']) {
    const ctx = {window: {}};
    vm.runInNewContext(read('locales/' + locale + '.js'), ctx);
    const stats = ctx.window.XBOARD_TRANSLATIONS[locale].dashboard.stats;
    for (const key of ['nodeAutomation', 'healthyNoBackup', 'nodeError', 'nodeProcessing']) assert.ok(stats[key]);
    assert.match(stats.todayTickets, /{{total}}/);
  }
});

test('visible dashboard polls all six queries every 5s and moves relative rank windows forward', () => {
  const dashboard = section('const dashboardRefreshMs', 'e.jsx(Xm,{})');
  assert.match(dashboard, /const dashboardRefreshMs = 5000;/);
  for (const key of ['orderStat', 'dashboardStats', 'systemStatus', 'queueStats']) {
    const query = dashboard.slice(dashboard.indexOf('queryKey:["' + key + '"'));
    assert.match(query.split('queryKey:')[1], /refetchInterval:dashboardRefreshMs/);
  }
  let now = 100000;
  const useRank = vm.runInNewContext(section('function useDashboardTrafficRank(', 'function Zm(') + 'useDashboardTrafficRank', {
    dashboardRefreshMs: 5000, oe: options => options, Ha: {getNodeTrafficData: params => params},
    zn: {last7days: {getValue: () => ({start: new Date(now - 50000), end: new Date(now)})}}
  });
  for (const type of ['node', 'user']) {
    assert.ok(dashboard.includes('useDashboardTrafficRank("' + type + '"'));
    const rank = useRank(type, 'last7days');
    assert.equal(rank.refetchInterval, 5000);
    const before = rank.queryFn();
    now += 5000;
    assert.equal(rank.queryFn().end_time, before.end_time + 5);
    const fixed = useRank(type, 'custom', {from: new Date(0), to: new Date(10000)});
    assert.equal(fixed.queryFn().end_time, 10);
  }
});
