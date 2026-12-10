const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const loadAdminModule = require('./admin-module-loader.cjs');

function collectElements(node, list = []) {
  if (!node) return list;
  if (Array.isArray(node)) {
    node.forEach(child => collectElements(child, list));
    return list;
  }
  if (typeof node !== 'object') return list;
  if (typeof node.type === 'function') {
    const rendered = node.type({ ...(node.props || {}), children: node.children });
    return collectElements(rendered, list);
  }
  list.push(node);
  if (Array.isArray(node.children)) {
    node.children.forEach(child => collectElements(child, list));
  }
  return list;
}

function createMockReact() {
  return {
    createElement: (type, props, ...children) => ({
      type,
      props: props || {},
      children: children.flat(Infinity),
    }),
    useState: initial => [initial, () => {}],
    useEffect: () => {},
  };
}

test('toValidUnixSeconds 和 formatUnixDisplay 安全防御无效值，避免出现 Invalid Date', async () => {
  const { toValidUnixSeconds, formatUnixDisplay } = await loadAdminModule('coupon-validity.js');

  assert.equal(toValidUnixSeconds(NaN), null);
  assert.equal(toValidUnixSeconds(null), null);
  assert.equal(toValidUnixSeconds(undefined), null);
  assert.equal(toValidUnixSeconds(''), null);
  assert.equal(toValidUnixSeconds('invalid'), null);
  assert.equal(toValidUnixSeconds(0), null);

  assert.equal(formatUnixDisplay(NaN, '请选择日期时间'), '请选择日期时间');
  assert.equal(formatUnixDisplay(null, '请选择日期时间'), '请选择日期时间');

  const sample = Math.floor(new Date(2026, 8, 1, 10, 27, 31).getTime() / 1000);
  assert.equal(toValidUnixSeconds(sample), sample);
  assert.equal(toValidUnixSeconds(String(sample)), sample);
  assert.equal(toValidUnixSeconds(sample * 1000), sample);
  assert.equal(formatUnixDisplay(sample), '2026-09-01 10:27:31');
});

test('年/月/日组装自动钳制当月最大天数（含闰年与平年 2 月）', async () => {
  const { fromDateParts, toDateParts, getDaysInMonth } = await loadAdminModule('coupon-validity.js');

  assert.equal(getDaysInMonth(2024, 2), 29);
  assert.equal(getDaysInMonth(2026, 2), 28);
  assert.equal(getDaysInMonth(2026, 4), 30);

  // 将 3 月 31 日切换至平年 2 月时，自动收敛到 2 月 28 日而不是溢出到 3 月 3 日
  const nonLeapFeb = fromDateParts({ year: 2026, month: 2, day: 31, hour: 12, minute: 30, second: 45 });
  assert.deepEqual(toDateParts(nonLeapFeb), {
    year: 2026,
    month: 2,
    day: 28,
    hour: 12,
    minute: 30,
    second: 45,
  });

  // 闰年 2 月应保留 29 日
  const leapFeb = fromDateParts({ year: 2028, month: 2, day: 31, hour: 0, minute: 0, second: 0 });
  assert.deepEqual(toDateParts(leapFeb), {
    year: 2028,
    month: 2,
    day: 29,
    hour: 0,
    minute: 0,
    second: 0,
  });
});

test('快捷时长预设正确计算 1 个月、3 个月及跨年与月底日期，并兼容未来开始时间', async () => {
  const {
    COUPON_VALIDITY_PRESETS,
    applyValidityPreset,
    detectActivePreset,
    toDateParts,
  } = await loadAdminModule('coupon-validity.js');

  const preset1m = COUPON_VALIDITY_PRESETS.find(item => item.id === '1month');
  const preset3m = COUPON_VALIDITY_PRESETS.find(item => item.id === '3months');
  const preset1y = COUPON_VALIDITY_PRESETS.find(item => item.id === '1year');

  // 场景 1：编辑已过期优惠券（或无效开始时间），点击 1 个月/3 个月应从当前时间起算
  const now = new Date(2026, 0, 31, 15, 20, 10); // 2026-01-31 15:20:10
  const expiredStart = Math.floor(new Date(2025, 8, 1, 10, 0, 0).getTime() / 1000);
  const oneMonth = applyValidityPreset(preset1m, expiredStart, now);
  assert.deepEqual(toDateParts(oneMonth.started_at), {
    year: 2026,
    month: 1,
    day: 31,
    hour: 15,
    minute: 20,
    second: 10,
  });
  // 1 月 31 日 + 1 个月 = 2 月 28 日
  assert.deepEqual(toDateParts(oneMonth.ended_at), {
    year: 2026,
    month: 2,
    day: 28,
    hour: 15,
    minute: 20,
    second: 10,
  });
  assert.equal(detectActivePreset(oneMonth.started_at, oneMonth.ended_at), '1month');

  // 场景 2：已设定未来开始时间（定时活动），点击 3 个月应保留开始时间并向后顺延 3 个月
  const futureStart = Math.floor(new Date(2026, 11, 20, 0, 0, 0).getTime() / 1000); // 2026-12-20 00:00:00
  const threeMonths = applyValidityPreset(preset3m, futureStart, now);
  assert.equal(threeMonths.started_at, futureStart);
  assert.deepEqual(toDateParts(threeMonths.ended_at), {
    year: 2027,
    month: 3,
    day: 20,
    hour: 0,
    minute: 0,
    second: 0,
  });
  assert.equal(detectActivePreset(threeMonths.started_at, threeMonths.ended_at), '3months');

  // 场景 3：1 年预设
  const oneYear = applyValidityPreset(preset1y, NaN, new Date(2026, 11, 10, 22, 30, 0));
  assert.deepEqual(toDateParts(oneYear.ended_at), {
    year: 2027,
    month: 12,
    day: 10,
    hour: 22,
    minute: 30,
    second: 0,
  });
  assert.equal(detectActivePreset(oneYear.started_at, oneYear.ended_at), '1year');
});

test('CouponValidityField 渲染外露快捷按钮、年/月/日下拉选择与非法时间区间提示', async () => {
  const { CouponValidityField, toDateParts } = await loadAdminModule('coupon-validity.js');
  const React = createMockReact();
  let values = {
    started_at: Math.floor(new Date(2026, 8, 1, 10, 27, 31).getTime() / 1000),
    ended_at: NaN,
  };
  const form = {
    watch: key => values[key],
    getValues: key => values[key],
    setValue: (key, value) => {
      values = { ...values, [key]: value };
    },
    formState: { errors: {} },
  };
  const passthrough = ({ children }) => children;

  const renderTree = () =>
    CouponValidityField({
      React,
      form,
      t: key => key,
      language: 'zh-CN',
      FormItem: 'div',
      FormLabel: 'label',
      Popover: passthrough,
      PopoverTrigger: passthrough,
      PopoverContent: 'div',
      Button: 'button',
      CalendarIcon: 'span',
      ChevronLeftIcon: 'span',
      ChevronRightIcon: 'span',
    });

  // 初始 ended_at 为 NaN 时，界面不能显示 Invalid Date
  const initialElements = collectElements(renderTree());
  const textContent = JSON.stringify(initialElements);
  assert.doesNotMatch(textContent, /Invalid Date/);

  // 外露快捷按钮可直接点击 3 个月
  const preset3mBtn = initialElements.find(node => node.props?.['data-coupon-preset'] === '3months');
  assert.ok(preset3mBtn, '应直接提供 3 个月快捷按钮');
  preset3mBtn.props.onClick();
  assert.ok(Number.isFinite(values.started_at) && Number.isFinite(values.ended_at));
  assert.ok(values.ended_at > values.started_at);

  // 通过年/月/日下拉框可以直接修改结束日期
  const afterPresetElements = collectElements(renderTree());
  const endYearSelect = afterPresetElements.find(node => node.props?.['data-coupon-date-part'] === 'ended_at-year');
  const endMonthSelect = afterPresetElements.find(node => node.props?.['data-coupon-date-part'] === 'ended_at-month');
  const endDaySelect = afterPresetElements.find(node => node.props?.['data-coupon-date-part'] === 'ended_at-day');
  assert.ok(endYearSelect && endMonthSelect && endDaySelect, '应提供结束时间的年/月/日下拉框');

  endYearSelect.props.onChange({ target: { value: '2028' } });
  assert.equal(toDateParts(values.ended_at).year, 2028);

  const afterYearElements = collectElements(renderTree());
  afterYearElements
    .find(node => node.props?.['data-coupon-date-part'] === 'ended_at-month')
    .props.onChange({ target: { value: '6' } });
  assert.equal(toDateParts(values.ended_at).month, 6);

  const afterMonthElements = collectElements(renderTree());
  afterMonthElements
    .find(node => node.props?.['data-coupon-date-part'] === 'ended_at-day')
    .props.onChange({ target: { value: '18' } });
  assert.equal(toDateParts(values.ended_at).day, 18);

  // 结束时间早于开始时间时应渲染错误提示
  values.ended_at = values.started_at - 60;
  const invalidElements = collectElements(renderTree());
  const alertNode = invalidElements.find(node => node.props?.role === 'alert');
  assert.ok(alertNode, '结束时间早于开始时间时应显示错误提示');
});

test('管理端入口 index.js 已接入 CouponValidityField 且韩文 locale 包含 timeRange', () => {
  const indexJs = fs.readFileSync(path.join(__dirname, '../public/assets/admin/assets/index.js'), 'utf8');
  assert.match(indexJs, /from"\.\/coupon-validity\.js\?v=admin-[a-f0-9]{20}"/);
  assert.ok(indexJs.includes('ENCouponValidityField'));
  const koLocale = fs.readFileSync(path.join(__dirname, '../public/assets/admin/locales/ko-KR.js'), 'utf8');
  assert.ok(koLocale.includes('"1month"'));
  assert.ok(koLocale.includes('"3months"'));
});
