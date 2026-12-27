import ExcelJS from 'exceljs';
import {
  computeWeeklyDailySummary,
  computeWeeklyRowCounts,
  getFinalShiftBadgeClass,
  getFinalShiftLabel,
  resolveShiftCodeForDate,
} from './finalScheduleHelper';

const THIN_BORDER = {
  top: { style: 'thin', color: { argb: 'FFCBD5E1' } },
  left: { style: 'thin', color: { argb: 'FFCBD5E1' } },
  bottom: { style: 'thin', color: { argb: 'FFCBD5E1' } },
  right: { style: 'thin', color: { argb: 'FFCBD5E1' } },
};

function colLetter(colIndex) {
  let n = colIndex;
  let str = '';
  while (n > 0) {
    const mod = (n - 1) % 26;
    str = String.fromCharCode(65 + mod) + str;
    n = Math.floor((n - 1) / 26);
  }
  return str;
}

function sanitizeSheetName(rawName, usedSet) {
  let base = String(rawName || 'JADWAL')
    .replace(/[\\/?*[\]:]/g, ' ')
    .replace(/\s+/g, ' ')
    .trim();
  if (base.length > 31 && base.toUpperCase().startsWith('CSO ')) {
    base = base.slice(4).trim();
  }
  if (base.length > 31 && base.toUpperCase().startsWith('NON CSO - ')) {
    base = base.slice(10).trim();
  }
  base = base.replace(/MIDDLE MANAGEMENT /gi, 'MM ').trim();
  if (!base) base = 'JADWAL';

  let candidate = base.slice(0, 31).trim();
  let counter = 2;
  while (usedSet.has(candidate.toUpperCase())) {
    const suffix = ` (${counter})`;
    candidate = base.slice(0, 31 - suffix.length).trim() + suffix;
    counter++;
  }
  usedSet.add(candidate.toUpperCase());
  return candidate;
}

function sanitizeFileSlug(text) {
  return String(text || 'jadwal')
    .trim()
    .replace(/[^a-zA-Z0-9]+/g, '_')
    .replace(/^_+|_+$/g, '')
    .slice(0, 60) || 'jadwal';
}

function styleCell(cell, opts = {}) {
  const {
    bg = null,
    fg = '0F172A',
    bold = false,
    italic = false,
    size = 10,
    align = 'center',
    vAlign = 'middle',
    wrapText = false,
    border = true,
  } = opts;

  if (bg) {
    cell.fill = {
      type: 'pattern',
      pattern: 'solid',
      fgColor: { argb: bg.length === 8 ? bg : `FF${bg.replace('#', '')}` },
    };
  }

  cell.font = {
    name: 'Calibri',
    size,
    bold: !!bold,
    italic: !!italic,
    color: { argb: fg.length === 8 ? fg : `FF${fg.replace('#', '')}` },
  };

  cell.alignment = {
    horizontal: align,
    vertical: vAlign,
    wrapText: !!wrapText,
  };

  if (border) {
    cell.border = THIN_BORDER;
  }
}

function getShiftExcelPalette(rawCode, isWeekend = false) {
  const code = String(rawCode || '').trim().toUpperCase();
  if (!code) {
    return { bg: isWeekend ? 'FFF5F5' : 'FFFFFF', fg: '94A3B8', bold: false };
  }
  const cls = getFinalShiftBadgeClass(code);
  switch (cls) {
    case 'fs-badge-po': return { bg: 'EA580C', fg: 'FFFFFF', bold: true };
    case 'fs-badge-fg': return { bg: 'FACC15', fg: '0F172A', bold: true };
    case 'fs-badge-ai': return { bg: 'E2E8F0', fg: '1E293B', bold: true };
    case 'fs-badge-off': return { bg: '0F172A', fg: 'FFFFFF', bold: true };
    case 'fs-badge-cuti': return { bg: '7030A0', fg: 'FFFFFF', bold: true };
    case 'fs-badge-ctd': return { bg: 'E11D48', fg: 'FFFFFF', bold: true };
    case 'fs-badge-ctsk': return { bg: '92D050', fg: '0F172A', bold: true };
    case 'fs-badge-tr': return { bg: '00B0F0', fg: '0F172A', bold: true };
    case 'fs-badge-resign': return { bg: 'FECDD3', fg: '9F1239', bold: true };
    case 'fs-badge-shift': return { bg: 'D1FAE5', fg: '065F46', bold: true };
    default: return { bg: isWeekend ? 'FFF5F5' : 'FFFFFF', fg: '64748B', bold: false };
  }
}

function triggerDownload(buffer, filename) {
  const blob = new Blob([buffer], {
    type: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
  });
  const url = URL.createObjectURL(blob);
  const a = document.createElement('a');
  a.href = url;
  a.download = filename;
  document.body.appendChild(a);
  a.click();
  document.body.removeChild(a);
  setTimeout(() => URL.revokeObjectURL(url), 1000);
}

function filterDatesForWeek(allDates, activeWeek) {
  if (!Array.isArray(allDates) || !allDates.length) return [];
  if (!activeWeek) return allDates;
  if (activeWeek.week_key && allDates.some(d => d.week_key)) {
    return allDates.filter(d => d.week_key === activeWeek.week_key);
  }
  const daySet = new Set(activeWeek.days || []);
  return daySet.size ? allDates.filter(d => daySet.has(d.day)) : allDates;
}

function buildPersonalSheet(workbook, sheetName, { myEntry, dates, title, periodLabel, userLayanan }) {
  const ws = workbook.addWorksheet(sheetName, {
    properties: { tabColor: { argb: 'FF2563EB' } },
    views: [{ showGridLines: true }],
    pageSetup: { orientation: 'landscape', paperSize: 9, fitToPage: true, fitToWidth: 1, fitToHeight: 0 },
  });

  const dateCount = Math.max(dates.length, 4);
  const maxStripCol = Math.max(6, 2 + dateCount);
  const lastLetter = colLetter(maxStripCol);

  // Banner judul & identitas pribadi
  ws.getRow(1).height = 26;
  ws.mergeCells(`A1:${lastLetter}1`);
  ws.getCell('A1').value = title;
  for (let c = 1; c <= maxStripCol; c++) {
    styleCell(ws.getRow(1).getCell(c), { bg: '1D4ED8', fg: 'FFFFFF', bold: true, size: 13, align: 'left', border: false });
  }

  ws.getRow(2).height = 19;
  ws.mergeCells(`A2:${lastLetter}2`);
  const metaParts = [
    `Nama: ${myEntry.nama || '-'}`,
    `Layanan: ${myEntry.layanan || userLayanan || '-'}`,
    myEntry.team_leader ? `TL: ${myEntry.team_leader}` : null,
    myEntry.username_sip ? `SIP: ${myEntry.username_sip}` : null,
    `Periode: ${periodLabel}`,
  ].filter(Boolean);
  ws.getCell('A2').value = metaParts.join('  |  ');
  for (let c = 1; c <= maxStripCol; c++) {
    styleCell(ws.getRow(2).getCell(c), { bg: 'EFF6FF', fg: '1E3A8A', bold: true, size: 10, align: 'left', border: false });
  }

  const dayNums = dates.map(d => d.day);
  const summary = computeWeeklyRowCounts(myEntry, dayNums, dates);

  // Baris Ringkasan KPI (baris 4)
  ws.getRow(4).height = 20;
  const kpiItems = [
    { col: 1, label: 'Total Shift Kerja', val: summary.shift, bg: 'ECFDF5', fg: '047857' },
    { col: 2, label: 'Libur / OFF (L)', val: summary.off, bg: 'F1F5F9', fg: '0F172A' },
    { col: 3, label: 'Cuti / CTD / CTSK', val: summary.cuti, bg: 'F3E8FF', fg: '7030A0' },
    { col: 4, label: 'Total Hari Periode', val: dates.length, bg: 'EFF6FF', fg: '1D4ED8' },
  ];
  kpiItems.forEach(k => {
    const cell = ws.getRow(4).getCell(k.col);
    cell.value = `${k.label}: ${k.val}`;
    styleCell(cell, { bg: k.bg, fg: k.fg, bold: true, size: 10, align: 'center' });
  });

  // Strip Horizontal Kalender (baris 6 = tanggal, baris 7 = hari, baris 8 = kode shift)
  ws.getRow(6).height = 20;
  ws.getRow(7).height = 17;
  ws.getRow(8).height = 22;

  ws.getCell('A6').value = 'NAMA';
  ws.getCell('B6').value = 'LAYANAN';
  ws.getCell('A7').value = 'TANGGAL';
  ws.getCell('B7').value = 'HARI';
  styleCell(ws.getCell('A6'), { bg: '0F766E', fg: 'FFFFFF', bold: true, size: 10 });
  styleCell(ws.getCell('B6'), { bg: '0F766E', fg: 'FFFFFF', bold: true, size: 10 });
  styleCell(ws.getCell('A7'), { bg: '0F766E', fg: 'FFFFFF', bold: true, size: 9 });
  styleCell(ws.getCell('B7'), { bg: '0F766E', fg: 'FFFFFF', bold: true, size: 9 });

  ws.getCell('A8').value = myEntry.nama || '-';
  ws.getCell('B8').value = myEntry.layanan || userLayanan || '-';
  styleCell(ws.getCell('A8'), { bg: 'DBEAFE', fg: '1E3A8A', bold: true, size: 10, align: 'left' });
  styleCell(ws.getCell('B8'), { bg: 'EFF6FF', fg: '334155', bold: true, size: 9.5, align: 'left' });

  ws.getColumn(1).width = 24;
  ws.getColumn(2).width = 28;

  dates.forEach((d, idx) => {
    const colIdx = 3 + idx;
    ws.getColumn(colIdx).width = 6.8;
    const hdrBg = d.is_weekend ? 'BE123C' : '0F766E';
    const c6 = ws.getRow(6).getCell(colIdx);
    const c7 = ws.getRow(7).getCell(colIdx);
    c6.value = d.day;
    c7.value = String(d.day_name || '').toUpperCase();
    styleCell(c6, { bg: hdrBg, fg: 'FFFFFF', bold: true, size: 10 });
    styleCell(c7, { bg: hdrBg, fg: 'FFFFFF', bold: true, size: 8.5 });

    const code = resolveShiftCodeForDate(myEntry, d);
    const pal = getShiftExcelPalette(code, d.is_weekend);
    const c8 = ws.getRow(8).getCell(colIdx);
    c8.value = code || '-';
    styleCell(c8, { bg: pal.bg, fg: pal.fg, bold: pal.bold, size: 10.5 });
  });

  // Tabel Vertikal Rincian Harian (mudah dibaca di HP / dicetak)
  const listTitleRow = 10;
  ws.getRow(listTitleRow).height = 20;
  ws.mergeCells(`A${listTitleRow}:D${listTitleRow}`);
  ws.getCell(`A${listTitleRow}`).value = `RINCIAN JADWAL HARIAN (${periodLabel.toUpperCase()})`;
  for (let c = 1; c <= 4; c++) {
    styleCell(ws.getRow(listTitleRow).getCell(c), { bg: '1E293B', fg: 'FFFFFF', bold: true, size: 10.5, align: 'left' });
  }

  const listHdrRow = 11;
  ws.getRow(listHdrRow).height = 19;
  ['TANGGAL', 'HARI', 'KODE SHIFT', 'KETERANGAN'].forEach((lbl, idx) => {
    const cell = ws.getRow(listHdrRow).getCell(idx + 1);
    cell.value = lbl;
    styleCell(cell, { bg: '0F766E', fg: 'FFFFFF', bold: true, size: 9.5 });
  });
  ws.getColumn(3).width = Math.max(ws.getColumn(3).width || 0, 14);
  ws.getColumn(4).width = Math.max(ws.getColumn(4).width || 0, 28);

  dates.forEach((d, idx) => {
    const r = 12 + idx;
    const row = ws.getRow(r);
    row.height = 18;
    const code = resolveShiftCodeForDate(myEntry, d);
    const pal = getShiftExcelPalette(code, d.is_weekend);
    const rowBg = d.is_weekend ? 'FFF5F5' : 'FFFFFF';

    row.getCell(1).value = d.date || String(d.day);
    row.getCell(2).value = d.day_name || '';
    row.getCell(3).value = code || '-';
    row.getCell(4).value = getFinalShiftLabel(code);

    styleCell(row.getCell(1), { bg: rowBg, fg: '0F172A', bold: true, size: 9.5 });
    styleCell(row.getCell(2), { bg: rowBg, fg: d.is_weekend ? 'BE123C' : '334155', bold: !!d.is_weekend, size: 9.5 });
    styleCell(row.getCell(3), { bg: pal.bg, fg: pal.fg, bold: pal.bold, size: 10 });
    styleCell(row.getCell(4), { bg: rowBg, fg: '334155', bold: false, size: 9.5, align: 'left' });
  });

  return ws;
}

function buildLayananMatrixSheet(workbook, sheetName, { nakers, dates, title, periodLabel, layananLabel }) {
  const ws = workbook.addWorksheet(sheetName, {
    properties: { tabColor: { argb: 'FF0F766E' } },
    views: [
      {
        state: 'frozen',
        xSplit: 4,
        ySplit: 5,
        topLeftCell: 'E6',
        showGridLines: true,
      },
    ],
    pageSetup: { orientation: 'landscape', paperSize: 9, fitToPage: true, fitToWidth: 1, fitToHeight: 0 },
  });

  const safeNakers = Array.isArray(nakers) ? nakers : [];
  const fixedLeftCols = 4; // NO, NAMA, SIP, TEAM LEADER
  const dateStartCol = fixedLeftCols + 1;
  const dateEndCol = dateStartCol + dates.length - 1;
  const sumShiftCol = dateEndCol + 1;
  const sumOffCol = dateEndCol + 2;
  const sumCutiCol = dateEndCol + 3;
  const maxCol = sumCutiCol;
  const lastLetter = colLetter(maxCol);

  // Banner judul
  ws.getRow(1).height = 26;
  ws.mergeCells(`A1:${lastLetter}1`);
  ws.getCell('A1').value = title;
  for (let c = 1; c <= maxCol; c++) {
    styleCell(ws.getRow(1).getCell(c), { bg: '0F766E', fg: 'FFFFFF', bold: true, size: 13, align: 'left', border: false });
  }

  ws.getRow(2).height = 18;
  ws.mergeCells(`A2:${lastLetter}2`);
  ws.getCell('A2').value = `Layanan: ${layananLabel || '-'}  |  Periode: ${periodLabel}  |  Total Naker: ${safeNakers.length} Org`;
  for (let c = 1; c <= maxCol; c++) {
    styleCell(ws.getRow(2).getCell(c), { bg: 'ECFDF5', fg: '065F46', bold: true, size: 10, align: 'left', border: false });
  }

  // Header tabel (baris 4 = angka tanggal / judul kolom, baris 5 = hari)
  ws.getRow(4).height = 20;
  ws.getRow(5).height = 17;

  const leftHeaders = ['NO', 'NAMA TENAGA KERJA', 'USERNAME SIP', 'TEAM LEADER'];
  leftHeaders.forEach((lbl, idx) => {
    const colIdx = idx + 1;
    const cl = colLetter(colIdx);
    ws.mergeCells(`${cl}4:${cl}5`);
    ws.getCell(`${cl}4`).value = lbl;
    styleCell(ws.getCell(`${cl}4`), { bg: '0F766E', fg: 'FFFFFF', bold: true, size: 9.5, wrapText: true });
    styleCell(ws.getCell(`${cl}5`), { bg: '0F766E', fg: 'FFFFFF', bold: true, size: 9.5 });
  });

  ws.getColumn(1).width = 6;
  ws.getColumn(2).width = 30;
  ws.getColumn(3).width = 20;
  ws.getColumn(4).width = 24;

  dates.forEach((d, idx) => {
    const colIdx = dateStartCol + idx;
    ws.getColumn(colIdx).width = 6.2;
    const hdrBg = d.is_weekend ? 'BE123C' : '0F766E';
    ws.getRow(4).getCell(colIdx).value = d.day;
    ws.getRow(5).getCell(colIdx).value = String(d.day_name || '').toUpperCase();
    styleCell(ws.getRow(4).getCell(colIdx), { bg: hdrBg, fg: 'FFFFFF', bold: true, size: 9.5 });
    styleCell(ws.getRow(5).getCell(colIdx), { bg: hdrBg, fg: 'FFFFFF', bold: true, size: 8.5 });
  });

  const sumHeaders = [
    { col: sumShiftCol, label: 'SHIFT', bg: '047857' },
    { col: sumOffCol, label: 'L', bg: '0F172A' },
    { col: sumCutiCol, label: 'CUTI', bg: '7030A0' },
  ];
  sumHeaders.forEach(sh => {
    const cl = colLetter(sh.col);
    ws.getColumn(sh.col).width = 8;
    ws.mergeCells(`${cl}4:${cl}5`);
    ws.getCell(`${cl}4`).value = sh.label;
    styleCell(ws.getCell(`${cl}4`), { bg: sh.bg, fg: 'FFFFFF', bold: true, size: 9.5 });
    styleCell(ws.getCell(`${cl}5`), { bg: sh.bg, fg: 'FFFFFF', bold: true, size: 9.5 });
  });

  const dayNums = dates.map(d => d.day);

  safeNakers.forEach((nk, rIdx) => {
    const r = 6 + rIdx;
    const row = ws.getRow(r);
    row.height = 19;
    const isMe = !!nk.is_me;
    const rowBaseBg = isMe ? 'DBEAFE' : 'FFFFFF';
    const rowNameFg = isMe ? '1E3A8A' : '0F172A';

    row.getCell(1).value = rIdx + 1;
    row.getCell(2).value = isMe ? `${nk.nama} (ANDA)` : (nk.nama || '-');
    row.getCell(3).value = nk.username_sip || '-';
    row.getCell(4).value = nk.team_leader || '-';

    styleCell(row.getCell(1), { bg: rowBaseBg, fg: rowNameFg, bold: isMe, size: 9.5 });
    styleCell(row.getCell(2), { bg: rowBaseBg, fg: rowNameFg, bold: true, size: 9.5, align: 'left' });
    styleCell(row.getCell(3), { bg: rowBaseBg, fg: '334155', bold: isMe, size: 9, align: 'left' });
    styleCell(row.getCell(4), { bg: rowBaseBg, fg: '334155', bold: isMe, size: 9, align: 'left' });

    dates.forEach((d, cIdx) => {
      const colIdx = dateStartCol + cIdx;
      const code = resolveShiftCodeForDate(nk, d);
      const pal = getShiftExcelPalette(code, d.is_weekend);
      const cell = row.getCell(colIdx);
      cell.value = code || '-';
      styleCell(cell, { bg: pal.bg, fg: pal.fg, bold: pal.bold, size: 9.5 });
    });

    const rowCounts = computeWeeklyRowCounts(nk, dayNums, dates);
    row.getCell(sumShiftCol).value = rowCounts.shift;
    row.getCell(sumOffCol).value = rowCounts.off;
    row.getCell(sumCutiCol).value = rowCounts.cuti;

    styleCell(row.getCell(sumShiftCol), { bg: isMe ? 'DBEAFE' : 'ECFDF5', fg: '047857', bold: true, size: 9.5 });
    styleCell(row.getCell(sumOffCol), { bg: isMe ? 'DBEAFE' : 'F8FAFC', fg: '0F172A', bold: true, size: 9.5 });
    styleCell(row.getCell(sumCutiCol), { bg: isMe ? 'DBEAFE' : 'FAF5FF', fg: '7030A0', bold: true, size: 9.5 });
  });

  // Baris footer ON DUTY / OFF (L) / CUTI harian
  const dailySummary = computeWeeklyDailySummary(safeNakers, dates);
  const footRowNum = 6 + Math.max(safeNakers.length, 1);
  const footRow = ws.getRow(footRowNum);
  footRow.height = 20;
  ws.mergeCells(`A${footRowNum}:D${footRowNum}`);
  footRow.getCell(1).value = 'ON DUTY / OFF (L) / CUTI';
  for (let c = 1; c <= 4; c++) {
    styleCell(footRow.getCell(c), { bg: 'E2E8F0', fg: '0F172A', bold: true, size: 9.5, align: 'left' });
  }

  dates.forEach((d, idx) => {
    const colIdx = dateStartCol + idx;
    const s = dailySummary[d.date] || dailySummary[d.day] || { onDuty: 0, off: 0, leave: 0 };
    const cell = footRow.getCell(colIdx);
    cell.value = `${s.onDuty}/${s.off}/${s.leave}`;
    styleCell(cell, { bg: d.is_weekend ? 'FFE4E6' : 'F1F5F9', fg: '0F172A', bold: true, size: 8.5 });
  });

  ws.mergeCells(`${colLetter(sumShiftCol)}${footRowNum}:${lastLetter}${footRowNum}`);
  footRow.getCell(sumShiftCol).value = `${safeNakers.length} Org`;
  for (let c = sumShiftCol; c <= sumCutiCol; c++) {
    styleCell(footRow.getCell(c), { bg: 'E2E8F0', fg: '0F172A', bold: true, size: 9.5 });
  }

  return ws;
}

/**
 * Bangun buffer Excel (.xlsx) untuk jadwal pribadi naker (Full Bulan + opsional Minggu aktif).
 */
export async function buildAgentPersonalScheduleBuffer({
  matrixData,
  myEntry,
  activeWeek = null,
  viewMode = 'full',
}) {
  if (!myEntry || !matrixData) {
    throw new Error('Data jadwal pribadi belum tersedia untuk diexport.');
  }

  const allDates = Array.isArray(matrixData.dates) ? matrixData.dates : [];
  const periodLabel = matrixData.month_name || `${matrixData.month || ''}/${matrixData.year || ''}`;
  const userLayanan = myEntry.layanan || matrixData.user_layanan || '';
  const workbook = new ExcelJS.Workbook();
  workbook.creator = 'WORKHUB - ICONNET Contact Center Platform';
  workbook.created = new Date();

  const usedSheets = new Set();
  buildPersonalSheet(workbook, sanitizeSheetName('Jadwal Saya Full', usedSheets), {
    myEntry,
    dates: allDates,
    title: `JADWAL KERJA PRIBADI — ${(myEntry.nama || '').toUpperCase()}`,
    periodLabel,
    userLayanan,
  });

  const weekDates = viewMode === 'weekly' ? filterDatesForWeek(allDates, activeWeek) : [];
  if (weekDates.length > 0 && weekDates.length < allDates.length && activeWeek) {
    buildPersonalSheet(workbook, sanitizeSheetName(activeWeek.label || 'Minggu Aktif', usedSheets), {
      myEntry,
      dates: weekDates,
      title: `JADWAL PRIBADI (${activeWeek.label}: ${activeWeek.range_label})`,
      periodLabel,
      userLayanan,
    });
  }

  const buffer = await workbook.xlsx.writeBuffer();
  const filename = `Jadwal_Saya_${sanitizeFileSlug(myEntry.nama)}_${sanitizeFileSlug(periodLabel)}.xlsx`;
  return { buffer, filename };
}

export async function exportAgentPersonalScheduleExcel(options) {
  const { buffer, filename } = await buildAgentPersonalScheduleBuffer(options);
  triggerDownload(buffer, filename);
  return filename;
}

/**
 * Bangun buffer Excel (.xlsx) untuk jadwal per layanan (atau multi-layanan bagi DC).
 */
export async function buildFinalScheduleLayananBuffer({
  matrixData,
  nakers = null,
  layananLabel = '',
  activeWeek = null,
  viewMode = 'full',
  splitByLayanan = false,
}) {
  if (!matrixData) {
    throw new Error('Data jadwal layanan belum tersedia untuk diexport.');
  }

  const allDates = Array.isArray(matrixData.dates) ? matrixData.dates : [];
  const rows = Array.isArray(nakers) ? nakers : (matrixData.nakers || []);
  const periodLabel = matrixData.month_name || `${matrixData.month || ''}/${matrixData.year || ''}`;
  const effLayanan = layananLabel || matrixData.user_layanan || 'ALL LAYANAN';

  const workbook = new ExcelJS.Workbook();
  workbook.creator = 'WORKHUB - ICONNET Contact Center Platform';
  workbook.created = new Date();

  const usedSheets = new Set();
  const mainSheetName = sanitizeSheetName(effLayanan, usedSheets);
  buildLayananMatrixSheet(workbook, mainSheetName, {
    nakers: rows,
    dates: allDates,
    title: `JADWAL KERJA ${effLayanan.toUpperCase()} — ${periodLabel.toUpperCase()}`,
    periodLabel,
    layananLabel: effLayanan,
  });

  if (splitByLayanan && rows.length > 0) {
    const grouped = new Map();
    rows.forEach(nk => {
      const lay = String(nk.layanan || 'LAINNYA').trim();
      if (!grouped.has(lay)) grouped.set(lay, []);
      grouped.get(lay).push(nk);
    });
    if (grouped.size > 1) {
      Array.from(grouped.keys())
        .sort((a, b) => a.localeCompare(b))
        .forEach(lay => {
          buildLayananMatrixSheet(workbook, sanitizeSheetName(lay, usedSheets), {
            nakers: grouped.get(lay),
            dates: allDates,
            title: `JADWAL KERJA ${lay.toUpperCase()} — ${periodLabel.toUpperCase()}`,
            periodLabel,
            layananLabel: lay,
          });
        });
    }
  } else {
    const weekDates = viewMode === 'weekly' ? filterDatesForWeek(allDates, activeWeek) : [];
    if (weekDates.length > 0 && weekDates.length < allDates.length && activeWeek) {
      buildLayananMatrixSheet(workbook, sanitizeSheetName(activeWeek.label || 'Minggu Aktif', usedSheets), {
        nakers: rows,
        dates: weekDates,
        title: `JADWAL ${effLayanan.toUpperCase()} (${activeWeek.label}: ${activeWeek.range_label})`,
        periodLabel,
        layananLabel: effLayanan,
      });
    }
  }

  const buffer = await workbook.xlsx.writeBuffer();
  const filename = `Jadwal_Layanan_${sanitizeFileSlug(effLayanan)}_${sanitizeFileSlug(periodLabel)}.xlsx`;
  return { buffer, filename };
}

export async function exportFinalScheduleLayananExcel(options) {
  const { buffer, filename } = await buildFinalScheduleLayananBuffer(options);
  triggerDownload(buffer, filename);
  return filename;
}
