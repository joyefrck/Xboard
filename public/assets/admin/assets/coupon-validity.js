// 优惠券有效期选择组件：支持外露快捷时长、独立开始/结束时间与年/月/日/时分秒精准选择

export const COUPON_VALIDITY_PRESETS = [
  { id: '1week', key: 'form.timeRange.presets.1week', days: 7 },
  { id: '2weeks', key: 'form.timeRange.presets.2weeks', days: 14 },
  { id: '1month', key: 'form.timeRange.presets.1month', months: 1 },
  { id: '3months', key: 'form.timeRange.presets.3months', months: 3 },
  { id: '6months', key: 'form.timeRange.presets.6months', months: 6 },
  { id: '1year', key: 'form.timeRange.presets.1year', years: 1 },
];

const MINUTE_SECONDS = 60;
const DAY_SECONDS = 24 * 60 * 60;
const PRESET_TOLERANCE_SECONDS = 90;

const LOCALE_COPY = {
  zh: {
    weekdays: ['日', '一', '二', '三', '四', '五', '六'],
    yearSuffix: '年',
    monthSuffix: '月',
    daySuffix: '日',
    yearLabel: '年份',
    monthLabel: '月份',
    dayLabel: '日期',
    timeLabel: '时间',
    now: '此刻',
    startOfDay: '00:00:00',
    endOfDay: '23:59:59',
    done: '确定',
    prevMonth: '上个月',
    nextMonth: '下个月',
    placeholder: '请选择日期时间',
    durationDays: days => `${days}天`,
    durationHours: hours => `${hours}小时`,
    durationMinutes: minutes => `${minutes}分钟`,
    invalidRange: '结束时间必须晚于开始时间',
  },
  en: {
    weekdays: ['Su', 'Mo', 'Tu', 'We', 'Th', 'Fr', 'Sa'],
    yearSuffix: '',
    monthSuffix: '',
    daySuffix: '',
    yearLabel: 'Year',
    monthLabel: 'Month',
    dayLabel: 'Day',
    timeLabel: 'Time',
    now: 'Now',
    startOfDay: '00:00:00',
    endOfDay: '23:59:59',
    done: 'Done',
    prevMonth: 'Previous month',
    nextMonth: 'Next month',
    placeholder: 'Select date & time',
    durationDays: days => `${days}d`,
    durationHours: hours => `${hours}h`,
    durationMinutes: minutes => `${minutes}m`,
    invalidRange: 'End time must be later than start time',
  },
  ko: {
    weekdays: ['일', '월', '화', '수', '목', '금', '토'],
    yearSuffix: '년',
    monthSuffix: '월',
    daySuffix: '일',
    yearLabel: '연도',
    monthLabel: '월',
    dayLabel: '일',
    timeLabel: '시간',
    now: '현재',
    startOfDay: '00:00:00',
    endOfDay: '23:59:59',
    done: '확인',
    prevMonth: '이전 달',
    nextMonth: '다음 달',
    placeholder: '날짜 및 시간 선택',
    durationDays: days => `${days}일`,
    durationHours: hours => `${hours}시간`,
    durationMinutes: minutes => `${minutes}분`,
    invalidRange: '종료 시간은 시작 시간보다 늦어야 합니다',
  },
};

function pad2(value) {
  return String(value).padStart(2, '0');
}

function getLocaleCopy(language) {
  const code = String(language || 'zh-CN').toLowerCase();
  if (code.startsWith('en')) return LOCALE_COPY.en;
  if (code.startsWith('ko')) return LOCALE_COPY.ko;
  return LOCALE_COPY.zh;
}

/** 校验并规范化为合法 Unix 秒级时间戳 */
export function toValidUnixSeconds(value) {
  if (value === null || value === undefined || value === '') return null;
  const numeric = typeof value === 'string' ? Number(value.trim()) : Number(value);
  if (!Number.isFinite(numeric) || numeric <= 0) return null;
  // 兼容毫秒级时间戳
  const seconds = numeric > 1e12 ? Math.floor(numeric / 1000) : Math.floor(numeric);
  const date = new Date(seconds * 1000);
  return Number.isNaN(date.getTime()) ? null : seconds;
}

/** 获取指定年月的总天数（month 为 1-12） */
export function getDaysInMonth(year, month) {
  return new Date(year, month, 0).getDate();
}

/** 拆解时间戳为本地年/月/日/时/分/秒 */
export function toDateParts(seconds, fallbackDate = new Date()) {
  const valid = toValidUnixSeconds(seconds);
  const date = valid !== null ? new Date(valid * 1000) : new Date(fallbackDate.getTime());
  return {
    year: date.getFullYear(),
    month: date.getMonth() + 1,
    day: date.getDate(),
    hour: date.getHours(),
    minute: date.getMinutes(),
    second: date.getSeconds(),
  };
}

/** 从年/月/日/时/分/秒组装 Unix 秒级时间戳，自动钳制当月最大天数防止日期溢出 */
export function fromDateParts(parts) {
  const year = Math.trunc(Number(parts.year));
  const month = Math.min(12, Math.max(1, Math.trunc(Number(parts.month))));
  const maxDay = getDaysInMonth(year, month);
  const day = Math.min(maxDay, Math.max(1, Math.trunc(Number(parts.day))));
  const hour = Math.min(23, Math.max(0, Math.trunc(Number(parts.hour ?? 0))));
  const minute = Math.min(59, Math.max(0, Math.trunc(Number(parts.minute ?? 0))));
  const second = Math.min(59, Math.max(0, Math.trunc(Number(parts.second ?? 0))));
  const date = new Date(year, month - 1, day, hour, minute, second, 0);
  return Math.floor(date.getTime() / 1000);
}

/** 安全格式化时间戳，避免显示 Invalid Date */
export function formatUnixDisplay(seconds, placeholder = '') {
  const valid = toValidUnixSeconds(seconds);
  if (valid === null) return placeholder;
  const p = toDateParts(valid);
  return `${p.year}-${pad2(p.month)}-${pad2(p.day)} ${pad2(p.hour)}:${pad2(p.minute)}:${pad2(p.second)}`;
}

/** 按自然月/自然年/天数偏移时间，正确处理月底日期（如 1月31日 + 1个月 -> 2月28/29日） */
export function addCalendarDuration(baseDate, preset) {
  const source = new Date(baseDate.getTime());
  if (preset.days) {
    return new Date(source.getTime() + preset.days * DAY_SECONDS * 1000);
  }
  const addMonths = (preset.years || 0) * 12 + (preset.months || 0);
  const targetTotalMonths = source.getFullYear() * 12 + source.getMonth() + addMonths;
  const targetYear = Math.floor(targetTotalMonths / 12);
  const targetMonthIndex = ((targetTotalMonths % 12) + 12) % 12;
  const maxDay = getDaysInMonth(targetYear, targetMonthIndex + 1);
  const clampedDay = Math.min(source.getDate(), maxDay);
  return new Date(
    targetYear,
    targetMonthIndex,
    clampedDay,
    source.getHours(),
    source.getMinutes(),
    source.getSeconds(),
    0
  );
}

/** 生成新建优惠券的默认有效期（当前时间至 7 天后） */
export function createDefaultCouponRange(now = new Date()) {
  const start = Math.floor(now.getTime() / 1000);
  return {
    started_at: start,
    ended_at: start + 7 * DAY_SECONDS,
  };
}

/** 应用快捷时长预设：若开始时间晚于当前时间则保留该开始时间，否则从当前时间起算 */
export function applyValidityPreset(preset, currentStartedAt, now = new Date()) {
  const nowSeconds = Math.floor(now.getTime() / 1000);
  const validStart = toValidUnixSeconds(currentStartedAt);
  const useExistingStart = validStart !== null && validStart > nowSeconds + MINUTE_SECONDS;
  const baseDate = useExistingStart ? new Date(validStart * 1000) : new Date(nowSeconds * 1000);
  const endDate = addCalendarDuration(baseDate, preset);
  return {
    started_at: Math.floor(baseDate.getTime() / 1000),
    ended_at: Math.floor(endDate.getTime() / 1000),
  };
}

/** 检测当前起止时间是否匹配某个快捷时长预设 */
export function detectActivePreset(startedAt, endedAt) {
  const start = toValidUnixSeconds(startedAt);
  const end = toValidUnixSeconds(endedAt);
  if (start === null || end === null || end <= start) return null;
  const baseDate = new Date(start * 1000);
  for (const preset of COUPON_VALIDITY_PRESETS) {
    const expectedEnd = Math.floor(addCalendarDuration(baseDate, preset).getTime() / 1000);
    if (Math.abs(end - expectedEnd) <= PRESET_TOLERANCE_SECONDS) {
      return preset.id;
    }
  }
  return null;
}

/** 构建单月日历网格（包含前后补齐日期，固定 6 周或 5 周整行） */
export function buildMonthGrid(year, month) {
  const firstDayOfWeek = new Date(year, month - 1, 1).getDay();
  const daysInCurrent = getDaysInMonth(year, month);
  const prevYear = month === 1 ? year - 1 : year;
  const prevMonth = month === 1 ? 12 : month - 1;
  const daysInPrev = getDaysInMonth(prevYear, prevMonth);
  const nextYear = month === 12 ? year + 1 : year;
  const nextMonth = month === 12 ? 1 : month + 1;

  const cells = [];
  for (let i = firstDayOfWeek - 1; i >= 0; i -= 1) {
    cells.push({ year: prevYear, month: prevMonth, day: daysInPrev - i, outside: true });
  }
  for (let day = 1; day <= daysInCurrent; day += 1) {
    cells.push({ year, month, day, outside: false });
  }
  const trailingCount = (7 - (cells.length % 7)) % 7;
  for (let day = 1; day <= trailingCount; day += 1) {
    cells.push({ year: nextYear, month: nextMonth, day, outside: true });
  }
  return cells;
}

function toDayStamp(year, month, day) {
  return year * 10000 + month * 100 + day;
}

function getYearRange(selectedYear, todayYear) {
  const minYear = Math.min(todayYear - 5, selectedYear - 2);
  const maxYear = Math.max(todayYear + 10, selectedYear + 2);
  const years = [];
  for (let y = minYear; y <= maxYear; y += 1) years.push(y);
  return years;
}

function formatDurationSummary(startedAt, endedAt, copy) {
  const start = toValidUnixSeconds(startedAt);
  const end = toValidUnixSeconds(endedAt);
  if (start === null || end === null || end <= start) return null;
  const diff = end - start;
  if (diff >= DAY_SECONDS) {
    return copy.durationDays(Math.round(diff / DAY_SECONDS));
  }
  if (diff >= 3600) {
    return copy.durationHours(Math.round(diff / 3600));
  }
  return copy.durationMinutes(Math.max(1, Math.round(diff / 60)));
}

function formatMonthOption(month, language, copy) {
  const code = String(language || 'zh-CN').toLowerCase();
  if (code.startsWith('en')) {
    return ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'][month - 1];
  }
  return `${month}${copy.monthSuffix}`;
}

function SingleDateTimePicker({
  React: R,
  fieldName,
  label,
  value,
  rangeStart,
  rangeEnd,
  isEndField,
  onChange,
  language,
  copy,
  Popover,
  PopoverTrigger,
  PopoverContent,
  Button,
  CalendarIcon,
  ChevronLeftIcon,
  ChevronRightIcon,
}) {
  const h = R.createElement;
  const [open, setOpen] = R.useState(false);
  const validSeconds = toValidUnixSeconds(value);
  const nowRef = new Date();
  const fallbackDate = isEndField
    ? new Date((toValidUnixSeconds(rangeStart) || Math.floor(nowRef.getTime() / 1000)) * 1000 + 7 * DAY_SECONDS * 1000)
    : nowRef;
  const parts = toDateParts(validSeconds, fallbackDate);

  const [viewYear, setViewYear] = R.useState(parts.year);
  const [viewMonth, setViewMonth] = R.useState(parts.month);

  // 打开弹层或外部（如点击快捷时长）修改值时同步当前浏览年月
  R.useEffect(() => {
    if (validSeconds !== null) {
      const next = toDateParts(validSeconds);
      setViewYear(next.year);
      setViewMonth(next.month);
    }
  }, [validSeconds, open]);

  const updateParts = patch => {
    const nextParts = { ...parts, ...patch };
    const nextSeconds = fromDateParts(nextParts);
    setViewYear(nextParts.year);
    setViewMonth(nextParts.month);
    onChange(nextSeconds);
  };

  const shiftMonth = delta => {
    const total = viewYear * 12 + (viewMonth - 1) + delta;
    setViewYear(Math.floor(total / 12));
    setViewMonth(((total % 12) + 12) % 12 + 1);
  };

  const today = new Date();
  const todayStamp = toDayStamp(today.getFullYear(), today.getMonth() + 1, today.getDate());
  const selectedStamp = validSeconds !== null ? toDayStamp(parts.year, parts.month, parts.day) : null;
  const validStart = toValidUnixSeconds(rangeStart);
  const validEnd = toValidUnixSeconds(rangeEnd);
  const startParts = validStart !== null ? toDateParts(validStart) : null;
  const endParts = validEnd !== null ? toDateParts(validEnd) : null;
  const startStamp = startParts ? toDayStamp(startParts.year, startParts.month, startParts.day) : null;
  const endStamp = endParts ? toDayStamp(endParts.year, endParts.month, endParts.day) : null;

  const years = getYearRange(parts.year, today.getFullYear());
  const daysInSelectedMonth = getDaysInMonth(parts.year, parts.month);
  const gridCells = buildMonthGrid(viewYear, viewMonth);

  const selectStyle = {
    height: '28px',
    padding: '0 6px',
    fontSize: '12px',
    lineHeight: '26px',
    borderRadius: '6px',
  };

  const selectClass = 'border border-input bg-background text-foreground focus:outline-none focus:ring-1 focus:ring-ring cursor-pointer';

  const triggerButton = h(
    Button,
    {
      type: 'button',
      variant: 'outline',
      'data-coupon-validity-trigger': fieldName,
      className: `w-full justify-start text-left font-normal ${validSeconds === null ? 'text-muted-foreground' : ''}`,
      style: { height: '34px', padding: '0 10px', fontSize: '13px' },
    },
    h(CalendarIcon, { className: 'mr-2 h-4 w-4 shrink-0 text-muted-foreground' }),
    h(
      'span',
      { className: 'truncate', style: { fontVariantNumeric: 'tabular-nums' } },
      formatUnixDisplay(validSeconds, copy.placeholder)
    )
  );

  // 头部：上一月 + 年/月/日下拉选择 + 下一月
  const headerBar = h(
    'div',
    {
      className: 'flex items-center justify-between border-b border-border',
      style: { padding: '8px 10px', gap: '4px' },
    },
    h(
      'button',
      {
        type: 'button',
        'aria-label': copy.prevMonth,
        onClick: () => shiftMonth(-1),
        className: 'inline-flex items-center justify-center rounded-md border border-input bg-background hover:bg-accent text-foreground transition-colors shrink-0',
        style: { width: '28px', height: '28px' },
      },
      ChevronLeftIcon ? h(ChevronLeftIcon, { className: 'h-4 w-4' }) : '‹'
    ),
    h(
      'div',
      { className: 'flex items-center flex-1 justify-center', style: { gap: '4px' } },
      h(
        'select',
        {
          'aria-label': `${label} ${copy.yearLabel}`,
          'data-coupon-date-part': `${fieldName}-year`,
          className: selectClass,
          style: { ...selectStyle, minWidth: '72px' },
          value: parts.year,
          onChange: event => updateParts({ year: Number(event.target.value) }),
        },
        years.map(year => h('option', { key: year, value: year }, `${year}${copy.yearSuffix}`))
      ),
      h(
        'select',
        {
          'aria-label': `${label} ${copy.monthLabel}`,
          'data-coupon-date-part': `${fieldName}-month`,
          className: selectClass,
          style: { ...selectStyle, minWidth: '58px' },
          value: parts.month,
          onChange: event => updateParts({ month: Number(event.target.value) }),
        },
        Array.from({ length: 12 }, (_, index) => index + 1).map(month =>
          h('option', { key: month, value: month }, formatMonthOption(month, language, copy))
        )
      ),
      h(
        'select',
        {
          'aria-label': `${label} ${copy.dayLabel}`,
          'data-coupon-date-part': `${fieldName}-day`,
          className: selectClass,
          style: { ...selectStyle, minWidth: '54px' },
          value: parts.day,
          onChange: event => updateParts({ day: Number(event.target.value) }),
        },
        Array.from({ length: daysInSelectedMonth }, (_, index) => index + 1).map(day =>
          h('option', { key: day, value: day }, `${day}${copy.daySuffix}`)
        )
      )
    ),
    h(
      'button',
      {
        type: 'button',
        'aria-label': copy.nextMonth,
        onClick: () => shiftMonth(1),
        className: 'inline-flex items-center justify-center rounded-md border border-input bg-background hover:bg-accent text-foreground transition-colors shrink-0',
        style: { width: '28px', height: '28px' },
      },
      ChevronRightIcon ? h(ChevronRightIcon, { className: 'h-4 w-4' }) : '›'
    )
  );

  // 中部：星期栏与单月日历网格
  const weekdayHeader = h(
    'div',
    {
      style: {
        display: 'grid',
        gridTemplateColumns: 'repeat(7, minmax(0, 1fr))',
        marginBottom: '4px',
      },
    },
    copy.weekdays.map((weekday, idx) =>
      h(
        'div',
        {
          key: idx,
          className: 'text-center text-xs text-muted-foreground font-normal select-none',
          style: { height: '24px', lineHeight: '24px' },
        },
        weekday
      )
    )
  );

  const dayGrid = h(
    'div',
    {
      style: {
        display: 'grid',
        gridTemplateColumns: 'repeat(7, minmax(0, 1fr))',
        gap: '2px',
      },
    },
    gridCells.map(cell => {
      const stamp = toDayStamp(cell.year, cell.month, cell.day);
      const isSelected = selectedStamp === stamp;
      const isOtherBoundary =
        !isSelected &&
        ((isEndField && startStamp === stamp) || (!isEndField && endStamp === stamp));
      const isInRange =
        startStamp !== null &&
        endStamp !== null &&
        startStamp <= endStamp &&
        stamp > startStamp &&
        stamp < endStamp;
      const isToday = stamp === todayStamp;

      let cellClass = 'inline-flex items-center justify-center rounded-md text-xs transition-colors select-none ';
      if (isSelected) {
        cellClass += 'bg-primary text-primary-foreground font-medium';
      } else if (isOtherBoundary) {
        cellClass += 'bg-accent text-accent-foreground border border-primary font-medium';
      } else if (isInRange) {
        cellClass += 'bg-accent text-accent-foreground hover:bg-primary hover:text-primary-foreground';
      } else if (cell.outside) {
        cellClass += 'text-muted-foreground opacity-50 hover:bg-accent';
      } else if (isToday) {
        cellClass += 'bg-muted text-foreground font-medium hover:bg-accent';
      } else {
        cellClass += 'text-foreground hover:bg-accent hover:text-accent-foreground';
      }

      return h(
        'button',
        {
          key: `${cell.year}-${cell.month}-${cell.day}`,
          type: 'button',
          'data-coupon-day': `${cell.year}-${pad2(cell.month)}-${pad2(cell.day)}`,
          onClick: () => updateParts({ year: cell.year, month: cell.month, day: cell.day }),
          className: cellClass,
          style: { height: '30px', width: '100%' },
        },
        cell.day
      );
    })
  );

  // 底部：时分秒微调 + 快捷时间与确定按钮
  const timeBar = h(
    'div',
    {
      className: 'border-t border-border',
      style: { padding: '8px 10px', display: 'flex', flexDirection: 'column', gap: '8px' },
    },
    h(
      'div',
      { className: 'flex items-center justify-between', style: { gap: '6px' } },
      h('span', { className: 'text-xs text-muted-foreground shrink-0' }, copy.timeLabel),
      h(
        'div',
        { className: 'flex items-center', style: { gap: '4px' } },
        h(
          'select',
          {
            'aria-label': `${label} HH`,
            'data-coupon-date-part': `${fieldName}-hour`,
            className: selectClass,
            style: { ...selectStyle, width: '50px' },
            value: parts.hour,
            onChange: event => updateParts({ hour: Number(event.target.value) }),
          },
          Array.from({ length: 24 }, (_, hour) => h('option', { key: hour, value: hour }, pad2(hour)))
        ),
        h('span', { className: 'text-xs text-muted-foreground' }, ':'),
        h(
          'select',
          {
            'aria-label': `${label} mm`,
            'data-coupon-date-part': `${fieldName}-minute`,
            className: selectClass,
            style: { ...selectStyle, width: '50px' },
            value: parts.minute,
            onChange: event => updateParts({ minute: Number(event.target.value) }),
          },
          Array.from({ length: 60 }, (_, minute) => h('option', { key: minute, value: minute }, pad2(minute)))
        ),
        h('span', { className: 'text-xs text-muted-foreground' }, ':'),
        h(
          'select',
          {
            'aria-label': `${label} ss`,
            'data-coupon-date-part': `${fieldName}-second`,
            className: selectClass,
            style: { ...selectStyle, width: '50px' },
            value: parts.second,
            onChange: event => updateParts({ second: Number(event.target.value) }),
          },
          Array.from({ length: 60 }, (_, second) => h('option', { key: second, value: second }, pad2(second)))
        )
      )
    ),
    h(
      'div',
      { className: 'flex items-center justify-between', style: { gap: '6px' } },
      h(
        'div',
        { className: 'flex items-center', style: { gap: '4px' } },
        h(
          'button',
          {
            type: 'button',
            onClick: () => {
              const now = new Date();
              const next = Math.floor(now.getTime() / 1000);
              setViewYear(now.getFullYear());
              setViewMonth(now.getMonth() + 1);
              onChange(next);
            },
            className: 'rounded-md border border-input bg-background px-2 text-xs text-muted-foreground hover:bg-accent hover:text-foreground transition-colors',
            style: { height: '26px' },
          },
          copy.now
        ),
        h(
          'button',
          {
            type: 'button',
            onClick: () =>
              updateParts(
                isEndField
                  ? { hour: 23, minute: 59, second: 59 }
                  : { hour: 0, minute: 0, second: 0 }
              ),
            className: 'rounded-md border border-input bg-background px-2 text-xs text-muted-foreground hover:bg-accent hover:text-foreground transition-colors',
            style: { height: '26px' },
          },
          isEndField ? copy.endOfDay : copy.startOfDay
        )
      ),
      h(
        Button,
        {
          type: 'button',
          size: 'sm',
          onClick: () => setOpen(false),
          style: { height: '26px', padding: '0 10px', fontSize: '12px' },
        },
        copy.done
      )
    )
  );

  return h(
    'div',
    { className: 'flex items-center', style: { gap: '8px' } },
    h(
      'span',
      {
        className: 'text-xs text-muted-foreground shrink-0',
        style: { width: '56px' },
      },
      label
    ),
    h(
      'div',
      { className: 'flex-1 min-w-0' },
      h(
        Popover,
        { open, onOpenChange: setOpen, modal: false },
        h(PopoverTrigger, { asChild: true }, triggerButton),
        h(
          PopoverContent,
          {
            className: 'p-0',
            align: 'start',
            sideOffset: 6,
            collisionPadding: 12,
            style: {
              width: '304px',
              maxWidth: 'calc(100vw - 24px)',
              maxHeight: 'calc(var(--radix-popover-content-available-height, 440px) - 8px)',
              overflowY: 'auto',
            },
          },
          headerBar,
          h('div', { style: { padding: '8px 10px' } }, weekdayHeader, dayGrid),
          timeBar
        )
      )
    )
  );
}

export function CouponValidityField({
  React: R,
  form,
  t,
  language,
  FormItem,
  FormLabel,
  Popover,
  PopoverTrigger,
  PopoverContent,
  Button,
  CalendarIcon,
  ChevronLeftIcon,
  ChevronRightIcon,
}) {
  const h = R.createElement;
  const startedAt = form.watch('started_at');
  const endedAt = form.watch('ended_at');
  const copy = getLocaleCopy(language);
  const activePreset = detectActivePreset(startedAt, endedAt);
  const durationBadge = formatDurationSummary(startedAt, endedAt, copy);

  const validStart = toValidUnixSeconds(startedAt);
  const validEnd = toValidUnixSeconds(endedAt);
  const rangeInvalid = validStart !== null && validEnd !== null && validEnd <= validStart;
  const errorMessage =
    form.formState?.errors?.ended_at?.message ||
    form.formState?.errors?.started_at?.message ||
    (rangeInvalid ? t('form.validity.endTimeError') || copy.invalidRange : null);

  const setFieldTimestamp = (name, nextSeconds) => {
    const valid = toValidUnixSeconds(nextSeconds);
    if (valid === null) return;
    form.setValue(name, valid, { shouldDirty: true, shouldValidate: true });
  };

  const handlePresetClick = preset => {
    const next = applyValidityPreset(preset, form.getValues('started_at'));
    form.setValue('started_at', next.started_at, { shouldDirty: true, shouldValidate: true });
    form.setValue('ended_at', next.ended_at, { shouldDirty: true, shouldValidate: true });
  };

  const quickButtons = h(
    'div',
    {
      style: {
        display: 'grid',
        gridTemplateColumns: 'repeat(6, minmax(0, 1fr))',
        gap: '6px',
      },
    },
    COUPON_VALIDITY_PRESETS.map(preset => {
      const isActive = activePreset === preset.id;
      return h(
        'button',
        {
          key: preset.id,
          type: 'button',
          'data-coupon-preset': preset.id,
          'aria-pressed': isActive ? 'true' : 'false',
          onClick: () => handlePresetClick(preset),
          className: isActive
            ? 'rounded-md border border-primary bg-primary text-primary-foreground text-xs font-medium transition-colors'
            : 'rounded-md border border-input bg-background text-foreground text-xs hover:bg-accent hover:text-accent-foreground transition-colors',
          style: { height: '28px', padding: '0 4px', whiteSpace: 'nowrap' },
        },
        t(preset.key)
      );
    })
  );

  return h(
    FormItem,
    null,
    h(
      'div',
      { className: 'flex items-center justify-between', style: { gap: '8px' } },
      h(FormLabel, null, t('form.validity.label')),
      durationBadge
        ? h(
            'span',
            {
              className: 'rounded-md bg-muted text-muted-foreground text-xs',
              style: { padding: '2px 8px' },
            },
            durationBadge
          )
        : null
    ),
    h(
      'div',
      {
        className: 'rounded-md border border-input bg-background',
        style: { padding: '10px', display: 'flex', flexDirection: 'column', gap: '8px' },
      },
      quickButtons,
      h(SingleDateTimePicker, {
        React: R,
        fieldName: 'started_at',
        label: t('table.validity.startTime'),
        value: startedAt,
        rangeStart: startedAt,
        rangeEnd: endedAt,
        isEndField: false,
        onChange: next => setFieldTimestamp('started_at', next),
        language,
        copy,
        Popover,
        PopoverTrigger,
        PopoverContent,
        Button,
        CalendarIcon,
        ChevronLeftIcon,
        ChevronRightIcon,
      }),
      h(SingleDateTimePicker, {
        React: R,
        fieldName: 'ended_at',
        label: t('table.validity.endTime'),
        value: endedAt,
        rangeStart: startedAt,
        rangeEnd: endedAt,
        isEndField: true,
        onChange: next => setFieldTimestamp('ended_at', next),
        language,
        copy,
        Popover,
        PopoverTrigger,
        PopoverContent,
        Button,
        CalendarIcon,
        ChevronLeftIcon,
        ChevronRightIcon,
      })
    ),
    errorMessage
      ? h('p', { className: 'text-sm font-medium text-destructive', role: 'alert' }, errorMessage)
      : null
  );
}
