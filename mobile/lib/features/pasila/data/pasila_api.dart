import 'dart:convert';

import 'package:mobile/core/api/api_client.dart';
import 'package:mobile/core/storage/cache_repositories.dart';
import 'package:mobile/core/storage/local_database.dart';
import 'package:mobile/features/work_orders/data/work_order_read_api.dart';

/// Status patroli dari server (`patrol_status`). Daftar temuan kosong
/// **bukan** nihil: nihil hanya bila server mencatat laporan nihil aktif.
enum PatrolStatus {
  belumAdaLaporan('BELUM_ADA_LAPORAN', 'Belum ada laporan patroli'),
  adaTemuan('ADA_TEMUAN', 'Ada temuan'),
  nihil('NIHIL', 'Nihil (dilaporkan eksplisit)'),
  unknown('', 'Status patroli tidak dikenal');

  const PatrolStatus(this.code, this.label);

  final String code;
  final String label;

  static PatrolStatus fromApi(Object? value) => values.firstWhere(
    (s) => s.code == value && s != unknown,
    orElse: () => unknown,
  );
}

/// Section patroli (`{section, penyulang}`).
class PasilaSection {
  const PasilaSection({required this.section, this.penyulang});

  static PasilaSection? fromJson(Object? json) =>
      json is Map && json['section'] != null
      ? PasilaSection(
          section: '${json['section']}',
          penyulang: json['penyulang']?.toString(),
        )
      : null;

  final String section;
  final String? penyulang;

  String get label => penyulang == null ? section : '$section · $penyulang';
}

/// Penutupan sesi (`closure`).
class PasilaClosure {
  const PasilaClosure({
    required this.outcome,
    this.occurredAt,
    this.receivedAt,
    this.flags = const [],
  });

  final String outcome;
  final DateTime? occurredAt;
  final DateTime? receivedAt;

  /// `TEMUAN_SETELAH_DITUTUP`, `NIHIL_TERBANTAH`, `DITUTUP_SETELAH_SHIFT`.
  final List<String> flags;

  static const flagLabels = {
    'TEMUAN_SETELAH_DITUTUP': 'Ada temuan yang diterima setelah sesi ditutup',
    'NIHIL_TERBANTAH': 'Ditutup nihil, kemudian ada temuan',
    'DITUTUP_SETELAH_SHIFT': 'Ditutup setelah shift berakhir',
  };
}

/// Ringkasan sesi dari `GET /pasila` (dan bagian atas `GET /pasila/{id}`).
/// Hasil penilaian kesiapan PASILA dari server (`readiness`). Flutter tidak
/// menentukan kelayakan PASILA sendiri; hanya menampilkan `code`/`reason`.
class PasilaReadiness {
  const PasilaReadiness({
    required this.code,
    required this.ready,
    required this.reason,
    this.label,
    this.blockingWorkOrders = const [],
    this.forwardedCount = 0,
  });

  /// Null bila blok `readiness` tidak ada (server lama) atau tidak sah.
  static PasilaReadiness? tryParse(Object? value) {
    if (value is! Map) return null;
    final code = value['code']?.toString() ?? value['status']?.toString();
    if (code == null || code.isEmpty) return null;
    final blocking = value['blocking_work_orders'];
    return PasilaReadiness(
      code: code,
      ready: value['ready'] == true,
      reason: value['reason']?.toString() ?? '',
      label: value['label']?.toString(),
      blockingWorkOrders: [
        for (final row in (blocking is List ? blocking : const []))
          if (row is Map && row['code'] != null)
            '${row['code']}'
                '${row['status_label'] == null ? '' : ' (${row['status_label']})'}',
      ],
      forwardedCount: (value['forwarded_count'] as num?)?.toInt() ?? 0,
    );
  }

  /// `READY`, `WAITING_GENERATOR`, `GENERATOR_FAILED`, `GENERATOR_CUTOFF`,
  /// `WORK_INCOMPLETE`, `INVALID_RESCHEDULE`. Dipakai untuk logika; kode
  /// baru yang belum dikenal tetap ditampilkan dengan `reason` server.
  final String code;
  final bool ready;
  final String reason;
  final String? label;

  /// Kode dan status WO penghalang (`blocking_work_orders`).
  final List<String> blockingWorkOrders;
  final int forwardedCount;

  String get title =>
      label ?? (ready ? 'PASILA tersedia' : 'PASILA belum tersedia');
}

class PasilaSession {
  const PasilaSession({
    required this.id,
    required this.code,
    required this.operationalDate,
    required this.shiftCode,
    required this.startsAt,
    required this.endsAt,
    required this.isCurrent,
    required this.status,
    required this.sectionStatus,
    required this.patrolStatus,
    required this.findingCount,
    required this.raw,
    this.section,
    this.closure,
    this.readiness,
  });

  /// Penilaian kesiapan dari server; null pada server lama.
  final PasilaReadiness? readiness;

  factory PasilaSession.fromJson(Map<String, dynamic> json) {
    final closure = json['closure'];
    return PasilaSession(
      readiness: PasilaReadiness.tryParse(json['readiness']),
      id: '${json['id'] ?? ''}',
      code: '${json['code'] ?? ''}',
      operationalDate: '${json['operational_date'] ?? ''}',
      shiftCode: '${json['shift_code'] ?? ''}',
      startsAt: DateTime.tryParse('${json['starts_at']}')?.toUtc(),
      endsAt: DateTime.tryParse('${json['ends_at']}')?.toUtc(),
      isCurrent: json['is_current'] == true,
      status: '${json['status'] ?? ''}',
      sectionStatus: '${json['section_status'] ?? ''}',
      section: PasilaSection.fromJson(json['section']),
      patrolStatus: PatrolStatus.fromApi(json['patrol_status']),
      findingCount: (json['finding_count'] as num?)?.toInt() ?? 0,
      closure: closure is Map
          ? PasilaClosure(
              outcome: '${closure['outcome']}',
              occurredAt: DateTime.tryParse('${closure['occurred_at']}'),
              receivedAt: DateTime.tryParse('${closure['received_at']}'),
              flags: [
                for (final f in (closure['flags'] as List?) ?? const []) '$f',
              ],
            )
          : null,
      raw: json,
    );
  }

  final String id;
  final String code;
  final String operationalDate;
  final String shiftCode;

  /// Jendela shift sesi (UTC). Temuan dan nihil wajib di dalamnya.
  final DateTime? startsAt;
  final DateTime? endsAt;
  final bool isCurrent;

  /// `DIBUKA` / `DITUTUP`.
  final String status;

  /// `REKOMENDASI_SISTEM`, `DITETAPKAN_ADMIN`, `MENUNGGU_PENENTUAN`.
  final String sectionStatus;
  final PasilaSection? section;
  final PatrolStatus patrolStatus;
  final int findingCount;
  final PasilaClosure? closure;

  /// JSON respons apa adanya, untuk cache offline.
  final Map<String, dynamic> raw;

  bool get isClosed => status == 'DITUTUP';

  String get sectionStatusLabel => switch (sectionStatus) {
    'REKOMENDASI_SISTEM' => 'Rekomendasi rotasi sistem',
    'DITETAPKAN_ADMIN' => 'Ditetapkan Admin',
    'MENUNGGU_PENENTUAN' => 'Menunggu penentuan Admin',
    _ => sectionStatus,
  };
}

/// Temuan yang sudah diterima server.
class PasilaFindingRecord {
  const PasilaFindingRecord({
    required this.id,
    required this.sequence,
    required this.findingCode,
    required this.description,
    required this.latitude,
    required this.longitude,
    required this.personnel,
    required this.photoCount,
    this.section,
    this.assetLabel,
    this.occurredAt,
    this.receivedAt,
  });

  factory PasilaFindingRecord.fromJson(Map<String, dynamic> json) =>
      PasilaFindingRecord(
        id: '${json['id']}',
        sequence: (json['sequence'] as num?)?.toInt() ?? 0,
        findingCode: '${json['finding_code'] ?? ''}',
        description: '${json['description'] ?? ''}',
        section: json['section']?.toString(),
        assetLabel: json['asset_label']?.toString(),
        latitude: (json['latitude'] as num?)?.toDouble(),
        longitude: (json['longitude'] as num?)?.toDouble(),
        occurredAt: DateTime.tryParse('${json['occurred_at']}'),
        receivedAt: DateTime.tryParse('${json['received_at']}'),
        photoCount: (json['photo_count'] as num?)?.toInt() ?? 0,
        personnel: [
          for (final p in (json['personnel'] as List?) ?? const [])
            if (p is Map) '${p['name'] ?? '-'}',
        ],
      );

  final String id;
  final int sequence;
  final String findingCode;
  final String description;
  final String? section;
  final String? assetLabel;
  final double? latitude;
  final double? longitude;
  final DateTime? occurredAt;
  final DateTime? receivedAt;
  final int photoCount;
  final List<String> personnel;
}

/// Laporan nihil (`nil_report`). `DIGANTIKAN_TEMUAN` = gugur karena temuan.
class PasilaNilRecord {
  const PasilaNilRecord({
    required this.status,
    required this.note,
    this.occurredAt,
    this.personnel = const [],
  });

  factory PasilaNilRecord.fromJson(Map<String, dynamic> json) =>
      PasilaNilRecord(
        status: '${json['status'] ?? ''}',
        note: '${json['note'] ?? ''}',
        occurredAt: DateTime.tryParse('${json['occurred_at']}'),
        personnel: [
          for (final p in (json['personnel'] as List?) ?? const [])
            if (p is Map) '${p['name'] ?? '-'}',
        ],
      );

  final String status;
  final String note;
  final DateTime? occurredAt;
  final List<String> personnel;

  bool get isActive => status == 'AKTIF';
}

/// `GET /pasila/{id}`: ringkasan + pilihan Section, kode temuan, temuan,
/// laporan nihil.
class PasilaSessionDetail {
  const PasilaSessionDetail({
    required this.session,
    required this.sections,
    required this.findingCodes,
    required this.findings,
    this.nilReport,
    this.cachedAt,
  });

  factory PasilaSessionDetail.fromJson(
    Map<String, dynamic> json, {
    DateTime? cachedAt,
  }) {
    final nil = json['nil_report'];
    return PasilaSessionDetail(
      session: PasilaSession.fromJson(json),
      sections: [
        for (final s in (json['sections'] as List?) ?? const [])
          ?PasilaSection.fromJson(s),
      ],
      findingCodes: {
        for (final c in (json['finding_codes'] as List?) ?? const [])
          if (c is Map && c['code'] != null)
            '${c['code']}': '${c['label'] ?? c['code']}',
      },
      findings: [
        for (final f in (json['findings'] as List?) ?? const [])
          if (f is Map)
            PasilaFindingRecord.fromJson(Map<String, dynamic>.from(f)),
      ],
      nilReport: nil is Map
          ? PasilaNilRecord.fromJson(Map<String, dynamic>.from(nil))
          : null,
      cachedAt: cachedAt,
    );
  }

  final PasilaSession session;

  /// Section terverifikasi milik Posko (pilihan Section temuan).
  final List<PasilaSection> sections;

  /// `code → label` dari Master Data `PASILA_FINDING`.
  final Map<String, String> findingCodes;
  final List<PasilaFindingRecord> findings;
  final PasilaNilRecord? nilReport;

  /// Terisi bila dari cache HP (offline): waktu unduh terakhir.
  final DateTime? cachedAt;
}

class PasilaPage {
  const PasilaPage({
    required this.sessions,
    required this.page,
    required this.lastPage,
    this.cachedAt,
  });

  final List<PasilaSession> sessions;
  final int page;
  final int lastPage;
  final DateTime? cachedAt;

  bool get hasMore => cachedAt == null && page < lastPage;
}

/// Sumber data PASILA. Tes memakai versi palsu.
abstract class PasilaSource {
  Future<PasilaPage> sessions({int page = 1});
  Future<PasilaSessionDetail> detail(String sessionId);
}

/// `GET /pasila` dan `GET /pasila/{id}` dengan cache offline per akun
/// (`sync_meta`). Sesi Posko lain/tidak ada → 404 yang sama dari server;
/// akun non-POSKO → 403. Aplikasi tidak pernah membuat sesi.
class ApiPasilaSource implements PasilaSource {
  ApiPasilaSource(
    this._token, {
    required this.api,
    this.local,
    this.ownerKey,
    DateTime Function()? clock,
  }) : _clock = clock ?? DateTime.now;

  final String _token;
  final ApiClient api;
  final LocalDatabase? local;
  final String? ownerKey;
  final DateTime Function() _clock;

  SyncMetaRepository? get _meta => local == null || ownerKey == null
      ? null
      : SyncMetaRepository(local!, ownerKey!);

  Future<ApiEnvelope<T>> _get<T>(
    String path,
    T Function(Object?) parse, [
    Map<String, String>? query,
  ]) async {
    try {
      return await api.get(path, token: _token, query: query, parse: parse);
    } on Object catch (e) {
      final error = readErrorFrom(e);
      // Pesan server (mis. "Sesi PASILA tidak ditemukan untuk Posko tim
      // ini.") lebih jelas daripada pesan umum WO.
      if (e is ApiHttpException &&
          (e.kind == ApiErrorKind.notFound ||
              e.kind == ApiErrorKind.forbidden)) {
        throw WorkOrderReadError(e.message);
      }
      throw error;
    }
  }

  Future<void> _save(String key, Map<String, dynamic> value) async {
    try {
      await _meta?.set(
        key,
        encodeSafeJson({'fetched_at': isoUtc(_clock()), 'data': value}),
      );
    } on Object {
      // Cache hanya pelengkap.
    }
  }

  Future<(Map<String, dynamic>, DateTime)?> _load(String key) async {
    try {
      final raw = await _meta?.get(key);
      if (raw == null) return null;
      final json = jsonDecode(raw) as Map<String, dynamic>;
      final at = parseIso(json['fetched_at']);
      final data = json['data'];
      if (at == null || data is! Map) return null;
      return (Map<String, dynamic>.from(data), at);
    } on Object {
      return null;
    }
  }

  @override
  Future<PasilaPage> sessions({int page = 1}) async {
    try {
      final result = await _get(
        'pasila',
        (data) => data is List
            ? [
                for (final e in data)
                  if (e is Map) Map<String, dynamic>.from(e),
              ]
            : throw const ApiFormatException(),
        {'page': '$page'},
      );
      final current = (result.meta['page'] as num?)?.toInt() ?? page;
      final last = (result.meta['last_page'] as num?)?.toInt() ?? current;
      if (page == 1) {
        await _save('pasila.list', {'items': result.data});
      }
      return PasilaPage(
        sessions: [for (final e in result.data) PasilaSession.fromJson(e)],
        page: current,
        lastPage: last < current ? current : last,
      );
    } on WorkOrderReadError catch (e) {
      if (!e.offline || page != 1) rethrow;
      final cached = await _load('pasila.list');
      if (cached == null) rethrow;
      return PasilaPage(
        sessions: [
          for (final e in (cached.$1['items'] as List?) ?? const [])
            if (e is Map) PasilaSession.fromJson(Map<String, dynamic>.from(e)),
        ],
        page: 1,
        lastPage: 1,
        cachedAt: cached.$2,
      );
    }
  }

  @override
  Future<PasilaSessionDetail> detail(String sessionId) async {
    if (!RegExp(r'^[0-9a-fA-F-]{36}$').hasMatch(sessionId)) {
      throw const WorkOrderReadError('ID sesi PASILA tidak valid.');
    }
    try {
      final result = await _get(
        'pasila/$sessionId',
        (data) => data is Map<String, dynamic>
            ? data
            : throw const ApiFormatException(),
      );
      if ('${result.data['id']}' != sessionId) {
        throw const WorkOrderReadError(
          'Format respons dari server tidak sesuai.',
        );
      }
      await _save('pasila.$sessionId', result.data);
      return PasilaSessionDetail.fromJson(result.data);
    } on WorkOrderReadError catch (e) {
      if (!e.offline) rethrow;
      final cached = await _load('pasila.$sessionId');
      if (cached == null) rethrow;
      return PasilaSessionDetail.fromJson(cached.$1, cachedAt: cached.$2);
    }
  }
}
