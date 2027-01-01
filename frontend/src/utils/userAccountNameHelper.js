/**
 * Hasilkan username/account standar dari Nama Naker:
 * - 1 kata -> kata tersebut
 * - 2 kata -> depan.belakang
 * - > 2 kata -> depan.belakang
 */
export function generateAccountFromName(fullName) {
  const clean = String(fullName || '').replace(/['’`]/g, '').trim();
  const parts = clean.split(/[^a-zA-Z0-9]+/).filter(Boolean);
  if (parts.length === 0) return '';
  if (parts.length === 1) return parts[0].toLowerCase();
  return `${parts[0]}.${parts[parts.length - 1]}`.toLowerCase();
}

/**
 * Deteksi peran kolom header plottingan secara fleksibel untuk template yang berubah-ubah.
 */
export function detectImportHeaderColumn(rawHeader) {
  const up = String(rawHeader ?? '').replace(/\s+/g, ' ').trim().toUpperCase();
  if (!up) return null;
  if (['NAMA', 'NAME', 'NAMA LENGKAP', 'NAMA NAKER', 'NAMA PEGAWAI', 'NAMA KARYAWAN', 'NAMA AGENT', 'NAMA PETUGAS', 'FULL NAME'].includes(up)) {
    return 'nama';
  }
  if (['LAYANAN', 'JABATAN', 'KANAL', 'DIVISI', 'UNIT', 'BAGIAN', 'PENEMPATAN', 'POSISI', 'BIDANG'].includes(up)) {
    return 'layanan';
  }
  if (['TMT', 'TANGGAL MASUK', 'TGL MASUK', 'JOIN DATE', 'JOIN_DATE', 'MULAI KERJA', 'TANGGAL BERGABUNG', 'TGL BERGABUNG'].includes(up)) {
    return 'join_date';
  }
  return null;
}
