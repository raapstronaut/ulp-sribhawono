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

  /// Rincian kiriman yang belum diterima server, untuk status Beranda.
  Future<OutboxCounts> counts(String accountKey);
}

/// Kiriman belum diterima server: [waiting] akan dikirim otomatis
/// (QUEUED/SENDING), [failed] perlu tindakan petugas (FAILED).
class OutboxCounts {
  const OutboxCounts({this.waiting = 0, this.failed = 0});

  final int waiting;
  final int failed;

  int get total => waiting + failed;
}

/// Belum ada antrean offline (sebelum Tahap 3).
class EmptyOutboxStore implements OutboxStore {
  const EmptyOutboxStore();

  @override
  Future<int> pendingCount(String accountKey) async => 0;

  @override
  Future<OutboxCounts> counts(String accountKey) async => const OutboxCounts();
}

/// Outbox di memori, untuk tes: `{accountKey: jumlah}`.
class MemoryOutboxStore implements OutboxStore {
  MemoryOutboxStore([Map<String, int>? pending]) : pending = {...?pending};

  final Map<String, int> pending;

  @override
  Future<int> pendingCount(String accountKey) async => pending[accountKey] ?? 0;

  /// `{accountKey: jumlah gagal}`; dihitung di dalam [pending].
  final Map<String, int> failed = {};

  @override
  Future<OutboxCounts> counts(String accountKey) async {
    final failedCount = failed[accountKey] ?? 0;
    return OutboxCounts(
      waiting: (pending[accountKey] ?? 0) - failedCount,
      failed: failedCount,
    );
  }
}
