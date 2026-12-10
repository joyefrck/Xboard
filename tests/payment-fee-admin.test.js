const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const loadAdminModule = require('./admin-module-loader.cjs');
const wallet = require('../theme/ElephantRoute/assets/elephant-route-wallet.js');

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

test('payment-fee 计算与保底规则与后端和用户端钱包一致', async () => {
  const { calculatePaymentAdjustment, describeSampleOrder, formatPaymentFeeBadge } = await loadAdminModule('payment-fee.js');

  assert.deepEqual(calculatePaymentAdjustment(10000, -5, 0), { handlingAmount: -500, payableAmount: 9500 });
  assert.deepEqual(calculatePaymentAdjustment(10000, 4, 0), { handlingAmount: 400, payableAmount: 10400 });
  assert.deepEqual(calculatePaymentAdjustment(10000, -5, -200), { handlingAmount: -700, payableAmount: 9300 });
  assert.deepEqual(calculatePaymentAdjustment(300, 0, -500), { handlingAmount: -299, payableAmount: 1 });
  assert.deepEqual(calculatePaymentAdjustment(10000, -100, 0), { handlingAmount: -9999, payableAmount: 1 });

  // 与用户端钱包 fee() 口径完全一致
  assert.equal(wallet.fee(10000, { handling_fee_percent: -5, handling_fee_fixed: 0 }), -500);
  assert.equal(wallet.fee(300, { handling_fee_percent: 0, handling_fee_fixed: -500 }), -299);
  assert.equal(wallet.discountBadge({ handling_fee_percent: -5, handling_fee_fixed: 0 }), '优惠 5%');
  assert.equal(wallet.discountBadge({ handling_fee_percent: 0, handling_fee_fixed: -500 }), '立减 ¥5');
  assert.equal(wallet.discountBadge({ handling_fee_percent: 4, handling_fee_fixed: 0 }), '');
  assert.deepEqual(wallet.feeBadge({ handling_fee_percent: 4, handling_fee_fixed: 0 }), { text: '手续费 4%', tone: 'fee' });
  assert.deepEqual(wallet.feeBadge({ handling_fee_percent: 5, handling_fee_fixed: 0 }), { text: '手续费 5%', tone: 'fee' });
  assert.deepEqual(wallet.feeBadge({ handling_fee_percent: 0, handling_fee_fixed: 200 }), { text: '手续费 +¥2', tone: 'fee' });
  assert.deepEqual(wallet.feeBadge({ handling_fee_percent: -5, handling_fee_fixed: 0 }), { text: '优惠 5%', tone: 'discount' });
  assert.equal(wallet.feeBadge({ handling_fee_percent: 0, handling_fee_fixed: 0 }), null);

  const discountPreview = describeSampleOrder(-5, 0, 10000, 'zh-CN');
  assert.equal(discountPreview.tone, 'discount');
  assert.match(discountPreview.text, /支付优惠 -¥5\.00/);
  assert.match(discountPreview.text, /实付 ¥95\.00/);

  const feePreview = describeSampleOrder(4, 0, 10000, 'zh-CN');
  assert.equal(feePreview.tone, 'fee');
  assert.match(feePreview.text, /支付手续费 \+¥4\.00/);

  assert.deepEqual(formatPaymentFeeBadge({ handling_fee_percent: -5, handling_fee_fixed: 0 }, 'zh-CN'), {
    text: '优惠 5%',
    tone: 'discount',
  });
  assert.deepEqual(formatPaymentFeeBadge({ handling_fee_percent: 4, handling_fee_fixed: 0 }, 'zh-CN'), {
    text: '手续费 4%',
    tone: 'fee',
  });
});

test('PaymentFeeFields 支持切换优惠模式并自动输出负数与绿色试算预览', async () => {
  const { PaymentFeeFields } = await loadAdminModule('payment-fee.js');
  let values = { handling_fee_percent: 0, handling_fee_fixed: 0 };
  const states = [];
  let cursor = 0;
  const React = {
    createElement: (type, props, ...children) => ({
      type,
      props: props || {},
      children: children.flat(Infinity),
    }),
    useState: initial => {
      const idx = cursor++;
      if (!(idx in states)) states[idx] = typeof initial === 'function' ? initial() : initial;
      return [states[idx], next => { states[idx] = typeof next === 'function' ? next(states[idx]) : next; }];
    },
    useEffect: () => {},
  };
  const form = {
    control: {},
    watch: key => values[key],
    setValue: (key, value) => { values[key] = value; },
  };
  const FormField = ({ name, render }) => render({
    field: {
      name,
      value: values[name],
      onChange: next => { values[name] = next; },
      onBlur: () => {},
    },
  });
  const render = () => {
    cursor = 0;
    return collectElements(PaymentFeeFields({
      React,
      form,
      t: key => key,
      language: 'zh-CN',
      FormField,
      FormItem: 'div',
      FormLabel: 'label',
      FormControl: 'div',
      FormMessage: 'span',
      Input: 'input',
    }));
  };

  let nodes = render();
  const discountModeBtn = nodes.find(n => n.props?.['data-payment-fee-mode'] === 'handling_fee_percent-discount');
  assert.ok(discountModeBtn, '百分比字段应提供优惠模式切换按钮');
  discountModeBtn.props.onClick();

  nodes = render();
  const percentInput = nodes.find(n => n.props?.['data-payment-fee-input'] === 'handling_fee_percent');
  percentInput.props.onChange({ target: { value: '5' } });
  assert.equal(values.handling_fee_percent, -5, '优惠模式下输入 5 自动保存为 -5');

  nodes = render();
  const preview = nodes.find(n => n.props?.['data-payment-fee-preview']);
  assert.equal(preview.props['data-payment-fee-preview'], 'discount');
  assert.match(preview.children.join(''), /实付 ¥95\.00/);
});

test('管理端 index.js、order-refund.js 与用户端主题已正确接入负手续费优惠', () => {
  const indexJs = fs.readFileSync(path.join(__dirname, '../public/assets/admin/assets/index.js'), 'utf8');
  assert.match(indexJs, /from"\.\/payment-fee\.js\?v=admin-[a-f0-9]{20}"/);
  assert.ok(indexJs.includes('handling_fee_percent:ce.number().min(-100).max(100)'));
  assert.ok(indexJs.includes('ENPaymentFeeFields'));
  assert.ok(indexJs.includes('ENPaymentFeeBadge'));

  const refundJs = fs.readFileSync(path.join(__dirname, '../public/assets/admin/assets/order-refund.js'), 'utf8');
  assert.ok(refundJs.includes('本订单支付优惠（已扣减）'));

  const erUmi = fs.readFileSync(path.join(__dirname, '../theme/ElephantRoute/assets/umi.js'), 'utf8');
  assert.ok(erUmi.includes('支付优惠'));
  assert.ok(erUmi.includes('er-payment-discount-badge'));
});
