/// Laporan kondisi pekerjaan ROW (RABAS/PANGKAS/TEBANG): kondisi vegetasi
/// sebelum dan sesudah tindakan.
///
/// API laporan WO hanya punya satu kolom `notes` (maks. 2000 karakter),
/// jadi keduanya dikirim berlabel di kolom itu agar Admin membaca kondisi
/// sebelum dan sesudah secara terpisah. Foto BEFORE/AFTER tetap wajib
/// (aturan `PEKERJAAN_SELESAI`).
class RowCondition {
  const RowCondition._();

  static const minLength = 5;

  /// Batas tiap isian; jumlah dengan label tetap di bawah 2000 karakter.
  static const maxLength = 950;

  static const beforeLabel = 'Kondisi sebelum';
  static const afterLabel = 'Kondisi sesudah';

  static String? validate(String value, String label) {
    final text = value.trim();
    if (text.length < minLength) {
      return '$label wajib diisi (minimal $minLength karakter).';
    }
    if (text.length > maxLength) {
      return '$label maksimal $maxLength karakter.';
    }
    return null;
  }

  static String compose({required String before, required String after}) =>
      '$beforeLabel: ${before.trim()}\n$afterLabel: ${after.trim()}';
}
