import 'dart:convert';

import 'package:mobile/core/storage/cache_repositories.dart';
import 'package:mobile/core/storage/local_database.dart';

/// Angka Beranda terakhir yang berhasil dimuat dari server, per akun.
/// Dipakai saat offline dan selalu ditampilkan dengan waktu unduhnya.
abstract class DashboardSnapshotStore {
  Future<void> save(String accountKey, Map<String, dynamic> snapshot);
  Future<Map<String, dynamic>?> load(String accountKey);
}

/// Untuk tes dan bila SQLite tidak dipasang.
class MemoryDashboardSnapshotStore implements DashboardSnapshotStore {
  final Map<String, Map<String, dynamic>> saved = {};

  @override
  Future<void> save(String accountKey, Map<String, dynamic> snapshot) async =>
      saved[accountKey] = snapshot;

  @override
  Future<Map<String, dynamic>?> load(String accountKey) async =>
      saved[accountKey];
}

/// Disimpan di `sync_meta` (dipisah per `owner_key`).
class SqliteDashboardSnapshotStore implements DashboardSnapshotStore {
  SqliteDashboardSnapshotStore(this._local);

  final LocalDatabase _local;
  static const _key = 'dashboard.posko';

  @override
  Future<void> save(String accountKey, Map<String, dynamic> snapshot) =>
      SyncMetaRepository(
        _local,
        accountKey,
      ).set(_key, encodeSafeJson(snapshot));

  @override
  Future<Map<String, dynamic>?> load(String accountKey) async {
    final raw = await SyncMetaRepository(_local, accountKey).get(_key);
    if (raw == null) return null;
    final decoded = jsonDecode(raw);
    return decoded is Map ? Map<String, dynamic>.from(decoded) : null;
  }
}
