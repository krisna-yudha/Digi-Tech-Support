const OFF_CODES = new Set(['L', 'OFF']);
const INACTIVE_CODES = new Set(['RESIGN']);

export function classifyFinalShiftCode(rawCode) {
  const code = String(rawCode || '').trim().toUpperCase();
  if (!code) return 'EMPTY';
  if (OFF_CODES.has(code)) return 'OFF';
  if (code === 'CTD') return 'CTD';
  if (code === 'CTSK') return 'CTSK';
  if (code === 'CUTI') return 'CUTI';
  if (INACTIVE_CODES.has(code)) return 'RESIGN';
  if (code.startsWith('TR')) return 'TRAINING';
  return 'SHIFT';
}

const ORANGE_SHIFT_CODES = new Set(['P', 'O']);
const YELLOW_SHIFT_CODES = new Set(['F', 'G']);
const WHITE_SHIFT_CODES = new Set(['A', 'I']);

export function getFinalShiftBadgeClass(rawCode) {
  const code = String(rawCode || '').trim().toUpperCase();
  const cat = classifyFinalShiftCode(code);
  switch (cat) {
    case 'OFF': return 'fs-badge-off';
    case 'CUTI': return 'fs-badge-cuti';
    case 'CTD': return 'fs-badge-ctd';
    case 'CTSK': return 'fs-badge-ctsk';
    case 'TRAINING': return 'fs-badge-tr';
    case 'RESIGN': return 'fs-badge-resign';
    case 'SHIFT':
      if (ORANGE_SHIFT_CODES.has(code)) return 'fs-badge-po';
      if (YELLOW_SHIFT_CODES.has(code)) return 'fs-badge-fg';
      if (WHITE_SHIFT_CODES.has(code)) return 'fs-badge-ai';
      return 'fs-badge-shift';
    default: return 'fs-badge-empty';
  }
}

export function getFinalShiftLabel(rawCode) {
  const code = String(rawCode || '').trim().toUpperCase();
  const cat = classifyFinalShiftCode(code);
  switch (cat) {
    case 'OFF': return 'Libur / OFF (L)';
    case 'CUTI': return 'Cuti Tahunan (CUTI)';
    case 'CTD': return 'Cuti Mendadak (CTD)';
    case 'CTSK': return 'Cuti Khusus (CTSK)';
    case 'TRAINING': return `Training (${code})`;
    case 'RESIGN': return 'Resign / Non-Aktif';
    case 'SHIFT': return `Shift ${code} (On Duty)`;
    default: return 'Belum terjadwal';
  }
}

export function resolveShiftCodeForDate(entryOrDays, dateObjOrDay) {
  if (!entryOrDays) return '';
  if (dateObjOrDay && typeof dateObjOrDay === 'object') {
    const dateKey = dateObjOrDay.date;
    if (dateKey && entryOrDays.days_by_date && entryOrDays.days_by_date[dateKey] !== undefined) {
      return String(entryOrDays.days_by_date[dateKey] || '').trim().toUpperCase();
    }
    const dayNum = dateObjOrDay.day;
    const daysMap = entryOrDays.days && typeof entryOrDays.days === 'object' ? entryOrDays.days : entryOrDays;
    return String(daysMap?.[dayNum] ?? daysMap?.[String(dayNum)] ?? '').trim().toUpperCase();
  }
  const daysMap = entryOrDays.days && typeof entryOrDays.days === 'object' ? entryOrDays.days : entryOrDays;
  return String(daysMap?.[dateObjOrDay] ?? daysMap?.[String(dateObjOrDay)] ?? '').trim().toUpperCase();
}

export function computeWeeklyRowCounts(entryOrDays = {}, weekDays = [], weekDates = null) {
  let shift = 0;
  let off = 0;
  let cuti = 0;

  const list = Array.isArray(weekDates) && weekDates.length ? weekDates : weekDays;
  for (const item of list) {
    const code = resolveShiftCodeForDate(entryOrDays, item);
    const cat = classifyFinalShiftCode(code);
    if (cat === 'SHIFT' || cat === 'TRAINING') {
      shift++;
    } else if (cat === 'OFF') {
      off++;
    } else if (cat === 'CUTI' || cat === 'CTD' || cat === 'CTSK') {
      cuti++;
    }
  }

  return { shift, off, cuti };
}

export function computeWeeklyDailySummary(nakers = [], weekDates = []) {
  const summary = {};
  for (const d of weekDates) {
    const dateKey = d.date || String(d.day);
    let onDuty = 0;
    let off = 0;
    let leave = 0;

    for (const nk of nakers) {
      const code = resolveShiftCodeForDate(nk, d);
      const cat = classifyFinalShiftCode(code);
      if (cat === 'SHIFT' || cat === 'TRAINING') {
        onDuty++;
      } else if (cat === 'OFF') {
        off++;
      } else if (cat === 'CUTI' || cat === 'CTD' || cat === 'CTSK') {
        leave++;
      }
    }

    summary[d.day] = { onDuty, off, leave };
    summary[dateKey] = { onDuty, off, leave };
  }
  return summary;
}

export function buildMonthWeeksFallback(year, month, { cumulativeUpToCurrent = false } = {}) {
  const daysInMonth = new Date(year, month, 0).getDate();
  const shortMonths = ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];
  const dayNamesId = ['Min', 'Sen', 'Sel', 'Rab', 'Kam', 'Jum', 'Sab'];
  const shortMonth = shortMonths[month - 1] || String(month);
  const now = new Date();
  const isCurrentMonth = now.getFullYear() === year && (now.getMonth() + 1) === month;
  const todayDay = now.getDate();

  const dates = [];
  const allWeeks = [];
  let weekIdx = 1;
  let currentDays = [];
  let defaultWeekIndex = 1;

  for (let d = 1; d <= daysInMonth; d++) {
    const dt = new Date(year, month - 1, d);
    const dow = dt.getDay();
    if (d > 1 && dow === 1) {
      const isCur = isCurrentMonth && currentDays.includes(todayDay);
      allWeeks.push({
        week_index: weekIdx,
        week_key: `${year}-${month}-w${weekIdx}`,
        year,
        month,
        month_short: shortMonth,
        label: `Minggu ${weekIdx}`,
        range_label: `${currentDays[0]}–${currentDays[currentDays.length - 1]} ${shortMonth}`,
        start_day: currentDays[0],
        end_day: currentDays[currentDays.length - 1],
        days: [...currentDays],
        is_current_week: isCur,
        is_next_month: false,
        has_schedule: true,
      });
      if (isCur) {
        defaultWeekIndex = weekIdx;
      }
      weekIdx++;
      currentDays = [];
    }
    currentDays.push(d);
    dates.push({
      day: d,
      month,
      year,
      date: `${year}-${String(month).padStart(2, '0')}-${String(d).padStart(2, '0')}`,
      day_name: dayNamesId[dow],
      is_weekend: dow === 0 || dow === 6,
      is_today: isCurrentMonth && d === todayDay,
      week_index: weekIdx,
      week_key: `${year}-${month}-w${weekIdx}`,
    });
  }

  if (currentDays.length) {
    const isCur = isCurrentMonth && currentDays.includes(todayDay);
    allWeeks.push({
      week_index: weekIdx,
      week_key: `${year}-${month}-w${weekIdx}`,
      year,
      month,
      month_short: shortMonth,
      label: `Minggu ${weekIdx}`,
      range_label: `${currentDays[0]}–${currentDays[currentDays.length - 1]} ${shortMonth}`,
      start_day: currentDays[0],
      end_day: currentDays[currentDays.length - 1],
      days: [...currentDays],
      is_current_week: isCur,
      is_next_month: false,
      has_schedule: true,
    });
    if (isCur) {
      defaultWeekIndex = weekIdx;
    }
  }

  const runningWk = allWeeks.find(w => w.week_index === defaultWeekIndex) || allWeeks[0];
  const visibleWeeks = (cumulativeUpToCurrent && isCurrentMonth)
    ? allWeeks.filter(w => w.week_index <= defaultWeekIndex)
    : allWeeks;

  return {
    dates,
    weeks: visibleWeeks,
    defaultWeekIndex,
    defaultWeekKey: runningWk ? runningWk.week_key : `${year}-${month}-w1`,
  };
}

export function isOffSwapEntry(row) {
  if (!row || !row.is_shift_swapped) return false;
  const shift = String(row.shift_code || '').trim().toUpperCase();
  const orig = String(row.original_shift_code || '').trim().toUpperCase();
  const fin = String(row.final_schedule_shift || '').trim().toUpperCase();
  const ket = String(row.keterangan || '').toUpperCase();
  return (
    shift === 'L'
    || shift === 'OFF'
    || orig === 'L'
    || orig === 'OFF'
    || fin === 'L'
    || fin === 'OFF'
    || ket.includes('TUKAR OFF')
    || ket.includes('GANTI OFF')
    || ket.includes('SWAP OFF')
  );
}

export function getBreakSwapBadgeLabel(row) {
  if (!row || !row.is_shift_swapped) return '';
  const prefix = isOffSwapEntry(row) ? '🔄 Tukar OFF' : '🔄 Tukar Shift';
  return row.swapped_with ? `${prefix} dgn ${row.swapped_with}` : prefix;
}

export function getBreakStatusLabel(cat) {
  switch (String(cat || '').toUpperCase()) {
    case 'ON_DUTY': return 'On Duty';
    case 'CUTI': return 'Cuti';
    case 'CTSK': return 'CTSK';
    case 'CTD': return 'CTD';
    case 'ABSENT': return 'Izin/Sakit';
    case 'RESIGN': return 'Resign';
    default: return 'OFF (L)';
  }
}

/**
 * Saring catatan keterangan jadwal break agar tidak mengulang info yang sudah
 * tampil jelas pada badge status (Tukar Shift / Tukar OFF dgn ..., Tukar Break, OFF (L), dll.).
 */
export function getDisplayBreakNote(row) {
  if (!row || !row.keterangan) return '';
  const ket = String(row.keterangan).trim();
  if (!ket) return '';

  const upper = ket.toUpperCase().replace(/\s+/g, ' ');

  if (row.is_shift_swapped) {
    const swapNoteOnly = /^(?:TUKAR|SWAP|GANTI)\s+(?:SHIFT|OFF)(?:\s+(?:DENGAN|DGN|DG|SAMA|SM|KE|:)\s*.+)?$/i.test(upper);
    if (swapNoteOnly) {
      return '';
    }
  }

  if (row.is_break_swapped) {
    const brkNoteOnly = /^(?:TUKAR|SWAP|GANTI|GESER|PINDAH)\s+BREAK(?:\s+(?:DENGAN|DG|SAMA|SM|KE|:)\s*.+)?$/i.test(upper);
    if (brkNoteOnly) {
      return '';
    }
  }

  if (
    row.status_category !== 'ON_DUTY'
    && (
      upper.startsWith('OFF (L) /')
      || upper.startsWith('CUTI (SESUAI')
      || upper.startsWith('CTSK (SESUAI')
      || upper.startsWith('CTD (SESUAI')
      || upper === 'RESIGN'
    )
  ) {
    return '';
  }

  return ket;
}
