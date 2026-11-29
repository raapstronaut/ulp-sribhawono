/// Antrean laporan offline (outbox) per akun.
///
/// Aturan yang berlaku untuk semua implementasi:
/// - Item milik satu akun hanya terlihat dan dikirim untuk akun itu
///   ([accountKey] = id akun server). Akun lain tidak bisa membacanya.
/// - Logout, token kedaluwarsa, akun nonaktif, atau login akun lain
///   **tidak menghapus** item yang belum terkirim. Item baru dihapus setelah
///   server membalas 2xx (lihat MOBILE_API_GUIDE §8).
///
/// Implementasi aplikasi: `SqliteOutboxStore` (outbox_repository.dart).
/// [EmptyOutboxStore] hanya untuk tes yang tidak memakai outbox.
abstract class OutboxStore {
  /// Jumlah laporan milik [accountKey] yang belum diterima server.
  Future<int> pendingCount(String accountKey);
}

/// Belum ada antrean offline (sebelum Tahap 3).
class EmptyOutboxStore implements OutboxStore {
  const EmptyOutboxStore();

  @override
  Future<int> pendingCount(String accountKey) async => 0;
}

/// Outbox di memori, untuk tes: `{accountKey: jumlah}`.
class MemoryOutboxStore implements OutboxStore {
  MemoryOutboxStore([Map<String, int>? pending]) : pending = {...?pending};

  final Map<String, int> pending;

  @override
  Future<int> pendingCount(String accountKey) async => pending[accountKey] ?? 0;
}
