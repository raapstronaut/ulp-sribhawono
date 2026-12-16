import 'package:mobile/core/time/wib_format.dart';
import 'package:mobile/features/work_orders/models/wo_relations.dart';

/// Jenis pengajuan WO ke Admin.
enum WoRequestKind {
  reschedule('Reschedule'),
  escalation('Limpahan'),
  issue('Kendala');

  const WoRequestKind(this.label);

  final String label;
}

/// Keputusan Admin atas pengajuan, dari field `status` server.
enum WoRequestDecision {
  /// Reschedule/limpahan `MENUNGGU_ACC`, kendala `TERBUKA`.
  waiting,

  /// Reschedule baru (WP-02): `EFEKTIF`, berlaku langsung tanpa ACC.
  /// TL Teknik dapat meninjau dan mengoreksi sesudahnya.
  effective,

  /// Reschedule/limpahan `DISETUJUI`.
  approved,

  /// Reschedule/limpahan `DITOLAK`.
  rejected,

  /// Kendala `SELESAI` (sudah ditindaklanjuti Admin).
  resolved,

  /// Status yang belum dikenal aplikasi: ditampilkan apa adanya.
  unknown,
}

/// Satu pengajuan yang sudah diterima server, dari `GET /work-orders/{id}`
/// (`reschedules`, `escalations`, `issues`). Status hanya dari server.
class WoRequest {
  const WoRequest({
    required this.id,
    required this.kind,
    required this.decision,
    required this.statusCode,
    required this.title,
    this.detail,
    this.adminNote,
    this.escalation,
  });

  final String id;
  final WoRequestKind kind;
  final WoRequestDecision decision;

  /// Kode status server apa adanya (`MENUNGGU_ACC`, `TERBUKA`, ...).
  final String statusCode;
  final String title;
  final String? detail;

  /// `review_note` (reschedule/limpahan) atau `resolution_note` (kendala).
  final String? adminNote;

  /// Hanya limpahan: jenis dan WO tindak lanjut dari server (WP-09A B1).
  final EscalationLink? escalation;

  String get decisionLabel => switch (decision) {
    WoRequestDecision.waiting =>
      kind == WoRequestKind.issue ? 'Menunggu tindak lanjut' : 'Menunggu ACC',
    WoRequestDecision.effective => 'Berlaku langsung',
    WoRequestDecision.approved => 'Disetujui',
    WoRequestDecision.rejected => 'Ditolak',
    WoRequestDecision.resolved => 'Ditindaklanjuti',
    WoRequestDecision.unknown => statusCode,
  };

  static WoRequestDecision _decision(Object? status) => switch (status) {
    'MENUNGGU_ACC' || 'TERBUKA' => WoRequestDecision.waiting,
    'EFEKTIF' => WoRequestDecision.effective,
    'DISETUJUI' => WoRequestDecision.approved,
    'DITOLAK' => WoRequestDecision.rejected,
    'SELESAI' => WoRequestDecision.resolved,
    _ => WoRequestDecision.unknown,
  };

  static String? _text(Object? value) {
    final text = value?.toString().trim() ?? '';
    return text.isEmpty ? null : text;
  }

  /// Semua pengajuan dari detail WO, terbaru di atas (urutan server
  /// dibalik; server belum mengirim waktu pengajuan).
  static List<WoRequest> fromDetail(
    Map<String, dynamic> detail, {
    WoLabels labels = const WoLabels(),
  }) {
    List<Map<String, dynamic>> list(String key) => [
      for (final e in (detail[key] as List?) ?? const [])
        if (e is Map) Map<String, dynamic>.from(e),
    ];
    return [
      for (final r in list('reschedules').reversed)
        WoRequest(
          id: '${r['id']}',
          kind: WoRequestKind.reschedule,
          decision: _decision(r['status']),
          statusCode: '${r['status']}',
          title: 'Reschedule: ${labels.rescheduleReason(r['reason_code'])}',
          detail: [
            'Usulan',
            if (r['proposed_work_date'] != null)
              formatDateLabel('${r['proposed_work_date']}'),
            if (r['proposed_shift_code'] != null)
              'Shift ${r['proposed_shift_code']}',
          ].join(' '),
          adminNote: _text(r['review_note']),
        ),
      for (final e in list('escalations').reversed)
        WoRequest(
          id: '${e['id']}',
          kind: WoRequestKind.escalation,
          decision: _decision(e['status']),
          statusCode: '${e['status']}',
          title: 'Limpahan ke ${e['target_team_type'] ?? 'tim lain'}',
          detail: workTypeLabel('${e['target_work_type'] ?? ''}'),
          adminNote: _text(e['review_note']),
          escalation: EscalationLink.tryParse(e),
        ),
      for (final i in list('issues').reversed)
        WoRequest(
          id: '${i['id']}',
          kind: WoRequestKind.issue,
          decision: _decision(i['status']),
          statusCode: '${i['status']}',
          title: 'Kendala: ${labels.issueType(i['issue_type'])}',
          adminNote: _text(i['resolution_note']),
        ),
    ];
  }
}

/// Label kode dari `bootstrap` (`reference_codes`, `issue_types`). Kode
/// yang tidak ada di daftar ditampilkan apa adanya, tidak dikarang.
class WoLabels {
  const WoLabels({
    this.rescheduleReasons = const {},
    this.escalationReasons = const {},
    this.issueTypes = const {},
  });

  factory WoLabels.fromBootstrap(Map<String, dynamic> bootstrap) {
    Map<String, String> codes(Object? list) => {
      for (final e in (list is List ? list : const []))
        if (e is Map && e['code'] != null)
          '${e['code']}': '${e['label'] ?? e['code']}',
    };
    final refs = bootstrap['reference_codes'];
    final map = refs is Map ? refs : const {};
    return WoLabels(
      rescheduleReasons: codes(map['RESCHEDULE_REASON']),
      escalationReasons: codes(map['ESCALATION_REASON']),
      issueTypes: codes(bootstrap['issue_types']),
    );
  }

  /// `code → label` dari `reference_codes.RESCHEDULE_REASON`.
  final Map<String, String> rescheduleReasons;

  /// `code → label` dari `reference_codes.ESCALATION_REASON`.
  final Map<String, String> escalationReasons;

  /// `code → label` dari `issue_types`.
  final Map<String, String> issueTypes;

  String rescheduleReason(Object? code) =>
      rescheduleReasons['$code'] ?? '${code ?? '-'}';
  String escalationReason(Object? code) =>
      escalationReasons['$code'] ?? '${code ?? '-'}';
  String issueType(Object? code) => issueTypes['$code'] ?? '${code ?? '-'}';
}

/// Label jenis pekerjaan (sama dengan `WorkOrder::WORK_TYPE_LABELS`).
String workTypeLabel(String code) => switch (code) {
  'PEMASANGAN_APKUK' => 'Pemasangan APKUK',
  'P0' => 'Pekerjaan P0',
  'PEKERJAAN_KHUSUS' => 'Pekerjaan khusus',
  'RABAS' => 'Rabas',
  'PANGKAS' => 'Pangkas',
  'TEBANG' => 'Tebang',
  _ => code,
};
