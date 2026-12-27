export const THIN_BORDER = {
  top: { style: 'thin', color: { argb: 'FFCBD5E1' } },
  left: { style: 'thin', color: { argb: 'FFCBD5E1' } },
  bottom: { style: 'thin', color: { argb: 'FFCBD5E1' } },
  right: { style: 'thin', color: { argb: 'FFCBD5E1' } },
};

export function colLetter(colIndex) {
  let n = colIndex;
  let str = '';
  while (n > 0) {
    const mod = (n - 1) % 26;
    str = String.fromCharCode(65 + mod) + str;
    n = Math.floor((n - 1) / 26);
  }
  return str;
}

export function sanitizeSheetName(rawName, usedSet, fallbackName = 'SHEET') {
  let base = String(rawName || fallbackName)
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
  if (!base) base = fallbackName;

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

export function sanitizeFileSlug(text, fallback = 'export') {
  return String(text || fallback)
    .trim()
    .replace(/[^a-zA-Z0-9]+/g, '_')
    .replace(/^_+|_+$/g, '')
    .slice(0, 60) || fallback;
}

export function styleCell(cell, opts = {}) {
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

export function triggerDownload(buffer, filename) {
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
