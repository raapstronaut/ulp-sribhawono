import 'dart:convert';

import 'package:mobile/core/storage/cache_repositories.dart';
import 'package:mobile/features/incidents/data/incident_models.dart';

/// Cache offline daftar Laporan Gangguan (halaman pertama per filter).
///
/// Isolasi: disimpan per akun (`SyncMetaRepository.ownerKey`) dan hanya dibaca
/// kembali bila ID tim yang tersimpan sama dengan tim sesi sekarang. Cache
/// hanya untuk dibaca; tidak pernah menjadi sumber kiriman, dan tidak
/// menggantikan outbox.
class IncidentListCache {
  IncidentListCache(this._meta, {required this.teamId});

  final SyncMetaRepository _meta;

  /// ID tim sesi (dari server). Cache tim lain tidak dipakai.
  final String? teamId;

  static String _key(IncidentRecovery? filter) =>
      'incidents.list.${filter?.code ?? 'ALL'}';

  Future<void> save(
    IncidentRecovery? filter,
    List<Object?> rows, {
    required DateTime fetchedAt,
  }) async {
    final payload = jsonEncode({
      'team_id': teamId,
      'rows': rows,
      'fetched_at': fetchedAt.toUtc().toIso8601String(),
    });
    await _meta.set(_key(filter), payload);
  }

  /// Daftar tersimpan atau null (belum pernah diunduh, rusak, atau milik
  /// tim lain).
  Future<CachedIncidents?> load(IncidentRecovery? filter) async {
    try {
      final raw = await _meta.get(_key(filter));
      if (raw == null) return null;
      final json = jsonDecode(raw);
      if (json is! Map || json['team_id']?.toString() != teamId) return null;
      final fetchedAt = DateTime.tryParse('${json['fetched_at']}');
      final rows = json['rows'];
      if (fetchedAt == null || rows is! List) return null;
      return CachedIncidents(
        items: [for (final row in rows) ?IncidentReport.tryParse(row)],
        fetchedAt: fetchedAt.toUtc(),
      );
    } on Object {
      return null;
    }
  }
}

class CachedIncidents {
  const CachedIncidents({required this.items, required this.fetchedAt});

  final List<IncidentReport> items;
  final DateTime fetchedAt;
}
