import 'package:mobile/core/api/api_client.dart';
import 'package:mobile/features/work_orders/data/work_order_read_api.dart';
import 'package:mobile/features/work_orders/models/work_order.dart';

/// Ringkasan sesi PASILA dari `GET /pasila` (MOBILE_API_GUIDE §6).
class PasilaSessionSummary {
  const PasilaSessionSummary({
    required this.id,
    required this.code,
    required this.operationalDate,
    required this.shiftCode,
    required this.isCurrent,
    required this.status,
    required this.patrolStatus,
    required this.findingCount,
    this.sectionLabel,
    this.closureOutcome,
  });

  factory PasilaSessionSummary.fromJson(Map<String, dynamic> json) {
    final section = json['section'];
    final closure = json['closure'];
    return PasilaSessionSummary(
      id: '${json['id'] ?? ''}',
      code: '${json['code'] ?? ''}',
      operationalDate: '${json['operational_date'] ?? ''}',
      shiftCode: '${json['shift_code'] ?? ''}',
      isCurrent: json['is_current'] == true,
      status: '${json['status'] ?? ''}',
      patrolStatus: '${json['patrol_status'] ?? ''}',
      findingCount: switch (json['finding_count']) {
        final int n => n,
        final num n => n.toInt(),
        _ => 0,
      },
      sectionLabel: section is Map && section['section'] != null
          ? [
              '${section['section']}',
              if (section['penyulang'] != null) '${section['penyulang']}',
            ].join(' · ')
          : null,
      closureOutcome: closure is Map && closure['outcome'] != null
          ? '${closure['outcome']}'
          : null,
    );
  }

  Map<String, dynamic> toJson() => {
    'id': id,
    'code': code,
    'operational_date': operationalDate,
    'shift_code': shiftCode,
    'is_current': isCurrent,
    'status': status,
    'patrol_status': patrolStatus,
    'finding_count': findingCount,
    if (sectionLabel != null) 'section_label': sectionLabel,
    if (closureOutcome != null) 'closure_outcome': closureOutcome,
  };

  /// Kebalikan [toJson], untuk snapshot offline.
  factory PasilaSessionSummary.fromSnapshot(Map<String, dynamic> json) =>
      PasilaSessionSummary(
        id: '${json['id'] ?? ''}',
        code: '${json['code'] ?? ''}',
        operationalDate: '${json['operational_date'] ?? ''}',
        shiftCode: '${json['shift_code'] ?? ''}',
        isCurrent: json['is_current'] == true,
        status: '${json['status'] ?? ''}',
        patrolStatus: '${json['patrol_status'] ?? ''}',
        findingCount: (json['finding_count'] as num?)?.toInt() ?? 0,
        sectionLabel: json['section_label'] as String?,
        closureOutcome: json['closure_outcome'] as String?,
      );

  final String id;
  final String code;
  final String operationalDate;
  final String shiftCode;
  final bool isCurrent;

  /// `DIBUKA` / `DITUTUP`.
  final String status;

  /// `BELUM_ADA_LAPORAN` / `ADA_TEMUAN` / `NIHIL`.
  final String patrolStatus;
  final int findingCount;

  /// `LBSM GUNUNG MAS · REOG`; null bila `MENUNGGU_PENENTUAN`.
  final String? sectionLabel;

  /// `ADA_TEMUAN` / `NIHIL` bila sudah ditutup.
  final String? closureOutcome;

  bool get isClosed => status == 'DITUTUP';
}

/// Satu P0 dari `GET /p0` (§7): hanya yang sudah menjadi WO P0.
class P0Summary {
  const P0Summary({
    required this.id,
    required this.code,
    required this.stage,
    required this.workOrderStatus,
    required this.workOrderId,
    required this.sessionId,
    required this.sessionCode,
    required this.section,
    required this.feeder,
    required this.description,
    this.workDate,
    this.shiftCode,
    this.workOrderCode = '',
    this.sourceType = '',
    this.monitoringStage = '',
    this.origin = '',
    this.sourceWorkOrderCode = '',
    this.findingValidation,
    this.raw = const {},
  });

  factory P0Summary.fromJson(Map<String, dynamic> json) {
    final wo = json['work_order'];
    final woMap = wo is Map ? wo : const {};
    final session = json['pasila_session'];
    final sessionMap = session is Map ? session : const {};
    return P0Summary(
      id: '${json['id'] ?? ''}',
      code: '${json['code'] ?? ''}',
      stage: '${json['stage'] ?? ''}',
      workOrderStatus: '${woMap['status'] ?? ''}',
      workOrderId: '${woMap['id'] ?? ''}',
      workOrderCode: '${woMap['code'] ?? ''}',
      sessionId: '${sessionMap['id'] ?? ''}',
      sessionCode: '${sessionMap['code'] ?? ''}',
      section: '${json['section'] ?? ''}',
      feeder: '${json['penyulang'] ?? ''}',
      description: '${json['description'] ?? ''}',
      sourceType: '${json['source_type'] ?? ''}',
      monitoringStage: '${json['monitoring_stage'] ?? ''}',
      origin: '${json['origin'] ?? ''}',
      sourceWorkOrderCode: json['source_work_order'] is Map
          ? '${(json['source_work_order'] as Map)['code'] ?? ''}'
          : '',
      findingValidation: json['field_finding'] is Map
          ? (json['field_finding'] as Map)['validation_status']?.toString()
          : null,
      workDate: woMap['work_date']?.toString(),
      shiftCode: woMap['shift_code']?.toString(),
      raw: json,
    );
  }

  /// Null bila baris tidak punya kode P0 atau WO P0 ber-UUID: P0 tanpa WO
  /// bukan pekerjaan dan tidak ditampilkan.
  static P0Summary? tryParse(Object? value) {
    if (value is! Map) return null;
    final p0 = P0Summary.fromJson(Map<String, dynamic>.from(value));
    if (p0.code.trim().isEmpty || !isWorkOrderId(p0.workOrderId)) return null;
    return p0;
  }

  final String id;
  final String code;

  /// `AKTIF`, `MENUNGGU_VERIFIKASI`, `SELESAI`, `TIDAK_DILANJUTKAN`.
  final String stage;

  /// Status WO P0. Selesai hanya bila `SELESAI` (setelah ACC Admin).
  final String workOrderStatus;
  final String workOrderId;
  final String sessionId;
  final String sessionCode;
  final String section;
  final String feeder;
  final String description;
  final String? workDate;
  final String? shiftCode;
  final String workOrderCode;

  /// `PASILA_FINDING` / `INSPECTION_FINDING`.
  final String sourceType;

  /// WP-03: `monitoring_stage` (memuat `MENJADI_TEMUAN` dan
  /// `SELESAI_DITERUSKAN`, yang di `stage` lama dikirim sebagai
  /// `TIDAK_DILANJUTKAN`). Kosong pada server lama.
  final String monitoringStage;

  /// WP-03: asal P0 (WO harian atau sesi PASILA) dari server.
  final String origin;
  final String sourceWorkOrderCode;

  /// `field_finding.validation_status` bila P0 sudah dijadikan temuan.
  final String? findingValidation;

  /// P0 lahir dari WO harian tanpa sesi PASILA (`pasila_session` null).
  bool get hasPasilaSession => sessionId.isNotEmpty;

  /// P0 masih dapat dikerjakan atau dijadikan temuan lapangan.
  bool get isActive => stage == 'AKTIF';

  bool get becameFinding => monitoringStage == 'MENJADI_TEMUAN';

  /// JSON respons apa adanya, untuk cache offline.
  final Map<String, dynamic> raw;

  /// Label sumber temuan (sama dengan `P0Item::SOURCE_LABELS`).
  String get sourceLabel => p0SourceLabel(sourceType);

  /// Label tahap (sama dengan `P0Item::STAGE_LABELS`). `/p0` hanya memuat
  /// P0 yang sudah menjadi WO, jadi tahap usulan tidak muncul.
  String get stageLabel => switch (monitoringStage) {
    'MENJADI_TEMUAN' =>
      'Dijadikan temuan lapangan (${_findingLabel(findingValidation)})',
    'SELESAI_DITERUSKAN' =>
      'Diteruskan ke tim lain (belum tentu selesai fisik)',
    _ => _legacyStageLabel,
  };

  static String _findingLabel(String? status) => switch (status) {
    'MENUNGGU_VALIDASI' => 'menunggu validasi TL',
    'DISETUJUI' => 'disetujui TL',
    'DITOLAK' => 'ditolak TL',
    null || '' => 'status validasi belum tersedia',
    _ => status,
  };

  String get _legacyStageLabel => switch (stage) {
    'AKTIF' => 'Aktif (dikerjakan POSKO)',
    'MENUNGGU_VERIFIKASI' => 'Selesai dilaporkan, menunggu verifikasi Admin',
    'SELESAI' => 'Selesai (diverifikasi Admin)',
    'TIDAK_DILANJUTKAN' => 'WO dibatalkan/diteruskan',
    _ => stage,
  };
}

/// Sumber data PASILA dan P0 untuk dashboard POSKO. Tes memakai versi palsu.
abstract class PoskoOpsSource {
  /// Halaman pertama sesi PASILA Posko tim (terbaru dulu).
  Future<List<PasilaSessionSummary>> pasilaSessions();

  /// Halaman pertama P0 Posko tim (terbaru dulu).
  Future<List<P0Summary>> p0Items();
}

class ApiPoskoOpsSource implements PoskoOpsSource {
  ApiPoskoOpsSource(this._token, {ApiClient? api}) : _api = api ?? ApiClient();

  final String _token;
  final ApiClient _api;

  Future<List<Map<String, dynamic>>> _list(String path) async {
    try {
      final result = await _api.get(
        path,
        token: _token,
        parse: (data) => data is List
            ? [
                for (final e in data.whereType<Map>())
                  Map<String, dynamic>.from(e),
              ]
            : throw const ApiFormatException(),
      );
      return result.data;
    } on Object catch (e) {
      throw readErrorFrom(e);
    }
  }

  // 30 per halaman, terbaru dulu: sesi dan P0 shift berjalan ada di halaman 1.
  @override
  Future<List<PasilaSessionSummary>> pasilaSessions() async => [
    for (final e in await _list('pasila')) PasilaSessionSummary.fromJson(e),
  ];

  @override
  Future<List<P0Summary>> p0Items() async => [
    for (final e in await _list('p0')) P0Summary.fromJson(e),
  ];
}
