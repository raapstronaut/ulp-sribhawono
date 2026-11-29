/// Role tim lapangan yang boleh memakai aplikasi Android.
///
/// Nilainya SELALU dibaca dari respons server (`account.role` pada
/// `auth/login` dan `me`). Aplikasi tidak pernah meminta atau mengirim role.
/// ADMIN sengaja tidak ada di sini: ADMIN hanya memakai Web Admin.
enum FieldRole {
  posko('POSKO', 'Tim POSKO'),
  harsus('HARSUS', 'Tim HARSUS'),
  inspeksi('INSPEKSI', 'Tim INSPEKSI'),
  row('ROW', 'Tim ROW');

  const FieldRole(this.apiValue, this.label);

  /// Nilai `role` di API Laravel.
  final String apiValue;

  /// Label untuk tampilan.
  final String label;

  /// `null` untuk ADMIN, role kosong, atau nilai yang tidak dikenal.
  static FieldRole? fromApi(Object? value) {
    for (final role in values) {
      if (role.apiValue == value) return role;
    }
    return null;
  }
}
