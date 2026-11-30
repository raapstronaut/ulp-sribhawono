import 'dart:convert';

import 'package:sqflite/sqflite.dart';

import 'package:mobile/core/storage/local_database.dart';

/// Cache WO yang sudah diunduh, per akun. Disimpan sebagai JSON respons
/// `work-feed` / `work-orders/{id}`, bukan tabel WO lengkap.
class WorkOrderCacheRepository {
  WorkOrderCacheRepository(this._local, this.ownerKey);

  final LocalDatabase _local;
  final String ownerKey;

  /// Ganti isi satu cakupan (`active`/`history`) dengan hasil server
  /// terbaru. WO yang tidak lagi ada di cakupan itu dibuang; detail yang
  /// sudah diunduh dipertahankan untuk WO yang masih ada.
  Future<void> replaceFeed(
    String scope,
    List<Map<String, dynamic>> items, {
    required DateTime fetchedAt,
  }) async {
    if (scope != 'active' && scope != 'history') {
      throw ArgumentError.value(scope, 'scope');
    }
    final db = await _local.database;
    await db.transaction((txn) async {
      final ids = [for (final item in items) item['id'].toString()];
      await txn.delete(
        'work_order_cache',
        where:
            'owner_key = ? AND scope = ?'
            '${ids.isEmpty ? '' : ' AND id NOT IN (${List.filled(ids.length, '?').join(',')})'}',
        whereArgs: [ownerKey, scope, ...ids],
      );
      for (final (index, item) in items.indexed) {
        final summary = encodeSafeJson(item);
        final updated = await txn.update(
          'work_order_cache',
          {
            'scope': scope,
            'sort_index': index,
            'summary_json': summary,
            'fetched_at': isoUtc(fetchedAt),
          },
          where: 'owner_key = ? AND id = ?',
          whereArgs: [ownerKey, ids[index]],
        );
        if (updated == 0) {
          await txn.insert('work_order_cache', {
            'owner_key': ownerKey,
            'id': ids[index],
            'scope': scope,
            'sort_index': index,
            'summary_json': summary,
            'fetched_at': isoUtc(fetchedAt),
          });
        }
      }
      await _setMeta(
        txn,
        ownerKey,
        'feed.$scope.fetched_at',
        isoUtc(fetchedAt),
      );
    });
  }

  /// Tambahkan halaman berikutnya (`page` ≥ 2) tanpa membuang halaman
  /// sebelumnya. [startIndex] = posisi item pertama di daftar server.
  Future<void> appendFeedPage(
    String scope,
    List<Map<String, dynamic>> items, {
    required int startIndex,
    required DateTime fetchedAt,
  }) async {
    if (scope != 'active' && scope != 'history') {
      throw ArgumentError.value(scope, 'scope');
    }
    final db = await _local.database;
    await db.transaction((txn) async {
      for (final (offset, item) in items.indexed) {
        final id = item['id'].toString();
        final values = {
          'scope': scope,
          'sort_index': startIndex + offset,
          'summary_json': encodeSafeJson(item),
          'fetched_at': isoUtc(fetchedAt),
        };
        final updated = await txn.update(
          'work_order_cache',
          values,
          where: 'owner_key = ? AND id = ?',
          whereArgs: [ownerKey, id],
        );
        if (updated == 0) {
          await txn.insert('work_order_cache', {
            'owner_key': ownerKey,
            'id': id,
            ...values,
          });
        }
      }
    });
  }

  /// Daftar WO tersimpan untuk [scope], urut seperti dari server.
  Future<List<Map<String, dynamic>>> feed(String scope) async {
    final db = await _local.database;
    final rows = await db.query(
      'work_order_cache',
      columns: ['summary_json'],
      where: 'owner_key = ? AND scope = ?',
      whereArgs: [ownerKey, scope],
      orderBy: 'sort_index',
    );
    return [
      for (final row in rows)
        jsonDecode(row['summary_json']! as String) as Map<String, dynamic>,
    ];
  }

  /// Simpan detail WO. Bila WO belum ada di cache daftar dan [scope]
  /// diberikan, baris baru dibuat (ringkasan = detail).
  Future<void> saveDetail(
    String id,
    Map<String, dynamic> detail, {
    required DateTime fetchedAt,
    String? scope,
  }) async {
    final db = await _local.database;
    final encoded = encodeSafeJson(detail);
    final updated = await db.update(
      'work_order_cache',
      {'detail_json': encoded, 'detail_fetched_at': isoUtc(fetchedAt)},
      where: 'owner_key = ? AND id = ?',
      whereArgs: [ownerKey, id],
    );
    if (updated == 0 && (scope == 'active' || scope == 'history')) {
      await db.insert('work_order_cache', {
        'owner_key': ownerKey,
        'id': id,
        'scope': scope,
        // Di akhir daftar sampai daftar dimuat ulang dari server.
        'sort_index': 1 << 30,
        'summary_json': encoded,
        'fetched_at': isoUtc(fetchedAt),
        'detail_json': encoded,
        'detail_fetched_at': isoUtc(fetchedAt),
      });
    }
  }

  Future<DateTime?> detailFetchedAt(String id) async {
    final db = await _local.database;
    final rows = await db.query(
      'work_order_cache',
      columns: ['detail_fetched_at'],
      where: 'owner_key = ? AND id = ?',
      whereArgs: [ownerKey, id],
    );
    return parseIso(rows.firstOrNull?['detail_fetched_at'] as String?);
  }

  /// Detail tersimpan, atau null bila belum pernah diunduh / WO tidak
  /// ada di cache akun ini.
  Future<Map<String, dynamic>?> detail(String id) async {
    final db = await _local.database;
    final rows = await db.query(
      'work_order_cache',
      columns: ['detail_json'],
      where: 'owner_key = ? AND id = ?',
      whereArgs: [ownerKey, id],
    );
    final raw = rows.firstOrNull?['detail_json'];
    return raw == null
        ? null
        : jsonDecode(raw as String) as Map<String, dynamic>;
  }

  Future<DateTime?> lastFetchedAt(String scope) async => parseIso(
    await _getMeta(await _local.database, ownerKey, 'feed.$scope.fetched_at'),
  );

  Future<void> clear() async {
    final db = await _local.database;
    await db.delete(
      'work_order_cache',
      where: 'owner_key = ?',
      whereArgs: [ownerKey],
    );
  }
}

/// Data referensi dari `GET /bootstrap` (petugas, kode dropdown, shift,
/// penyulang, ...), dipakai form saat offline.
class ReferenceCacheRepository {
  ReferenceCacheRepository(this._local, this.ownerKey);

  final LocalDatabase _local;
  final String ownerKey;

  /// Bagian bootstrap yang disimpan. Bagian lain diabaikan.
  static const kinds = [
    'team',
    'personnel',
    'reference_codes',
    'issue_types',
    'shifts',
    'current_shift',
    'penyulangs',
    'posko_crews',
    'account_personnel',
  ];

  Future<void> saveBootstrap(
    Map<String, dynamic> bootstrap, {
    required DateTime fetchedAt,
  }) async {
    final db = await _local.database;
    await db.transaction((txn) async {
      for (final kind in kinds) {
        if (!bootstrap.containsKey(kind)) continue;
        await txn.insert('reference_cache', {
          'owner_key': ownerKey,
          'kind': kind,
          'json': encodeSafeJson(bootstrap[kind]),
          'fetched_at': isoUtc(fetchedAt),
        }, conflictAlgorithm: ConflictAlgorithm.replace);
      }
      await _setMeta(txn, ownerKey, 'bootstrap.fetched_at', isoUtc(fetchedAt));
    });
  }

  Future<Object?> get(String kind) async {
    final db = await _local.database;
    final rows = await db.query(
      'reference_cache',
      columns: ['json'],
      where: 'owner_key = ? AND kind = ?',
      whereArgs: [ownerKey, kind],
    );
    final raw = rows.firstOrNull?['json'];
    return raw == null ? null : jsonDecode(raw as String);
  }

  /// Bootstrap yang tersusun ulang dari cache (hanya bagian tersimpan).
  Future<Map<String, dynamic>> bootstrap() async {
    final db = await _local.database;
    final rows = await db.query(
      'reference_cache',
      where: 'owner_key = ?',
      whereArgs: [ownerKey],
    );
    return {
      for (final row in rows)
        row['kind']! as String: jsonDecode(row['json']! as String),
    };
  }

  /// Pilihan dropdown satu kategori, mis. `RESCHEDULE_REASON`.
  Future<List<Map<String, dynamic>>> referenceCodes(String category) async {
    final codes = await get('reference_codes');
    final list = codes is Map ? codes[category] : null;
    return list is List ? list.whereType<Map<String, dynamic>>().toList() : [];
  }

  Future<List<Map<String, dynamic>>> personnel() async {
    final list = await get('personnel');
    return list is List ? list.whereType<Map<String, dynamic>>().toList() : [];
  }

  Future<DateTime?> lastFetchedAt() async => parseIso(
    await _getMeta(await _local.database, ownerKey, 'bootstrap.fetched_at'),
  );
}

/// Status dan waktu sinkronisasi per akun (key/value).
class SyncMetaRepository {
  SyncMetaRepository(this._local, this.ownerKey);

  final LocalDatabase _local;
  final String ownerKey;

  Future<void> set(String key, String value) async =>
      _setMeta(await _local.database, ownerKey, key, value);

  Future<String?> get(String key) async =>
      _getMeta(await _local.database, ownerKey, key);

  Future<void> setTime(String key, DateTime time) => set(key, isoUtc(time));

  Future<DateTime?> getTime(String key) async => parseIso(await get(key));
}

Future<void> _setMeta(
  DatabaseExecutor db,
  String ownerKey,
  String key,
  String value,
) => db.insert('sync_meta', {
  'owner_key': ownerKey,
  'key': key,
  'value': value,
  'updated_at': isoUtc(DateTime.now()),
}, conflictAlgorithm: ConflictAlgorithm.replace);

Future<String?> _getMeta(
  DatabaseExecutor db,
  String ownerKey,
  String key,
) async {
  final rows = await db.query(
    'sync_meta',
    columns: ['value'],
    where: 'owner_key = ? AND key = ?',
    whereArgs: [ownerKey, key],
  );
  return rows.firstOrNull?['value'] as String?;
}
