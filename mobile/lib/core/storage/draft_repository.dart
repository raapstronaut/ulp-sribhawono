import 'dart:convert';

import 'package:sqflite/sqflite.dart';

import 'package:mobile/core/storage/local_database.dart';

/// Isian form yang belum di-SUBMIT. Foto draf disimpan [PhotoStore]
/// dengan `draft_key` yang sama.
class Draft {
  const Draft({
    required this.draftKey,
    required this.kind,
    required this.formVersion,
    required this.payload,
    this.workOrderId,
    this.createdAt,
    this.updatedAt,
  });

  /// Mis. `wo-<id>-PEMASANGAN_SELESAI`.
  final String draftKey;

  /// Mis. `WO_REPORT`, `WO_RESCHEDULE`, `PASILA_FINDING`.
  final String kind;

  /// Versi aturan form saat draf dibuat (spec §4.2).
  final int formVersion;
  final Map<String, dynamic> payload;
  final String? workOrderId;
  final DateTime? createdAt;
  final DateTime? updatedAt;
}

class DraftRepository {
  DraftRepository(this._local, this.ownerKey);

  final LocalDatabase _local;
  final String ownerKey;

  /// Simpan atau perbarui draf (waktu dibuat dipertahankan).
  Future<void> save(Draft draft, {DateTime? now}) async {
    final at = isoUtc(now ?? DateTime.now());
    final db = await _local.database;
    await db.transaction((txn) async {
      final payload = encodeSafeJson(draft.payload);
      final updated = await txn.update(
        'drafts',
        {
          'kind': draft.kind,
          'work_order_id': draft.workOrderId,
          'form_version': draft.formVersion,
          'payload_json': payload,
          'updated_at': at,
        },
        where: 'owner_key = ? AND draft_key = ?',
        whereArgs: [ownerKey, draft.draftKey],
      );
      if (updated == 0) {
        await txn.insert('drafts', {
          'owner_key': ownerKey,
          'draft_key': draft.draftKey,
          'kind': draft.kind,
          'work_order_id': draft.workOrderId,
          'form_version': draft.formVersion,
          'payload_json': payload,
          'created_at': at,
          'updated_at': at,
        }, conflictAlgorithm: ConflictAlgorithm.abort);
      }
    });
  }

  Future<Draft?> get(String draftKey) async {
    final db = await _local.database;
    final rows = await db.query(
      'drafts',
      where: 'owner_key = ? AND draft_key = ?',
      whereArgs: [ownerKey, draftKey],
    );
    final row = rows.firstOrNull;
    return row == null ? null : _fromRow(row);
  }

  Future<List<Draft>> list() async {
    final db = await _local.database;
    final rows = await db.query(
      'drafts',
      where: 'owner_key = ?',
      whereArgs: [ownerKey],
      orderBy: 'updated_at DESC',
    );
    return rows.map(_fromRow).toList();
  }

  /// Dibuang petugas sendiri. Draf yang di-SUBMIT dihapus otomatis oleh
  /// `OutboxRepository.enqueue` dalam transaksi yang sama.
  Future<void> delete(String draftKey) async {
    final db = await _local.database;
    await db.delete(
      'drafts',
      where: 'owner_key = ? AND draft_key = ?',
      whereArgs: [ownerKey, draftKey],
    );
  }

  static Draft _fromRow(Map<String, Object?> row) => Draft(
    draftKey: row['draft_key']! as String,
    kind: row['kind']! as String,
    workOrderId: row['work_order_id'] as String?,
    formVersion: row['form_version']! as int,
    payload: jsonDecode(row['payload_json']! as String) as Map<String, dynamic>,
    createdAt: parseIso(row['created_at']),
    updatedAt: parseIso(row['updated_at']),
  );
}
