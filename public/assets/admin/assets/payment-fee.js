// 支付方式手续费 / 支付优惠双向设置组件（正数=加收手续费，负数=支付优惠）

const COPY = {
  zh: {
    charge: '加收',
    discount: '优惠',
    percentLabel: '百分比手续费 / 优惠 (%)',
    percentHint: '正数加收，负数优惠（范围 -100 ~ 100）',
    fixedLabel: '固定手续费 / 优惠 (分)',
    fixedHint: '单位：分，100 = ¥1.00，负数表示立减',
    samplePrefix: '试算（¥100.00 订单）：',
    sampleDiscount: (diff, payable) => `支付优惠 -¥${diff}，实付 ¥${payable}`,
    sampleFee: (diff, payable) => `支付手续费 +¥${diff}，实付 ¥${payable}`,
    sampleNone: payable => `无手续费/优惠，实付 ¥${payable}`,
    badgeDiscountPercent: value => `优惠 ${value}%`,
    badgeFeePercent: value => `手续费 ${value}%`,
    badgeDiscountFixed: value => `立减 ¥${value}`,
    badgeFeeFixed: value => `固定 +¥${value}`,
    invalidPercent: '百分比范围须在 -100 到 100 之间',
    invalidFixed: '固定金额须为整数（单位：分）',
  },
  en: {
    charge: 'Fee',
    discount: 'Discount',
    percentLabel: 'Percentage Fee / Discount (%)',
    percentHint: 'Positive = fee, negative = discount (-100 to 100)',
    fixedLabel: 'Fixed Fee / Discount (cents)',
    fixedHint: 'Unit: cents (100 = ¥1.00), negative = discount',
    samplePrefix: 'Preview (¥100.00 order): ',
    sampleDiscount: (diff, payable) => `Payment discount -¥${diff}, payable ¥${payable}`,
    sampleFee: (diff, payable) => `Payment fee +¥${diff}, payable ¥${payable}`,
    sampleNone: payable => `No fee or discount, payable ¥${payable}`,
    badgeDiscountPercent: value => `${value}% off`,
    badgeFeePercent: value => `+${value}% fee`,
    badgeDiscountFixed: value => `-¥${value}`,
    badgeFeeFixed: value => `+¥${value}`,
    invalidPercent: 'Percentage must be between -100 and 100',
    invalidFixed: 'Fixed amount must be an integer (cents)',
  },
  ko: {
    charge: '수수료',
    discount: '할인',
    percentLabel: '비율 수수료 / 할인 (%)',
    percentHint: '양수=수수료, 음수=할인 (-100 ~ 100)',
    fixedLabel: '고정 수수료 / 할인 (센트)',
    fixedHint: '단위: 100 = ¥1.00, 음수=할인',
    samplePrefix: '예시 (¥100.00 주문): ',
    sampleDiscount: (diff, payable) => `결제 할인 -¥${diff}, 실결제 ¥${payable}`,
    sampleFee: (diff, payable) => `결제 수수료 +¥${diff}, 실결제 ¥${payable}`,
    sampleNone: payable => `수수료/할인 없음, 실결제 ¥${payable}`,
    badgeDiscountPercent: value => `${value}% 할인`,
    badgeFeePercent: value => `수수료 ${value}%`,
    badgeDiscountFixed: value => `¥${value} 할인`,
    badgeFeeFixed: value => `+¥${value}`,
    invalidPercent: '비율은 -100에서 100 사이여야 합니다',
    invalidFixed: '고정 금액은 정수여야 합니다',
  },
};

function getCopy(language) {
  const code = String(language || 'zh-CN').toLowerCase();
  if (code.startsWith('en')) return COPY.en;
  if (code.startsWith('ko')) return COPY.ko;
  return COPY.zh;
}

function formatCompactNumber(value) {
  const num = Number(value);
  if (!Number.isFinite(num)) return '0';
  return Number(num.toFixed(2)).toString();
}

function formatYuan(cents) {
  return (Number(cents || 0) / 100).toFixed(2);
}

/** 与后端 OrderService::calculatePaymentAdjustment 保持一致的调整额与实付计算（单位：分） */
export function calculatePaymentAdjustment(orderAmount, percent, fixed) {
  const base = Math.trunc(Number(orderAmount || 0));
  if (base <= 0) return { handlingAmount: 0, payableAmount: Math.max(0, base) };
  const p = Number(percent || 0);
  const f = Number(fixed || 0);
  if ((!Number.isFinite(p) || p === 0) && (!Number.isFinite(f) || f === 0)) {
    return { handlingAmount: 0, payableAmount: base };
  }
  const raw = Math.round((base * ((Number.isFinite(p) ? p : 0) / 100)) + (Number.isFinite(f) ? f : 0));
  const payableAmount = Math.max(1, base + raw);
  return {
    handlingAmount: payableAmount - base,
    payableAmount,
  };
}

/** 格式化支付方式在列表/结账页展示的费率或优惠徽章信息 */
export function formatPaymentFeeBadge(payment, language = 'zh-CN') {
  if (!payment) return null;
  const copy = getCopy(language);
  const percent = Number(payment.handling_fee_percent || 0);
  const fixed = Number(payment.handling_fee_fixed || 0);
  const parts = [];
  if (Number.isFinite(percent) && percent !== 0) {
    const absText = formatCompactNumber(Math.abs(percent));
    parts.push(percent < 0 ? copy.badgeDiscountPercent(absText) : copy.badgeFeePercent(absText));
  }
  if (Number.isFinite(fixed) && fixed !== 0) {
    const absYuan = formatCompactNumber(Math.abs(fixed) / 100);
    parts.push(fixed < 0 ? copy.badgeDiscountFixed(absYuan) : copy.badgeFeeFixed(absYuan));
  }
  if (parts.length === 0) return null;
  const sample = calculatePaymentAdjustment(10000, percent, fixed);
  return {
    text: parts.join(' / '),
    tone: sample.handlingAmount < 0 ? 'discount' : sample.handlingAmount > 0 ? 'fee' : 'neutral',
  };
}

/** 生成示例订单（默认 ¥100.00）的实时试算摘要 */
export function describeSampleOrder(percent, fixed, sampleAmount = 10000, language = 'zh-CN') {
  const copy = getCopy(language);
  const { handlingAmount, payableAmount } = calculatePaymentAdjustment(sampleAmount, percent, fixed);
  const payableText = formatYuan(payableAmount);
  if (handlingAmount < 0) {
    return {
      tone: 'discount',
      text: copy.samplePrefix + copy.sampleDiscount(formatYuan(Math.abs(handlingAmount)), payableText),
    };
  }
  if (handlingAmount > 0) {
    return {
      tone: 'fee',
      text: copy.samplePrefix + copy.sampleFee(formatYuan(handlingAmount), payableText),
    };
  }
  return {
    tone: 'neutral',
    text: copy.samplePrefix + copy.sampleNone(payableText),
  };
}

function normalizeDraftValue(raw, { mode, allowFloat }) {
  const trimmed = String(raw ?? '').trim();
  if (trimmed === '') return { draft: '', numeric: 0, mode };
  if (trimmed === '-' || trimmed === '+') {
    return { draft: trimmed, numeric: 0, mode: trimmed === '-' ? 'discount' : 'charge' };
  }
  const hasExplicitSign = trimmed.startsWith('-') || trimmed.startsWith('+');
  const parsed = allowFloat ? Number(trimmed) : parseInt(trimmed, 10);
  if (!Number.isFinite(parsed)) {
    return { draft: trimmed, numeric: null, mode };
  }
  if (hasExplicitSign) {
    const nextMode = trimmed.startsWith('-') ? 'discount' : 'charge';
    return { draft: trimmed, numeric: parsed, mode: nextMode };
  }
  // 用户在“优惠”模式下输入正数（如 5）自动转为负数（-5），输入 0 保持 0
  const signed = mode === 'discount' && parsed > 0 ? -parsed : parsed;
  return { draft: String(signed), numeric: signed, mode };
}

function FeeInputBlock({
  React: R,
  field,
  label,
  hint,
  placeholder,
  allowFloat,
  min,
  max,
  step,
  copy,
  FormItem,
  FormLabel,
  FormControl,
  FormMessage,
  Input,
  fieldName,
}) {
  const h = R.createElement;
  const numericValue = field.value === null || field.value === undefined || field.value === '' ? 0 : Number(field.value);
  const initialMode = Number.isFinite(numericValue) && numericValue < 0 ? 'discount' : 'charge';
  const [mode, setMode] = R.useState(initialMode);
  const [draft, setDraft] = R.useState(() => (field.value === null || field.value === undefined ? '0' : String(field.value)));

  // 当外部表单 reset（如切换编辑不同支付方式）时同步草稿与方向
  R.useEffect(() => {
    const val = field.value === null || field.value === undefined || field.value === '' ? 0 : Number(field.value);
    const syncedDraft = field.value === null || field.value === undefined ? '0' : String(field.value);
    if (Number(draft) !== val && draft !== '-' && draft !== '') {
      setDraft(syncedDraft);
    }
    if (Number.isFinite(val) && val < 0 && mode !== 'discount') setMode('discount');
    if (Number.isFinite(val) && val > 0 && mode !== 'charge') setMode('charge');
  }, [field.value]);

  const switchMode = nextMode => {
    setMode(nextMode);
    const current = Number(field.value || 0);
    if (Number.isFinite(current) && current !== 0) {
      const nextVal = nextMode === 'discount' ? -Math.abs(current) : Math.abs(current);
      setDraft(String(nextVal));
      field.onChange(nextVal);
    } else if (draft === '-' && nextMode === 'charge') {
      setDraft('0');
      field.onChange(0);
    }
  };

  const handleChange = event => {
    const raw = event.target.value;
    const result = normalizeDraftValue(raw, { mode, allowFloat });
    setDraft(result.draft);
    if (result.mode !== mode) setMode(result.mode);
    if (result.numeric !== null) {
      field.onChange(result.numeric);
    }
  };

  const handleBlur = event => {
    if (draft === '' || draft === '-' || draft === '+') {
      setDraft('0');
      field.onChange(0);
    }
    if (typeof field.onBlur === 'function') field.onBlur(event);
  };

  const modeBtnStyle = active => ({
    height: '24px',
    padding: '0 8px',
    fontSize: '12px',
    borderRadius: '5px',
    lineHeight: '22px',
    whiteSpace: 'nowrap',
    flexShrink: 0,
    border: '1px solid',
    borderColor: active ? (mode === 'discount' ? '#16a34a' : 'hsl(var(--primary))') : 'hsl(var(--input))',
    backgroundColor: active ? (mode === 'discount' ? '#16a34a' : 'hsl(var(--primary))') : 'transparent',
    color: active ? '#ffffff' : 'hsl(var(--muted-foreground))',
    cursor: 'pointer',
  });

  return h(
    FormItem,
    null,
    h(
      'div',
      { className: 'flex items-center justify-between', style: { gap: '8px', flexWrap: 'nowrap' } },
      h(FormLabel, { style: { fontSize: '13px', whiteSpace: 'nowrap' } }, label),
      h(
        'div',
        { className: 'flex items-center', style: { gap: '4px', flexShrink: 0 } },
        h(
          'button',
          {
            type: 'button',
            'data-payment-fee-mode': `${fieldName}-charge`,
            'aria-pressed': mode === 'charge' ? 'true' : 'false',
            onClick: () => switchMode('charge'),
            style: modeBtnStyle(mode === 'charge'),
          },
          copy.charge
        ),
        h(
          'button',
          {
            type: 'button',
            'data-payment-fee-mode': `${fieldName}-discount`,
            'aria-pressed': mode === 'discount' ? 'true' : 'false',
            onClick: () => switchMode('discount'),
            style: modeBtnStyle(mode === 'discount'),
          },
          copy.discount
        )
      )
    ),
    h(
      FormControl,
      null,
      h(Input, {
        type: 'number',
        inputMode: allowFloat ? 'decimal' : 'numeric',
        min,
        max,
        step,
        name: field.name,
        ref: field.ref,
        'data-payment-fee-input': fieldName,
        value: draft,
        onChange: handleChange,
        onBlur: handleBlur,
        placeholder,
      })
    ),
    h('p', { className: 'text-xs text-muted-foreground' }, hint),
    h(FormMessage, null)
  );
}

export function PaymentFeeFields({
  React: R,
  form,
  t,
  language,
  FormField,
  FormItem,
  FormLabel,
  FormControl,
  FormMessage,
  Input,
}) {
  const h = R.createElement;
  const copy = getCopy(language);
  const percent = form.watch('handling_fee_percent');
  const fixed = form.watch('handling_fee_fixed');
  const preview = describeSampleOrder(percent, fixed, 10000, language);

  const previewStyle =
    preview.tone === 'discount'
      ? {
          padding: '8px 10px',
          borderRadius: '6px',
          fontSize: '12px',
          border: '1px solid rgba(22, 163, 74, 0.35)',
          backgroundColor: 'rgba(22, 163, 74, 0.08)',
          color: '#15803d',
        }
      : preview.tone === 'fee'
        ? {
            padding: '8px 10px',
            borderRadius: '6px',
            fontSize: '12px',
            border: '1px solid rgba(217, 119, 6, 0.35)',
            backgroundColor: 'rgba(217, 119, 6, 0.08)',
            color: '#b45309',
          }
        : {
            padding: '8px 10px',
            borderRadius: '6px',
            fontSize: '12px',
            border: '1px solid hsl(var(--border))',
            backgroundColor: 'hsl(var(--muted) / 0.4)',
            color: 'hsl(var(--muted-foreground))',
          };

  return h(
    'div',
    { style: { display: 'flex', flexDirection: 'column', gap: '10px' } },
    h(
      'div',
      { className: 'grid grid-cols-2 gap-4' },
      h(FormField, {
        control: form.control,
        name: 'handling_fee_percent',
        render: ({ field }) =>
          h(FeeInputBlock, {
            React: R,
            field,
            fieldName: 'handling_fee_percent',
            label: t('form.fields.handling_fee_percent.label') || copy.percentLabel,
            hint: copy.percentHint,
            placeholder: t('form.fields.handling_fee_percent.placeholder') || '-100 ~ 100',
            allowFloat: true,
            min: -100,
            max: 100,
            step: '0.01',
            copy,
            FormItem,
            FormLabel,
            FormControl,
            FormMessage,
            Input,
          }),
      }),
      h(FormField, {
        control: form.control,
        name: 'handling_fee_fixed',
        render: ({ field }) =>
          h(FeeInputBlock, {
            React: R,
            field,
            fieldName: 'handling_fee_fixed',
            label: t('form.fields.handling_fee_fixed.label') || copy.fixedLabel,
            hint: copy.fixedHint,
            placeholder: t('form.fields.handling_fee_fixed.placeholder') || '0',
            allowFloat: false,
            step: '1',
            copy,
            FormItem,
            FormLabel,
            FormControl,
            FormMessage,
            Input,
          }),
      })
    ),
    h(
      'div',
      {
        'data-payment-fee-preview': preview.tone,
        style: previewStyle,
      },
      preview.text
    )
  );
}

export function PaymentFeeBadge({ React: R, payment, language }) {
  const h = R.createElement;
  const badge = formatPaymentFeeBadge(payment, language);
  if (!badge) return null;
  const style =
    badge.tone === 'discount'
      ? {
          display: 'inline-flex',
          alignItems: 'center',
          padding: '1px 7px',
          borderRadius: '9999px',
          fontSize: '11px',
          fontWeight: 500,
          backgroundColor: 'rgba(22, 163, 74, 0.12)',
          color: '#15803d',
          border: '1px solid rgba(22, 163, 74, 0.28)',
          whiteSpace: 'nowrap',
        }
      : {
          display: 'inline-flex',
          alignItems: 'center',
          padding: '1px 7px',
          borderRadius: '9999px',
          fontSize: '11px',
          fontWeight: 500,
          backgroundColor: 'rgba(217, 119, 6, 0.12)',
          color: '#b45309',
          border: '1px solid rgba(217, 119, 6, 0.25)',
          whiteSpace: 'nowrap',
        };
  return h('span', { 'data-payment-fee-badge': badge.tone, style }, badge.text);
}
