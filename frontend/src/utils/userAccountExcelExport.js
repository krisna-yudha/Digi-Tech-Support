import ExcelJS from 'exceljs';
import {
  colLetter,
  sanitizeFileSlug,
  sanitizeSheetName,
  styleCell,
  triggerDownload,
} from './excelWorkbookHelpers';
import { formatGenderShort } from './genderHelper';

function getRoleExcelPalette(roleName) {
  const r = String(roleName || '').trim().toUpperCase();
  switch (r) {
    case 'AGENT': return { bg: 'DCFCE7', fg: '15803D' };
    case 'DC': return { bg: 'E0E7FF', fg: '4338CA' };
    case 'TS': return { bg: 'CFFAFE', fg: '0E7490' };
    case 'SPV': return { bg: 'F3E8FF', fg: '7E22CE' };
    case 'MANAGEMENT': return { bg: 'FEF3C7', fg: 'B45309' };
    case 'NON-CSO': return { bg: 'CCFBF1', fg: '0F766E' };
    case 'ADMIN': return { bg: 'FEE2E2', fg: 'B91C1C' };
    default: return { bg: 'F1F5F9', fg: '475569' };
  }
}

function formatDisplayAccount(email) {
  return String(email || '').replace(/@(ts\.internal|iconpln\.co\.id)$/i, '');
}

function formatShareEmail(email) {
  const raw = String(email || '').trim().toLowerCase();
  if (!raw) return '-';
  if (raw.endsWith('@ts.internal')) {
    return raw.replace(/@ts\.internal$/i, '@iconpln.co.id');
  }
  if (!raw.includes('@')) {
    return `${raw}@iconpln.co.id`;
  }
  return raw;
}

function getPrimaryRoleLabel(user) {
  const roles = (user?.roles || [])
    .map(r => (typeof r === 'string' ? r : r?.name || '').trim())
    .filter(Boolean);
  return roles.length ? roles.join(', ') : 'Tanpa Role';
}

function buildUserAccountsSheet(workbook, sheetName, {
  users,
  sheetTitle,
  filterSummary,
  loginUrl,
}) {
  const ws = workbook.addWorksheet(sheetName, {
    properties: { tabColor: { argb: 'FF2563EB' } },
    views: [
      {
        state: 'frozen',
        xSplit: 3,
        ySplit: 5,
        topLeftCell: 'D6',
        showGridLines: true,
      },
    ],
    pageSetup: { orientation: 'landscape', paperSize: 9, fitToPage: true, fitToWidth: 1, fitToHeight: 0 },
  });

  const headers = [
    'NO',
    'NAMA NAKER',
    'USERNAME / ACCOUNT LOGIN',
    'EMAIL LOGIN',
    'PASSWORD AWAL (DEFAULT)',
    'ROLE',
    'LAYANAN / JABATAN',
    'TEAM LEADER',
    'JK',
    'NO. FINGER',
    'TMT / JOIN DATE',
    'STATUS AKUN',
    'LINK LOGIN APLIKASI',
  ];

  const maxCol = headers.length;
  const lastLetter = colLetter(maxCol);

  // Banner judul & panduan share ke naker
  ws.getRow(1).height = 26;
  ws.mergeCells(`A1:${lastLetter}1`);
  ws.getCell('A1').value = sheetTitle;
  for (let c = 1; c <= maxCol; c++) {
    styleCell(ws.getRow(1).getCell(c), { bg: '1D4ED8', fg: 'FFFFFF', bold: true, size: 13, align: 'left', border: false });
  }

  ws.getRow(2).height = 20;
  ws.mergeCells(`A2:${lastLetter}2`);
  ws.getCell('A2').value = `Panduan Login Naker: Buka ${loginUrl} -> Masukkan USERNAME / ACCOUNT atau Email (@iconpln.co.id) -> Password awal akun import: 12345 (jika belum diubah user).`;
  for (let c = 1; c <= maxCol; c++) {
    styleCell(ws.getRow(2).getCell(c), { bg: 'EFF6FF', fg: '1E3A8A', bold: true, size: 10, align: 'left', border: false });
  }

  ws.getRow(3).height = 17;
  ws.mergeCells(`A3:${lastLetter}3`);
  ws.getCell('A3').value = filterSummary;
  for (let c = 1; c <= maxCol; c++) {
    styleCell(ws.getRow(3).getCell(c), { bg: 'F8FAFC', fg: '475569', italic: true, size: 9.5, align: 'left', border: false });
  }

  // Header tabel (baris 5)
  ws.getRow(5).height = 24;
  headers.forEach((h, idx) => {
    const cell = ws.getRow(5).getCell(idx + 1);
    cell.value = h;
    styleCell(cell, { bg: '0F766E', fg: 'FFFFFF', bold: true, size: 10, wrapText: true });
  });
  ws.getCell('E5').note = 'Password default hasil import user adalah 12345. Jika user sudah mengubah password, gunakan password masing-masing atau reset via Edit User oleh Admin.';

  ws.getColumn(1).width = 6;
  ws.getColumn(2).width = 30;
  ws.getColumn(3).width = 25;
  ws.getColumn(4).width = 30;
  ws.getColumn(5).width = 18;
  ws.getColumn(6).width = 14;
  ws.getColumn(7).width = 34;
  ws.getColumn(8).width = 24;
  ws.getColumn(9).width = 7;
  ws.getColumn(10).width = 13;
  ws.getColumn(11).width = 14;
  ws.getColumn(12).width = 22;
  ws.getColumn(13).width = 32;

  users.forEach((u, idx) => {
    const r = 6 + idx;
    const row = ws.getRow(r);
    row.height = 19;

    const accountShort = formatDisplayAccount(u.email);
    const shareEmail = formatShareEmail(u.email);
    const roleLabel = getPrimaryRoleLabel(u);
    const firstRole = roleLabel.split(',')[0].trim();
    const rolePal = getRoleExcelPalette(firstRole);
    const jkShort = formatGenderShort(u.gender);
    const isResigned = Boolean(u.resigned_year && u.resigned_month);
    const statusText = isResigned
      ? `Resign${u.resign_effective_label ? ` (Eff. ${u.resign_effective_label})` : ''}`
      : 'Aktif';
    const fingerText = String(u.finger_id ?? '').trim();
    const joinText = u.join_date ? String(u.join_date).slice(0, 10) : '-';

    row.getCell(1).value = idx + 1;
    row.getCell(2).value = u.name || '-';
    row.getCell(3).value = accountShort || '-';
    row.getCell(4).value = shareEmail;
    row.getCell(5).value = '12345';
    row.getCell(6).value = roleLabel.toUpperCase();
    row.getCell(7).value = (u.jabatan || '').trim() || 'Tanpa Layanan';
    row.getCell(8).value = (u.team_leader || '').trim() || '-';
    row.getCell(9).value = jkShort || '-';
    row.getCell(10).value = /^\d+$/.test(fingerText) ? Number(fingerText) : (fingerText || '-');
    row.getCell(11).value = joinText;
    row.getCell(12).value = statusText;
    row.getCell(13).value = loginUrl
      ? { text: loginUrl, hyperlink: loginUrl }
      : '-';

    const rowBg = idx % 2 === 1 ? 'F8FAFC' : 'FFFFFF';
    styleCell(row.getCell(1), { bg: rowBg, fg: '475569', size: 9.5 });
    styleCell(row.getCell(2), { bg: rowBg, fg: '0F172A', bold: true, size: 10, align: 'left' });
    styleCell(row.getCell(3), { bg: 'EFF6FF', fg: '1D4ED8', bold: true, size: 10, align: 'left' });
    styleCell(row.getCell(4), { bg: rowBg, fg: '334155', size: 9.5, align: 'left' });
    styleCell(row.getCell(5), { bg: 'FEF3C7', fg: '92400E', bold: true, size: 10 });
    styleCell(row.getCell(6), { bg: rolePal.bg, fg: rolePal.fg, bold: true, size: 9.5 });
    styleCell(row.getCell(7), { bg: rowBg, fg: '1E293B', size: 9.5, align: 'left' });
    styleCell(row.getCell(8), { bg: rowBg, fg: '334155', size: 9.5, align: 'left' });
    styleCell(row.getCell(9), {
      bg: jkShort === 'P' ? 'FCE7F3' : (jkShort === 'L' ? 'DBEAFE' : rowBg),
      fg: jkShort === 'P' ? '9D174D' : (jkShort === 'L' ? '1D4ED8' : '64748B'),
      bold: true,
      size: 9.5,
    });
    styleCell(row.getCell(10), { bg: rowBg, fg: '334155', size: 9.5 });
    styleCell(row.getCell(11), { bg: rowBg, fg: '334155', size: 9.5 });
    styleCell(row.getCell(12), {
      bg: isResigned ? 'FEE2E2' : 'DCFCE7',
      fg: isResigned ? 'B91C1C' : '15803D',
      bold: true,
      size: 9.5,
    });
    styleCell(row.getCell(13), { bg: rowBg, fg: '2563EB', size: 9, align: 'left' });
  });

  ws.autoFilter = `A5:${lastLetter}${5 + Math.max(users.length, 1)}`;
  return ws;
}

/**
 * Bangun buffer Excel (.xlsx) berisi daftar akun login Naker untuk dibagikan Admin.
 */
export async function buildUserAccountsWorkbookBuffer({
  users = [],
  scopeLabel = 'Naker Site',
  roleFilter = '',
  layananFilter = '',
  searchQuery = '',
  loginUrl = '',
}) {
  if (!Array.isArray(users) || !users.length) {
    throw new Error('Tidak ada akun user yang cocok untuk diekspor.');
  }

  const workbook = new ExcelJS.Workbook();
  workbook.creator = 'WORKHUB Admin - User Management';
  workbook.created = new Date();

  const resolvedLoginUrl = loginUrl || (typeof window !== 'undefined' ? `${window.location.origin}/login` : '/login');
  const layananLabel = layananFilter === '__GROUP_CSO__'
    ? 'Semua Kanal CSO'
    : (layananFilter === '__GROUP_NON_CSO__'
      ? 'Semua Non-CSO'
      : (layananFilter === '__EMPTY__' ? 'Tanpa Layanan' : (layananFilter || 'Semua Layanan')));
  const roleLabel = roleFilter === '__NONE__' ? 'Tanpa Role' : (roleFilter || 'Semua Role');
  const filterSummary = `Kategori: ${scopeLabel} | Role: ${roleLabel} | Layanan: ${layananLabel} | Pencarian: ${searchQuery || '-'} | Total: ${users.length} Akun | Diekspor: ${new Date().toLocaleString('id-ID')}`;

  const usedSheets = new Set();
  const mainTitle = `DAFTAR AKUN LOGIN NAKER (${scopeLabel.toUpperCase()} — ${roleLabel.toUpperCase()})`;
  buildUserAccountsSheet(workbook, sanitizeSheetName('Daftar Akun', usedSheets, 'AKUN'), {
    users,
    sheetTitle: mainTitle,
    filterSummary,
    loginUrl: resolvedLoginUrl,
  });

  // Buat sheet tambahan per Layanan bila hasil filter memuat >1 layanan agar mudah dibagikan per kanal
  const byLayanan = new Map();
  users.forEach(u => {
    const lay = String(u.jabatan || '').trim() || 'Tanpa Layanan';
    if (!byLayanan.has(lay)) byLayanan.set(lay, []);
    byLayanan.get(lay).push(u);
  });

  if (byLayanan.size > 1) {
    Array.from(byLayanan.keys())
      .sort((a, b) => a.localeCompare(b))
      .forEach(lay => {
        const layUsers = byLayanan.get(lay);
        buildUserAccountsSheet(workbook, sanitizeSheetName(lay, usedSheets, 'LAYANAN'), {
          users: layUsers,
          sheetTitle: `AKUN NAKER LAYANAN ${lay.toUpperCase()}`,
          filterSummary: `Layanan: ${lay} | Total: ${layUsers.length} Akun | Role Filter: ${roleLabel}`,
          loginUrl: resolvedLoginUrl,
        });
      });
  }

  const buffer = await workbook.xlsx.writeBuffer();
  const dateTag = new Date().toISOString().slice(0, 10);
  const roleSlug = roleFilter ? `_${sanitizeFileSlug(roleLabel)}` : '';
  const laySlug = layananFilter ? `_${sanitizeFileSlug(layananLabel)}` : '';
  const filename = `Akun_Naker${roleSlug}${laySlug}_${dateTag}.xlsx`;

  return { buffer, filename };
}

export async function exportUserAccountsExcel(options) {
  const { buffer, filename } = await buildUserAccountsWorkbookBuffer(options);
  triggerDownload(buffer, filename);
  return filename;
}
