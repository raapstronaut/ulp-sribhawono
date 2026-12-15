import 'dart:convert';
import 'dart:math';

import 'package:sqflite/sqflite.dart';

import 'package:mobile/core/storage/local_database.dart';
import 'package:mobile/core/storage/outbox_store.dart';

/// Status kiriman (spec §3).
enum OutboxState {
  /// Tersimpan di HP, menunggu kirim.
  queued('QUEUED', 'Tersimpan di HP — menunggu kirim'),

  /// Worker sedang mengirim.
  sending('SENDING', 'Mengirim ke server'),

  /// Server membalas 2xx (termasuk `idempotent_replay`).
  acknowledged('ACKNOWLEDGED', 'Terkirim ke server'),

  /// Jaringan/timeout/5xx/429: dicoba lagi otomatis.
  retryableError('RETRYABLE_ERROR', 'Menunggu jaringan / mencoba lagi'),

  /// 401/403/404/409: perlu tindakan, lalu Kirim Ulang.
  actionRequired('ACTION_REQUIRED', 'Gagal — ketuk Kirim Ulang'),

  /// 422: isian perlu diperbaiki (kiriman baru, kunci baru).
  rejectedValidation('REJECTED_VALIDATION', 'Perlu perbaikan sesuai pesan'),

  /// Diganti kiriman hasil perbaikan; tidak dikirim lagi.
  superseded('SUPERSEDED', 'Diganti kiriman perbaikan');

  const OutboxState(this.code, this.label);
  final String code;
  final String label;

  static OutboxState fromCode(String code) =>
      values.firstWhere((s) => s.code == code);

  /// Masih menjadi tanggungan HP (belum selesai di server).
  bool get isPending => this != acknowledged && this != superseded;

  /// Status sederhana untuk petugas (QUEUED / SENDING / SYNCED / FAILED).
  SubmissionStatus get submissionStatus => switch (this) {
    queued || retryableError => SubmissionStatus.queued,
    sending => SubmissionStatus.sending,
    acknowledged => SubmissionStatus.synced,
    actionRequired ||
    rejectedValidation ||
    superseded => SubmissionStatus.failed,
  };
}

/// Empat status yang dilihat petugas.
enum SubmissionStatus {
  /// Tersimpan di HP, dikirim otomatis saat ada sinyal.
  queued('QUEUED', 'Tersimpan di HP'),

  /// Sedang dikirim ke server.
  sending('SENDING', 'Mengirim'),

  /// Diterima server.
  synced('SYNCED', 'Diterima server'),

  /// Perlu tindakan; laporan tetap tersimpan di HP.
  failed('FAILED', 'Gagal — tetap tersimpan');

  const SubmissionStatus(this.code, this.label);
  final String code;
  final String label;
}

/// Referensi foto yang terikat ke kiriman (file tidak disalin ke DB).
class MediaRef {
  const MediaRef({
    required this.field,
    required this.path,
    required this.sha256,
    required this.sizeBytes,
    required this.capturedAt,
  });

  /// Field multipart lengkap, mis. `photos_before[0]`.
  final String field;
  final String path;

  /// Untuk memastikan file yang dikirim ulang sama persis.
  final String sha256;
  final int sizeBytes;
  final DateTime capturedAt;
}

/// Kiriman baru yang akan dibekukan ke outbox.
class NewSubmission {
  const NewSubmission({
    required this.kind,
    required this.path,
    required this.payload,
    required this.formVersion,
    this.media = const [],
    this.clientRequestId,
    this.draftKey,
    this.groupKey,
    this.dependsOn,
  });

  /// Mis. `WO_REPORT`, `PASILA_FINDING`, `PASILA_CLOSE`.
  final String kind;

  /// Path API relatif, mis. `work-orders/<id>/reports`.
  final String path;

  /// Field non-file. `client_request_id` ditambahkan otomatis.
  final Map<String, dynamic> payload;
  final int formVersion;
  final List<MediaRef> media;

  /// Null = dibuat baru (UUID v4).
  final String? clientRequestId;

  /// Draf yang dihapus dalam transaksi yang sama.
  final String? draftKey;

  /// Kiriman dengan [groupKey] sama dikirim berurutan (mis. sesi PASILA:
  /// temuan sebelum penutupan).
  final String? groupKey;

  /// Kiriman lain yang harus diterima server lebih dulu.
  final int? dependsOn;
}

class OutboxEntry {
  const OutboxEntry({
    required this.id,
    required this.clientRequestId,
    required this.kind,
    required this.path,
    required this.payload,
    required this.formVersion,
    required this.state,
    required this.attempts,
    required this.createdAt,
    required this.media,
    this.groupKey,
    this.dependsOn,
    this.nextAttemptAt,
    this.lastStatusCode,
    this.lastError,
    this.fieldErrors = const {},
    this.serverId,
    this.acknowledgedAt,
    this.responseMeta = const {},
    this.uncertain = false,
    this.reconcileAttempts = 0,
    this.nextReconcileAt,
    this.lastAttemptAt,
    this.needsAdmin = false,
  });

  final int id;
  final String clientRequestId;
  final String kind;
  final String path;
  final Map<String, dynamic> payload;
  final int formVersion;
  final OutboxState state;
  final int attempts;
  final DateTime createdAt;
  final List<MediaRef> media;
  final String? groupKey;
  final int? dependsOn;
  final DateTime? nextAttemptAt;
  final int? lastStatusCode;
  final String? lastError;
  final Map<String, dynamic> fieldErrors;
  final String? serverId;

  /// `meta` respons server yang disimpan saat diterima (mis. `warnings`).
  final Map<String, dynamic> responseMeta;
  final DateTime? acknowledgedAt;
  final bool uncertain;
  final int reconcileAttempts;
  final DateTime? nextReconcileAt;
  final DateTime? lastAttemptAt;
  final bool needsAdmin;
}

/// Outbox per akun: payload beku, kunci idempoten, urutan, dan status.
///
/// - [enqueue] menyimpan kiriman + referensi foto + menghapus draf dalam
///   **satu transaksi**: SUBMIT berarti data sudah aman di HP.
/// - Tidak ada cara menghapus kiriman yang belum ACK (juga dijaga trigger).
/// - Logout/token kedaluwarsa tidak menyentuh tabel ini.
class OutboxRepository {
  OutboxRepository(this._local, this.ownerKey);

  final LocalDatabase _local;
  final String ownerKey;

  /// Jeda coba ulang: 30 dtk × 2^(percobaan-1), maks 30 menit.
  static Duration backoff(int attempts) {
    final seconds = 30 * pow(2, max(0, attempts - 1));
    return Duration(seconds: min(seconds.toInt(), 30 * 60));
  }

  Future<int> enqueue(NewSubmission submission, {DateTime? now}) async {
    final at = isoUtc(now ?? DateTime.now());
    final key = submission.clientRequestId ?? newClientRequestId();
    final payload = {...submission.payload, 'client_request_id': key};
    final db = await _local.database;
    return db.transaction((txn) async {
      if (submission.dependsOn != null) {
        await _requireOwn(txn, submission.dependsOn!);
      }
      final id = await txn.insert('outbox', {
        'owner_key': ownerKey,
        'client_request_id': key,
        'kind': submission.kind,
        'method': 'POST',
        'path': submission.path,
        'payload_json': encodeSafeJson(payload),
        'form_version': submission.formVersion,
        'draft_key': submission.draftKey,
        'group_key': submission.groupKey,
        'depends_on': submission.dependsOn,
        'state': OutboxState.queued.code,
        'created_at': at,
        'updated_at': at,
      }, conflictAlgorithm: ConflictAlgorithm.abort);
      for (final media in submission.media) {
        await txn.insert('media', {
          'owner_key': ownerKey,
          'outbox_id': id,
          'field': media.field,
          'path': media.path,
          'sha256': media.sha256,
          'size_bytes': media.sizeBytes,
          'captured_at': isoUtc(media.capturedAt),
        });
      }
      if (submission.draftKey != null) {
        await txn.delete(
          'drafts',
          where: 'owner_key = ? AND draft_key = ?',
          whereArgs: [ownerKey, submission.draftKey],
        );
      }
      return id;
    });
  }

  Future<void> _requireOwn(DatabaseExecutor db, int id) async {
    final rows = await db.query(
      'outbox',
      columns: ['id'],
      where: 'id = ? AND owner_key = ?',
      whereArgs: [id, ownerKey],
    );
    if (rows.isEmpty) {
      throw ArgumentError.value(id, 'dependsOn', 'bukan kiriman akun ini');
    }
  }

  /// Kiriman berikutnya yang boleh dikirim (FIFO), atau null:
  /// status QUEUED/RETRYABLE_ERROR yang jadwalnya sudah tiba, dependensinya
  /// sudah ACK, dan tidak ada kiriman lebih awal di grup yang sama yang
  /// belum selesai.
  Future<OutboxEntry?> nextReady({DateTime? now}) async {
    final db = await _local.database;
    final rows = await db.rawQuery(
      '''
      SELECT o.* FROM outbox o
      LEFT JOIN outbox d ON d.id = o.depends_on
      WHERE o.owner_key = ?
        AND o.state IN ('QUEUED', 'RETRYABLE_ERROR')
        AND (o.next_attempt_at IS NULL OR o.next_attempt_at <= ?)
        AND (o.depends_on IS NULL OR d.state = 'ACKNOWLEDGED')
        AND NOT EXISTS (
          SELECT 1 FROM outbox e
          WHERE e.owner_key = o.owner_key
            AND o.group_key IS NOT NULL
            AND e.group_key = o.group_key
            AND e.id < o.id
            AND e.state NOT IN ('ACKNOWLEDGED', 'SUPERSEDED')
        )
      ORDER BY o.id
      LIMIT 1
      ''',
      [ownerKey, isoUtc(now ?? DateTime.now())],
    );
    final row = rows.firstOrNull;
    return row == null ? null : _entry(db, row);
  }

  Future<List<OutboxEntry>> dueReconciliation({DateTime? now}) async {
    final db = await _local.database;
    final rows = await db.query(
      'outbox',
      where: "owner_key = ? AND uncertain = 1 AND needs_admin = 0 AND state NOT IN ('ACKNOWLEDGED','SUPERSEDED') AND (next_reconcile_at IS NULL OR next_reconcile_at <= ?)",
      whereArgs: [ownerKey, isoUtc(now ?? DateTime.now())],
      orderBy: 'id',
      limit: 10,
    );
    return [for (final row in rows) await _entry(db, row)];
  }

  Future<void> markUncertain(
    int id, {
    required String error,
    int? statusCode,
    DateTime? now,
  }) => _update(id, {
    'uncertain': 1,
    'last_status_code': statusCode,
    'last_error': error,
    'last_attempt_at': isoUtc(now ?? DateTime.now()),
    'next_reconcile_at': isoUtc(now ?? DateTime.now()),
    'state': OutboxState.actionRequired.code,
  }, now);

  Future<void> scheduleReconciliation(
    int id, {
    required int attempts,
    required Duration delay,
    required String error,
    DateTime? now,
  }) => _update(id, {
    'uncertain': 1,
    'reconcile_attempts': attempts,
    'last_error': error,
    'next_reconcile_at': attempts >= 6
        ? null
        : isoUtc((now ?? DateTime.now()).add(delay)),
  }, now);

  Future<void> markNeedsAdmin(int id, {required String error, DateTime? now}) =>
      _update(id, {
        'uncertain': 1,
        'needs_admin': 1,
        'next_reconcile_at': null,
        'last_error': error,
      }, now);

  Future<void> requestReconciliationNow(int id, {DateTime? now}) => _update(
    id,
    {'needs_admin': 0, 'next_reconcile_at': isoUtc(now ?? DateTime.now())},
    now,
  );

  Future<OutboxEntry?> get(int id) async {
    final db = await _local.database;
    final rows = await db.query(
      'outbox',
      where: 'id = ? AND owner_key = ?',
      whereArgs: [id, ownerKey],
    );
    final row = rows.firstOrNull;
    return row == null ? null : _entry(db, row);
  }

  /// Kiriman yang masih tanggungan HP, untuk halaman Antrean Sinkronisasi.
  Future<List<OutboxEntry>> pending() async {
    final db = await _local.database;
    final rows = await db.query(
      'outbox',
      where: "owner_key = ? AND state NOT IN ('ACKNOWLEDGED', 'SUPERSEDED')",
      whereArgs: [ownerKey],
      orderBy: 'id',
    );
    return [for (final row in rows) await _entry(db, row)];
  }

  /// Kiriman grup [groupKey] yang sudah diterima server (selama masa
  /// simpan 7 hari), terbaru dulu. Dipakai untuk peringatan penutupan.
  Future<List<OutboxEntry>> acknowledgedInGroup(String groupKey) async {
    final db = await _local.database;
    final rows = await db.query(
      'outbox',
      where: "owner_key = ? AND group_key = ? AND state = 'ACKNOWLEDGED'",
      whereArgs: [ownerKey, groupKey],
      orderBy: 'id DESC',
    );
    return [for (final row in rows) await _entry(db, row)];
  }

  /// Kiriman grup [groupKey] (mis. `wo-<id>`) yang belum diterima server,
  /// urut dibuat. Dipakai Detail WO agar tidak membuat kiriman ganda.
  Future<List<OutboxEntry>> pendingInGroup(String groupKey) async {
    final db = await _local.database;
    final rows = await db.query(
      'outbox',
      where:
          "owner_key = ? AND group_key = ? "
          "AND state NOT IN ('ACKNOWLEDGED', 'SUPERSEDED')",
      whereArgs: [ownerKey, groupKey],
      orderBy: 'id',
    );
    return [for (final row in rows) await _entry(db, row)];
  }

  Future<int> pendingCount() async {
    final db = await _local.database;
    final result = await db.rawQuery(
      "SELECT COUNT(*) AS n FROM outbox WHERE owner_key = ? "
      "AND state NOT IN ('ACKNOWLEDGED', 'SUPERSEDED')",
      [ownerKey],
    );
    return result.first['n']! as int;
  }

  Future<void> markSending(int id, {DateTime? now}) => _update(
    id,
    {
      'state': OutboxState.sending.code,
      'last_attempt_at': isoUtc(now ?? DateTime.now()),
    },
    now,
    incrementAttempts: true,
    from: const [OutboxState.queued, OutboxState.retryableError],
  );

  /// 2xx dari server (termasuk replay idempoten).
  /// [responseMeta]: bagian `meta` respons yang perlu ditampilkan nanti
  /// (mis. `warnings`). Tidak boleh berisi token.
  Future<void> markAcknowledged(
    int id, {
    String? serverId,
    Map<String, dynamic>? responseMeta,
    DateTime? now,
  }) => _update(id, {
    'state': OutboxState.acknowledged.code,
    'uncertain': 0,
    'next_reconcile_at': null,
    'server_id': serverId,
    'response_meta_json': responseMeta == null || responseMeta.isEmpty
        ? null
        : encodeSafeJson(responseMeta),
    'acknowledged_at': isoUtc(now ?? DateTime.now()),
    'next_attempt_at': null,
    'last_error': null,
    'field_errors_json': null,
  }, now);

  /// Jaringan, timeout, 5xx, 429: jadwalkan ulang dengan backoff (atau
  /// [retryAfter] dari server).
  Future<void> markRetryable(
    int id, {
    int? statusCode,
    required String error,
    Duration? retryAfter,
    DateTime? now,
  }) async {
    final at = now ?? DateTime.now();
    final entry = await get(id);
    if (entry == null) return;
    await _update(id, {
      'state': OutboxState.retryableError.code,
      'last_status_code': statusCode,
      'last_error': error,
      'next_attempt_at': isoUtc(at.add(retryAfter ?? backoff(entry.attempts))),
    }, at);
  }

  /// 401/403/404/409: berhenti otomatis, tunggu tindakan lalu Kirim Ulang.
  Future<void> markActionRequired(
    int id, {
    required int statusCode,
    required String error,
    Map<String, dynamic> fieldErrors = const {},
    DateTime? now,
  }) => _update(id, {
    'state': OutboxState.actionRequired.code,
    'last_status_code': statusCode,
    'last_error': error,
    'field_errors_json': jsonEncode(fieldErrors),
    'next_attempt_at': null,
  }, now);

  /// 422: data tetap disimpan; perbaikan dikirim sebagai kiriman baru.
  Future<void> markRejected(
    int id, {
    required String error,
    Map<String, dynamic> fieldErrors = const {},
    DateTime? now,
  }) => _update(id, {
    'state': OutboxState.rejectedValidation.code,
    'last_status_code': 422,
    'last_error': error,
    'field_errors_json': jsonEncode(fieldErrors),
    'next_attempt_at': null,
  }, now);

  /// Tombol "Kirim Ulang": payload dan kunci yang sama, segera dicoba.
  Future<void> retryNow(int id, {DateTime? now}) => _update(
    id,
    {'state': OutboxState.queued.code, 'next_attempt_at': null},
    now,
    from: const [OutboxState.actionRequired, OutboxState.retryableError],
  );

  /// Kiriman 422 diganti versi perbaikan (kunci baru). Yang lama tetap
  /// tersimpan sebagai jejak, berstatus SUPERSEDED.
  Future<int> supersedeRejected(
    int id,
    NewSubmission corrected, {
    DateTime? now,
  }) async {
    final old = await get(id);
    if (old == null || old.state != OutboxState.rejectedValidation) {
      throw StateError(
        'Hanya kiriman berstatus REJECTED_VALIDATION yang bisa diganti.',
      );
    }
    final newId = await enqueue(corrected, now: now);
    await _update(id, {
      'state': OutboxState.superseded.code,
      'superseded_by': newId,
    }, now);
    return newId;
  }

  /// Saat aplikasi dibuka: kiriman yang terputus di tengah (aplikasi mati
  /// saat SENDING) dijadwalkan ulang dengan kunci yang sama.
  ///
  /// [staleAfter]: hanya yang sudah SENDING lebih lama dari ini, supaya
  /// kiriman yang sedang berjalan di proses lain (worker latar) tidak
  /// diganggu. Kalaupun terkirim dua kali, kuncinya sama (aman).
  Future<int> recoverInterrupted({
    DateTime? now,
    Duration staleAfter = Duration.zero,
  }) async {
    final at = now ?? DateTime.now();
    final db = await _local.database;
    return db.update(
      'outbox',
      {
        'state': OutboxState.retryableError.code,
        'last_error': 'Terputus saat mengirim; dicoba lagi otomatis.',
        'next_attempt_at': null,
        'updated_at': isoUtc(at),
      },
      where: 'owner_key = ? AND state = ? AND updated_at <= ?',
      whereArgs: [
        ownerKey,
        OutboxState.sending.code,
        isoUtc(at.subtract(staleAfter)),
      ],
    );
  }

  /// Retensi: buang kiriman yang sudah ACK sebelum [before]. Mengembalikan
  /// path foto miliknya untuk dihapus pemanggil. Kiriman belum ACK tidak
  /// pernah tersentuh.
  Future<List<String>> purgeAcknowledged({required DateTime before}) async {
    final db = await _local.database;
    return db.transaction((txn) async {
      final rows = await txn.rawQuery(
        '''
        SELECT m.path FROM media m JOIN outbox o ON o.id = m.outbox_id
        WHERE o.owner_key = ? AND o.state = 'ACKNOWLEDGED'
          AND o.acknowledged_at < ?
          AND NOT EXISTS (SELECT 1 FROM outbox x WHERE x.depends_on = o.id)
          AND NOT EXISTS (SELECT 1 FROM outbox y WHERE y.superseded_by = o.id)
        ''',
        [ownerKey, isoUtc(before)],
      );
      await txn.rawDelete(
        '''
        DELETE FROM outbox
        WHERE owner_key = ? AND state = 'ACKNOWLEDGED' AND acknowledged_at < ?
          AND NOT EXISTS (SELECT 1 FROM outbox x WHERE x.depends_on = outbox.id)
          AND NOT EXISTS (SELECT 1 FROM outbox y WHERE y.superseded_by = outbox.id)
        ''',
        [ownerKey, isoUtc(before)],
      );
      return [for (final row in rows) row['path']! as String];
    });
  }

  Future<void> _update(
    int id,
    Map<String, Object?> values,
    DateTime? now, {
    bool incrementAttempts = false,
    List<OutboxState>? from,
  }) async {
    final db = await _local.database;
    final where = StringBuffer('id = ? AND owner_key = ?');
    final args = <Object?>[id, ownerKey];
    if (from != null) {
      where.write(' AND state IN (${List.filled(from.length, '?').join(',')})');
      args.addAll(from.map((s) => s.code));
    }
    final set = {...values, 'updated_at': isoUtc(now ?? DateTime.now())};
    if (incrementAttempts) {
      final assignments = set.keys.map((k) => '$k = ?').join(', ');
      final count = await db.rawUpdate(
        'UPDATE outbox SET $assignments, attempts = attempts + 1 WHERE $where',
        [...set.values, ...args],
      );
      if (count == 0) {
        throw StateError('Kiriman $id tidak bisa dikirim sekarang.');
      }
      return;
    }
    final count = await db.update(
      'outbox',
      set,
      where: where.toString(),
      whereArgs: args,
    );
    if (count == 0 && from != null) {
      throw StateError('Status kiriman $id tidak sesuai untuk tindakan ini.');
    }
  }

  Future<OutboxEntry> _entry(
    DatabaseExecutor db,
    Map<String, Object?> row,
  ) async {
    final id = row['id']! as int;
    final media = await db.query(
      'media',
      where: 'outbox_id = ?',
      whereArgs: [id],
      orderBy: 'id',
    );
    final errors = row['field_errors_json'] as String?;
    return OutboxEntry(
      id: id,
      clientRequestId: row['client_request_id']! as String,
      kind: row['kind']! as String,
      path: row['path']! as String,
      payload:
          jsonDecode(row['payload_json']! as String) as Map<String, dynamic>,
      formVersion: row['form_version']! as int,
      state: OutboxState.fromCode(row['state']! as String),
      attempts: row['attempts']! as int,
      createdAt: parseIso(row['created_at'])!,
      groupKey: row['group_key'] as String?,
      dependsOn: row['depends_on'] as int?,
      nextAttemptAt: parseIso(row['next_attempt_at']),
      lastStatusCode: row['last_status_code'] as int?,
      lastError: row['last_error'] as String?,
      fieldErrors: errors == null
          ? const {}
          : jsonDecode(errors) as Map<String, dynamic>,
      serverId: row['server_id'] as String?,
      acknowledgedAt: parseIso(row['acknowledged_at']),
      responseMeta: row['response_meta_json'] == null
          ? const {}
          : jsonDecode(row['response_meta_json']! as String)
                as Map<String, dynamic>,
      uncertain: row['uncertain'] == 1,
      reconcileAttempts: (row['reconcile_attempts'] as int?) ?? 0,
      nextReconcileAt: parseIso(row['next_reconcile_at']),
      lastAttemptAt: parseIso(row['last_attempt_at']),
      needsAdmin: row['needs_admin'] == 1,
      media: [
        for (final m in media)
          MediaRef(
            field: m['field']! as String,
            path: m['path']! as String,
            sha256: m['sha256']! as String,
            sizeBytes: m['size_bytes']! as int,
            capturedAt: parseIso(m['captured_at'])!,
          ),
      ],
    );
  }
}

/// [OutboxStore] (dipakai logout dan pesan sesi berakhir) dari SQLite.
class SqliteOutboxStore implements OutboxStore {
  SqliteOutboxStore(this._local);

  final LocalDatabase _local;

  @override
  Future<int> pendingCount(String accountKey) =>
      OutboxRepository(_local, accountKey).pendingCount();

  @override
  Future<OutboxCounts> counts(String accountKey) async {
    final db = await _local.database;
    final rows = await db.rawQuery(
      'SELECT state, COUNT(*) AS n FROM outbox WHERE owner_key = ? '
      "AND state NOT IN ('ACKNOWLEDGED', 'SUPERSEDED') GROUP BY state",
      [accountKey],
    );
    var waiting = 0;
    var failed = 0;
    for (final row in rows) {
      final n = row['n']! as int;
      final state = OutboxState.values.firstWhere(
        (s) => s.code == row['state'],
        orElse: () => OutboxState.actionRequired,
      );
      if (state.submissionStatus == SubmissionStatus.failed) {
        failed += n;
      } else {
        waiting += n;
      }
    }
    return OutboxCounts(waiting: waiting, failed: failed);
  }
}
