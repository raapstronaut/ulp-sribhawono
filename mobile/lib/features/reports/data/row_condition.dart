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

  static const noteLabel = 'Catatan';

  /// Batas kolom `notes` server.
  static const notesMaxLength = 2000;

  /// [note]: catatan bebas dari draf versi lama (sebelum ada isian
  /// sebelum/sesudah). Tidak dibuang dan tidak dipecah otomatis menjadi
  /// kondisi, karena isinya tidak bisa dipisahkan dengan pasti.
  static String compose({
    required String before,
    required String after,
    String note = '',
  }) => [
    '$beforeLabel: ${before.trim()}',
    '$afterLabel: ${after.trim()}',
    if (note.trim().isNotEmpty) '$noteLabel: ${note.trim()}',
  ].join('\n');

  /// Galat bila gabungan melebihi batas `notes` server.
  static String? validateTotal({
    required String before,
    required String after,
    String note = '',
  }) {
    final length = compose(before: before, after: after, note: note).length;
    return length > notesMaxLength
        ? 'Kondisi dan catatan terlalu panjang ($length dari maks. '
              '$notesMaxLength karakter). Ringkas catatan lama.'
        : null;
  }
}
