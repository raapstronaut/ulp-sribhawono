import 'dart:convert';
import 'dart:math';

import 'package:sqflite/sqflite.dart';

import 'package:mobile/core/storage/local_schema.dart';

/// Database tidak bisa dibuka dengan aman (mis. dibuat versi aplikasi yang
/// lebih baru). Data lama **tidak** dihapus.
class LocalSchemaException implements Exception {
  const LocalSchemaException(this.message);
  final String message;
  @override
  String toString() => message;
}

/// Data yang hendak disimpan berisi rahasia (token/password).
class LocalSecretException implements Exception {
  const LocalSecretException(this.key);
  final String key;
  @override
  String toString() => 'Data lokal tidak boleh berisi "$key".';
}

/// Satu file SQLite untuk aplikasi, dibuka sekali (lazy).
///
/// - Versi skema memakai `PRAGMA user_version`; migrasi dijalankan sqflite
///   di dalam transaksi, jadi migrasi yang gagal tidak meninggalkan skema
///   setengah jadi dan versi tidak naik.
/// - Turun versi (aplikasi lama membuka DB baru) ditolak tanpa menghapus.
/// - Foreign key aktif.
class LocalDatabase {
  LocalDatabase({this.dbFactory, this.dbPath, List<LocalMigration>? migrations})
    : _migrations = migrations ?? LocalSchema.migrations;

  static const fileName = 'ulp_lapangan.db';

  /// Null = sqflite bawaan (Android). Tes memakai FFI.
  final DatabaseFactory? dbFactory;

  /// Null = folder database aplikasi + [fileName].
  final String? dbPath;
  final List<LocalMigration> _migrations;
  Future<Database>? _db;

  int get schemaVersion => _migrations.length;

  Future<Database> get database => _db ??= _open().catchError((Object e) {
    _db = null; // boleh dicoba lagi
    throw e;
  });

  Future<Database> _open() async {
    final factory = dbFactory ?? databaseFactory;
    final path = dbPath ?? '${await factory.getDatabasesPath()}/$fileName';
    return factory.openDatabase(
      path,
      options: OpenDatabaseOptions(
        version: schemaVersion,
        onConfigure: (db) => db.execute('PRAGMA foreign_keys = ON'),
        onCreate: (db, version) => _migrate(db, 0, version),
        onUpgrade: _migrate,
        onDowngrade: (db, from, to) => throw LocalSchemaException(
          'Data lokal dibuat versi aplikasi yang lebih baru (skema $from, '
          'aplikasi ini $to). Pasang versi aplikasi terbaru.',
        ),
      ),
    );
  }

  Future<void> _migrate(Database db, int from, int to) async {
    for (var version = from; version < to; version++) {
      await _migrations[version](db);
    }
  }

  Future<void> close() async {
    final db = _db;
    _db = null;
    if (db != null) await (await db).close();
  }
}

/// Waktu sebagai teks ISO UTC (urutan teks = urutan waktu).
String isoUtc(DateTime time) => time.toUtc().toIso8601String();

DateTime? parseIso(Object? value) =>
    value == null ? null : DateTime.tryParse(value.toString())?.toUtc();

const _secretKeys = {'token', 'password', 'authorization', 'access_token'};

/// JSON untuk disimpan, setelah memastikan tidak ada kunci rahasia di
/// tingkat mana pun. Token tetap hanya di secure storage.
String encodeSafeJson(Object? value) {
  void check(Object? node) {
    if (node is Map) {
      for (final entry in node.entries) {
        final key = entry.key.toString().toLowerCase();
        if (_secretKeys.contains(key)) throw LocalSecretException(key);
        check(entry.value);
      }
    } else if (node is List) {
      node.forEach(check);
    }
  }

  check(value);
  return jsonEncode(value);
}

final _random = Random.secure();

/// UUID v4 untuk `client_request_id`.
String newClientRequestId() {
  final bytes = List<int>.generate(16, (_) => _random.nextInt(256));
  bytes[6] = (bytes[6] & 0x0f) | 0x40;
  bytes[8] = (bytes[8] & 0x3f) | 0x80;
  final hex = bytes.map((b) => b.toRadixString(16).padLeft(2, '0')).join();
  return '${hex.substring(0, 8)}-${hex.substring(8, 12)}-'
      '${hex.substring(12, 16)}-${hex.substring(16, 20)}-${hex.substring(20)}';
}
