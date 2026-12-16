/// Observasi vegetasi pada laporan ROW `PEKERJAAN_SELESAI` (WP-05).
///
/// Yang dicatat hanya kondisi aktual hasil pengamatan petugas: teks
/// kondisi dan jarak ukur dengan satuan. Aplikasi tidak menentukan batas
/// jarak aman, laju pertumbuhan, DT8, tanggal bahaya, atau klasifikasi
/// risiko; semua itu bukan tanggung jawab form.
class VegetationReport {
  const VegetationReport({
    required this.conditionNote,
    required this.distanceValue,
    required this.distanceUnit,
    this.idPohon = '',
    this.idPohonRequired = false,
  });

  /// Kondisi pohon setelah pekerjaan (teks bebas, maks. 2000).
  final String conditionNote;

  /// Angka mentah dari petugas (koma atau titik); disimpan apa adanya.
  final String distanceValue;

  /// `M` atau `CM`.
  final String? distanceUnit;

  /// ID POHON; boleh kosong bila WO bertarget pohon (server memakai ID
  /// target). Wajib bila WO bertarget lokasi temuan.
  final String idPohon;

  /// WP-09A B2: server menyatakan target WO adalah lokasi, jadi ID POHON
  /// wajib diisi sebelum kiriman dibekukan di outbox.
  final bool idPohonRequired;

  static const units = ['M', 'CM'];

  /// Versi kontrak yang dikirim. Dengan `1`, kondisi, jarak, dan satuan
  /// wajib; server lama/tanpa flag tetap menerima field ini.
  static const contractVersion = 1;

  static final _distancePattern = RegExp(r'^\d+([.,]\d{1,3})?$');

  /// Galat per field (kunci = nama field API), kosong bila sah.
  Map<String, String> validate() {
    final errors = <String, String>{};
    if (conditionNote.trim().isEmpty) {
      errors['vegetation_condition_note'] = 'Kondisi pohon wajib diisi.';
    } else if (conditionNote.trim().length > 2000) {
      errors['vegetation_condition_note'] = 'Kondisi maksimal 2000 karakter.';
    }
    final raw = distanceValue.trim();
    if (raw.isEmpty) {
      errors['vegetation_distance_value'] = 'Jarak hasil ukur wajib diisi.';
    } else if (raw.length > 32 || !_distancePattern.hasMatch(raw)) {
      errors['vegetation_distance_value'] =
          'Isi angka positif, maksimal 3 desimal (mis. 2,5).';
    } else if ((double.tryParse(raw.replaceAll(',', '.')) ?? 0) <= 0) {
      errors['vegetation_distance_value'] = 'Jarak harus lebih dari nol.';
    }
    if (distanceUnit == null || !units.contains(distanceUnit)) {
      errors['vegetation_distance_unit'] = 'Pilih satuan M atau CM.';
    }
    if (idPohonRequired && idPohon.trim().isEmpty) {
      errors['vegetation_id_pohon'] =
          'ID POHON wajib diisi untuk target lokasi.';
    } else if (idPohon.trim().length > 64) {
      errors['vegetation_id_pohon'] = 'ID POHON maksimal 64 karakter.';
    }
    return errors;
  }

  Map<String, dynamic> toPayload() => {
    'vegetation_contract': contractVersion,
    if (idPohon.trim().isNotEmpty) 'vegetation_id_pohon': idPohon.trim(),
    'vegetation_condition_note': conditionNote.trim(),
    // Nilai mentah apa adanya (server menyimpan teks asli petugas).
    'vegetation_distance_value': distanceValue.trim(),
    'vegetation_distance_unit': distanceUnit,
  };

  /// Terjemahan galat 422/503 vegetasi dari server.
  static String? serverMessage(String? code) => switch (code) {
    'VEGETATION_SCHEMA_UNAVAILABLE' =>
      'Server belum siap menyimpan observasi vegetasi. Kiriman tetap '
          'tersimpan dan dicoba lagi nanti.',
    _ => null,
  };
}
