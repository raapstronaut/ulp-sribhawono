/// Tempat menyimpan sesi login di perangkat, sebagai data JSON.
///
/// `core/` tidak mengenal model fitur; pemanggil (fitur auth) yang
/// mengubah sesi ke/dari JSON.
///
/// Tahap 1: hanya di memori, jadi perilaku sama seperti sebelumnya
/// (menutup aplikasi berarti login ulang). Tahap 2 menggantinya dengan
/// penyimpanan terenkripsi (Android Keystore) tanpa mengubah pemanggil.
abstract class SessionStore {
  Future<Map<String, dynamic>?> read();
  Future<void> save(Map<String, dynamic> session);
  Future<void> clear();
}

class MemorySessionStore implements SessionStore {
  Map<String, dynamic>? _session;

  @override
  Future<Map<String, dynamic>?> read() async => _session;

  @override
  Future<void> save(Map<String, dynamic> session) async => _session = session;

  @override
  Future<void> clear() async => _session = null;
}
