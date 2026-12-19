const test = require('node:test');
const assert = require('node:assert/strict');
const moduleReady = require('./admin-module-loader.cjs')('node-automation.js');
const group = (state, backups = []) => ({ state, current_ip: '198.51.100.1', backups, domain: 'node.example.test', nodes: [] });

test('green healthy status requires at least one enabled standby distinct from the current IP', async () => {
  const { groupStatus, standbyCount } = await moduleReady;
  const current = { enabled: true, ip: '198.51.100.1' };
  const disabled = { enabled: false, ip: '198.51.100.2' };
  const standby = { enabled: true, ip: '198.51.100.3', state: 'unchecked' };
  const empty = group('healthy', [current, disabled]);
  assert.equal(standbyCount(empty), 0);
  assert.deepEqual(groupStatus(empty), { key: 'healthy_no_backup', label: '正常 · 无备用' });
  assert.equal(groupStatus({ state: 'healthy' }).key, 'healthy_no_backup');
  const protectedGroup = group('healthy', [current, disabled, standby]);
  assert.equal(standbyCount(protectedGroup), 1);
  assert.deepEqual(groupStatus(protectedGroup), { key: 'healthy', label: '正常' });
});

test('all group states retain specific labels while mapping to consistent filter categories', async () => {
  const { groupStatus, stateLabels, statusFilters } = await moduleReady;
  const categories = {
    paused: 'paused', unconfigured: 'unconfigured', suspect: 'error', no_backup: 'error',
    probe_error: 'error', config_error: 'error', dns_conflict: 'error',
    switching: 'processing', propagating: 'processing', dns_unknown: 'processing',
  };
  for (const [state, key] of Object.entries(categories)) {
    assert.deepEqual(groupStatus(group(state)), { key, label: stateLabels[state] });
    assert.ok(statusFilters.some(item => item.key === key));
  }
  assert.deepEqual(groupStatus(group('future_state')), { key: 'other', label: 'future_state' });
  assert.deepEqual(groupStatus(group(null)), { key: 'other', label: '未知状态' });
});

test('status multiselect forms a union, combines with search and preserves node order', async () => {
  const { filterGroups } = await moduleReady;
  const rows = [
    { ...group('healthy', [{ enabled: true, ip: '198.51.100.2' }]), domain: 'sg.example.test', nodes: [{ id: 1, display_id: 207, name: '新加坡专线' }] },
    { ...group('paused'), domain: 'jp.example.test', nodes: [{ id: 2, display_id: 208, name: '东京专线' }] },
    { ...group('config_error'), domain: 'hk.example.test', nodes: [{ id: 3, display_id: 209, name: '香港专线' }] },
    { ...group('healthy'), domain: 'us.example.test', nodes: [{ id: 4, name: '美国专线' }] },
  ];
  assert.deepEqual(filterGroups(rows), rows);
  assert.deepEqual(filterGroups(rows, '', ['error', 'healthy']), [rows[0], rows[2]]);
  assert.deepEqual(filterGroups(rows, ' 专线 ', ['error', 'paused']), [rows[1], rows[2]]);
  assert.deepEqual(filterGroups(rows, ' JP.EXAMPLE '), [rows[1]]);
  assert.deepEqual(filterGroups(rows, '208', ['healthy', 'paused']), [rows[1]]);
  assert.deepEqual(filterGroups(rows, '4', ['healthy_no_backup']), [rows[3]]);
  assert.deepEqual(filterGroups(rows, 'missing', ['error']), []);
  assert.deepEqual(filterGroups(rows, '', ['healthy_no_backup']), [rows[3]]);
  assert.deepEqual(filterGroups(rows), rows); // Clearing both controls restores every domain.
});

test('account editing stays available beside running policies and only locks the pending row', async () => {
  const { createAutomationPage } = await moduleReady;
  const data = {
    groups: [{ ...group('healthy'), enabled: true, pending_operation: { status: 'running' } }],
    permission_groups: [{ id: 1, name: 'level2' }, { id: 2, name: 'level3' }],
    probe_accounts: [{ group_id: 1, id: 42, email: 'probe@example.test' }],
    account_changes: [{ group_id: 2, status: 'pending', user_id: 43, message: '正在验证' }],
  };
  const inputs = {};
  const React = {
    useState: initial => [initial?.permission_groups ? data : initial, () => {}],
    useRef: value => ({ current: value }), useEffect() {},
    createElement(type, props, ...children) {
      if (type?.name === 'GroupAccountRow') return type(props);
      if (type === 'input') inputs[props['aria-label']] = props;
      return { type, props, children };
    },
  };
  const original = global.window;
  try {
    global.window = { settings: { secure_path: 'preview' } };
    createAutomationPage({ React, layout: {} })();
    assert.ok(inputs['筛选域名或节点']);
    assert.equal(inputs['level2 公共检测账号搜索'].disabled, false);
    assert.equal(inputs['level3 公共检测账号搜索'].disabled, true);
  } finally {
    if (original === undefined) delete global.window;
    else global.window = original;
  }
});

test('submitting or polling one domain leaves the next domain available', async () => {
  const { createAutomationPage } = await moduleReady;
  const data = { groups: [1, 2].map(id => ({ ...group('paused'), id, domain: id + '.example.test', record_id: 'r' + id })) };
  const hooks = [], rows = {}, posts = [];
  let index = 0, mount;
  const React = {
    useState(initial) {
      const i = index++;
      if (!(i in hooks)) hooks[i] = initial;
      return [hooks[i], value => { hooks[i] = typeof value === 'function' ? value(hooks[i]) : value; }];
    },
    useRef(value) { return hooks[index++] ??= { current: value }; },
    useEffect(fn, deps) { if (!deps.length) mount = fn; },
    createElement(type, props, ...children) {
      if (type?.name === 'GroupRow') {
        const actions = type(props).children[3];
        rows[props.group.id] = actions.children.map(button => ({ ...button.props, text: button.children[0] }));
      }
      return { type, props, children };
    },
  };
  const api = { get: async () => ({ data }), post: (_, body) => new Promise(resolve => posts.push({ id: body.id, resolve })) };
  const original = global.window;
  try {
    global.window = { settings: { secure_path: 'preview' } };
    const Page = createAutomationPage({ React, api, layout: {} });
    const render = () => { index = 0; Page(); };
    render();
    mount();
    await new Promise(resolve => setImmediate(resolve));
    render();
    const first = rows[1][0].onClick();
    render();
    assert.equal(rows[1][0].disabled, true);
    assert.equal(rows[2][0].disabled, false);
    assert.equal(rows[2][1].disabled, false);
    const second = rows[2][0].onClick();
    assert.deepEqual(posts.map(p => p.id), [1, 2]);
    posts[1].resolve({ data: { id: 22, status: 'queued' } });
    await second;
    render();
    assert.equal(rows[2][0].text, '暂停自动化');
    assert.equal(rows[1][0].disabled, true);
    posts[0].resolve({ status: 'fail', message: 'submission failed' });
    await first;
    render();
    assert.equal(rows[1][0].disabled, false);
    assert.equal(rows[2][0].text, '暂停自动化');
    assert.equal(rows[2][1].disabled, true);
  } finally {
    if (original === undefined) delete global.window;
    else global.window = original;
  }
});
