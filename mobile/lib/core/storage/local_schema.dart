import 'package:sqflite/sqflite.dart';

/// Satu langkah migrasi skema lokal: dari versi `n` ke `n + 1`.
typedef LocalMigration = Future<void> Function(DatabaseExecutor db);

/// Skema SQLite aplikasi lapangan (`docs/OFFLINE_SYNC_SPEC.md`).
///
/// Prinsip:
/// - **Bukan replika PostgreSQL.** Hanya cache ringan (WO yang sudah diunduh,
///   data awal `bootstrap`), draf, outbox, referensi foto, dan metadata
///   sinkronisasi. Data server disimpan sebagai JSON respons apa adanya.
/// - **Dipisah per akun:** setiap baris membawa `owner_key`
///   (`FieldSession.accountKey`); semua query wajib menyaringnya.
/// - **Tanpa token/password.** Token Sanctum hanya di secure storage.
/// - **Outbox tidak bisa dihapus selama belum diterima server** (trigger).
///
/// Aturan migrasi: tambahkan fungsi baru di akhir [migrations], jangan
/// mengubah langkah yang sudah dirilis. Versi skema = panjang daftar.
abstract final class LocalSchema {
  static const List<LocalMigration> migrations = [_v1, _v2, _v3];

  static int get version => migrations.length;
}

/// Status outbox (spec §3) plus SUPERSEDED (diganti kiriman perbaikan).
const outboxStates = [
  'QUEUED',
  'SENDING',
  'ACKNOWLEDGED',
  'RETRYABLE_ERROR',
  'ACTION_REQUIRED',
  'REJECTED_VALIDATION',
  'SUPERSEDED',
];

/// v2: metadata respons server saat kiriman diterima (mis. `warnings`
/// penutupan PASILA), agar peringatan dari kiriman offline tetap bisa
/// ditampilkan setelah terkirim.
Future<void> _v2(DatabaseExecutor db) async {
  await db.execute('ALTER TABLE outbox ADD COLUMN response_meta_json TEXT');
}

/// v3 records ambiguous delivery separately while retaining the frozen row.
/// Keeping the legacy CHECK state values avoids a table rebuild of field data.
Future<void> _v3(DatabaseExecutor db) async {
  await db.execute(
    'ALTER TABLE outbox ADD COLUMN uncertain INTEGER NOT NULL DEFAULT 0',
  );
  await db.execute(
    'ALTER TABLE outbox ADD COLUMN reconcile_attempts INTEGER NOT NULL DEFAULT 0',
  );
  await db.execute('ALTER TABLE outbox ADD COLUMN next_reconcile_at TEXT');
  await db.execute('ALTER TABLE outbox ADD COLUMN last_attempt_at TEXT');
  await db.execute(
    'ALTER TABLE outbox ADD COLUMN needs_admin INTEGER NOT NULL DEFAULT 0',
  );
}

Future<void> _v1(DatabaseExecutor db) async {
  final states = outboxStates.map((s) => "'$s'").join(',');
  final statements = [
    // Cache WO: daftar & detail yang sudah diunduh, JSON respons server.
    '''
    CREATE TABLE work_order_cache (
      owner_key TEXT NOT NULL,
      id TEXT NOT NULL,
      scope TEXT NOT NULL CHECK (scope IN ('active', 'history')),
      sort_index INTEGER NOT NULL,
      summary_json TEXT NOT NULL,
      detail_json TEXT,
      fetched_at TEXT NOT NULL,
      detail_fetched_at TEXT,
      PRIMARY KEY (owner_key, id)
    )''',
    'CREATE INDEX idx_wo_cache_scope ON work_order_cache (owner_key, scope, sort_index)',
    // Data referensi dari bootstrap: tim, petugas, kode dropdown, shift, ...
    '''
    CREATE TABLE reference_cache (
      owner_key TEXT NOT NULL,
      kind TEXT NOT NULL,
      json TEXT NOT NULL,
      fetched_at TEXT NOT NULL,
      PRIMARY KEY (owner_key, kind)
    )''',
    // Form yang belum dikirim (isian; foto draf ada di PhotoStore).
    '''
    CREATE TABLE drafts (
      owner_key TEXT NOT NULL,
      draft_key TEXT NOT NULL,
      kind TEXT NOT NULL,
      work_order_id TEXT,
      form_version INTEGER NOT NULL,
      payload_json TEXT NOT NULL,
      created_at TEXT NOT NULL,
      updated_at TEXT NOT NULL,
      PRIMARY KEY (owner_key, draft_key)
    )''',
    // Kiriman yang sudah di-SUBMIT: payload beku + kunci idempoten.
    '''
    CREATE TABLE outbox (
      id INTEGER PRIMARY KEY AUTOINCREMENT,
      owner_key TEXT NOT NULL,
      client_request_id TEXT NOT NULL UNIQUE,
      kind TEXT NOT NULL,
      method TEXT NOT NULL CHECK (method IN ('POST')),
      path TEXT NOT NULL,
      payload_json TEXT NOT NULL,
      form_version INTEGER NOT NULL,
      draft_key TEXT,
      group_key TEXT,
      depends_on INTEGER REFERENCES outbox (id),
      superseded_by INTEGER REFERENCES outbox (id),
      state TEXT NOT NULL CHECK (state IN ($states)),
      attempts INTEGER NOT NULL DEFAULT 0,
      next_attempt_at TEXT,
      last_status_code INTEGER,
      last_error TEXT,
      field_errors_json TEXT,
      server_id TEXT,
      created_at TEXT NOT NULL,
      updated_at TEXT NOT NULL,
      acknowledged_at TEXT
    )''',
    'CREATE INDEX idx_outbox_owner_state ON outbox (owner_key, state, id)',
    'CREATE INDEX idx_outbox_group ON outbox (owner_key, group_key, id)',
    // Pengaman terakhir: kiriman belum diterima server tidak bisa dihapus.
    '''
    CREATE TRIGGER outbox_keep_unsent BEFORE DELETE ON outbox
    WHEN OLD.state NOT IN ('ACKNOWLEDGED', 'SUPERSEDED')
    BEGIN
      SELECT RAISE(ABORT, 'Kiriman outbox belum diterima server tidak boleh dihapus');
    END''',
    // Referensi file foto yang terikat ke satu kiriman outbox.
    '''
    CREATE TABLE media (
      id INTEGER PRIMARY KEY AUTOINCREMENT,
      owner_key TEXT NOT NULL,
      outbox_id INTEGER NOT NULL REFERENCES outbox (id) ON DELETE CASCADE,
      field TEXT NOT NULL,
      path TEXT NOT NULL,
      sha256 TEXT NOT NULL,
      size_bytes INTEGER NOT NULL,
      captured_at TEXT NOT NULL,
      UNIQUE (outbox_id, field)
    )''',
    'CREATE INDEX idx_media_outbox ON media (outbox_id)',
    // Status & waktu sinkronisasi per akun.
    '''
    CREATE TABLE sync_meta (
      owner_key TEXT NOT NULL,
      key TEXT NOT NULL,
      value TEXT NOT NULL,
      updated_at TEXT NOT NULL,
      PRIMARY KEY (owner_key, key)
    )''',
  ];
  for (final sql in statements) {
    await db.execute(sql);
  }
}
