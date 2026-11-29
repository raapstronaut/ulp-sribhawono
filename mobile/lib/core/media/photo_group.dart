/// Kelompok foto sesuai field multipart di API Laravel.
enum PhotoGroup {
  /// `photos_before[]`: kondisi sebelum pekerjaan.
  before('BEFORE', 'Foto Before', 'Kondisi sebelum pekerjaan', 'photos_before'),

  /// `photos_after[]`: kondisi setelah pekerjaan.
  after('AFTER', 'Foto After', 'Kondisi setelah pekerjaan', 'photos_after'),

  /// `photos_evidence[]`: bukti, mis. APKUK sudah lengkap.
  evidence(
    'BUKTI',
    'Foto bukti',
    'Bukti kondisi di lapangan',
    'photos_evidence',
  ),

  /// `photos[]`: foto temuan PASILA (satu temuan per kiriman).
  finding('TEMUAN', 'Foto temuan', 'Kondisi temuan di titik ini', 'photos');

  const PhotoGroup(this.code, this.label, this.hint, this.apiField);

  /// Kode di nama file dan manifest.
  final String code;
  final String label;
  final String hint;

  /// Nama field array multipart (tanpa `[i]`).
  final String apiField;

  static PhotoGroup? fromCode(String? code) {
    for (final group in values) {
      if (group.code == code) return group;
    }
    return null;
  }
}
