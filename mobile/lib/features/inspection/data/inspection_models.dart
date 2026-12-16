/// Model riwayat INSPEKSI dari `GET /inspections` dan `GET /inspections/{id}`
/// (WP-09A B3).
///
/// Tiga hal yang berbeda dan tidak boleh dicampur:
/// 1. status penerimaan: `DITERIMA` = kunjungan tercatat di server;
/// 2. status validasi TL per temuan;
/// 3. tindak lanjut: temuan sudah punya WO atau belum.
library;

/// Status validasi satu temuan.
abstract final class FindingValidation {
  static const waiting = 'MENUNGGU_VALIDASI';
  static const needsCorrection = 'PERLU_KOREKSI';
  static const approved = 'DISETUJUI';
  static const rejected = 'DITOLAK';

  static const all = [waiting, needsCorrection, approved, rejected];

  static String label(String? status) => switch (status) {
    waiting => 'Menunggu validasi',
    needsCorrection => 'Perlu koreksi',
    approved => 'Disetujui',
    rejected => 'Ditolak',
    null || '' => '-',
    _ => status,
  };
}

/// Ringkasan validasi satu kunjungan (`validation_summary`).
String validationSummaryLabel(String? summary) => switch (summary) {
  'TANPA_TEMUAN' => 'Tanpa temuan',
  'PERLU_KOREKSI' => 'Perlu koreksi',
  'MENUNGGU_VALIDASI' => 'Menunggu validasi',
  'SELESAI_DIVALIDASI' => 'Selesai divalidasi',
  null || '' => 'Status validasi belum tersedia',
  _ => summary,
};

/// Penjelasan singkat agar `SELESAI_DIVALIDASI` tidak dibaca "semua disetujui".
String? validationSummaryHint(String? summary) => switch (summary) {
  'SELESAI_DIVALIDASI' =>
    'Semua temuan sudah diputuskan TL: disetujui atau ditolak. Ini tidak '
        'berarti semua temuan disetujui.',
  'PERLU_KOREKSI' => 'Ada temuan yang diminta TL untuk dikoreksi.',
  _ => null,
};

int _count(Object? value) => value is num ? value.toInt() : 0;

String? _text(Object? value) {
  final text = value?.toString().trim() ?? '';
  return text.isEmpty ? null : text;
}

/// Satu kunjungan pada daftar riwayat.
class InspectionSummary {
  const InspectionSummary({
    required this.id,
    required this.code,
    required this.visitedAt,
    required this.hasFinding,
    required this.findingCount,
    this.clientRequestId,
    this.submissionStatus,
    this.byStatus,
    this.validationSummary,
    this.findingsWithFollowUp,
  });

  static InspectionSummary? tryParse(Object? value) {
    if (value is! Map) return null;
    final id = _text(value['id']);
    if (id == null) return null;
    final raw = value['findings_by_validation_status'];
    return InspectionSummary(
      id: id,
      code: _text(value['code']) ?? 'Kunjungan inspeksi',
      visitedAt: _text(value['visited_at']),
      hasFinding: value['has_finding'] == true,
      findingCount: _count(value['finding_count']),
      clientRequestId: _text(value['client_request_id']),
      submissionStatus: _text(value['submission_status']),
      byStatus: raw is Map
          ? {for (final s in FindingValidation.all) s: _count(raw[s])}
          : null,
      validationSummary: _text(value['validation_summary']),
      findingsWithFollowUp: value['findings_with_follow_up'] == null
          ? null
          : _count(value['findings_with_follow_up']),
    );
  }

  final String id;
  final String code;
  final String? visitedAt;
  final bool hasFinding;
  final int findingCount;

  /// Null untuk kunjungan input Admin.
  final String? clientRequestId;

  /// `DITERIMA` = tercatat di server. Bukan status validasi.
  final String? submissionStatus;

  /// Null bila server lama (belum mengirim hitungan).
  final Map<String, int>? byStatus;
  final String? validationSummary;
  final int? findingsWithFollowUp;

  bool get hasValidationInfo => validationSummary != null || byStatus != null;
}

/// Satu temuan pada detail kunjungan.
class InspectionFinding {
  const InspectionFinding({
    required this.id,
    required this.findingCode,
    required this.description,
    required this.photoCount,
    required this.validationStatus,
    this.assetLabel,
    this.suggestedTeamType,
    this.validationLabel,
    this.validationNote,
    this.validatedAt,
    this.hasFollowUp = false,
  });

  static InspectionFinding? tryParse(Object? value) {
    if (value is! Map) return null;
    final id = _text(value['id']);
    if (id == null) return null;
    return InspectionFinding(
      id: id,
      findingCode: _text(value['finding_code']) ?? '-',
      description: _text(value['description']) ?? '-',
      assetLabel: _text(value['asset_label']),
      suggestedTeamType: _text(value['suggested_team_type']),
      photoCount: _count(value['photo_count']),
      validationStatus: _text(value['validation_status']) ?? '',
      validationLabel: _text(value['validation_label']),
      validationNote: _text(value['validation_note']),
      validatedAt: _text(value['validated_at']),
      hasFollowUp: value['has_follow_up_work_order'] == true,
    );
  }

  final String id;
  final String findingCode;
  final String description;
  final String? assetLabel;
  final String? suggestedTeamType;
  final int photoCount;
  final String validationStatus;
  final String? validationLabel;

  /// Catatan koreksi/keputusan TL.
  final String? validationNote;
  final String? validatedAt;

  /// Sudah punya WO tindak lanjut (ID WO milik tim lain, tidak diekspos).
  final bool hasFollowUp;

  String get statusLabel =>
      validationLabel ?? FindingValidation.label(validationStatus);
  bool get needsCorrection =>
      validationStatus == FindingValidation.needsCorrection;
}

/// Detail kunjungan dari `GET /inspections/{id}`.
class InspectionDetail {
  const InspectionDetail({
    required this.summary,
    required this.findings,
    this.receivedAt,
    this.sectionName,
  });

  static InspectionDetail? tryParse(Object? value) {
    final summary = InspectionSummary.tryParse(value);
    if (summary == null || value is! Map) return null;
    final list = value['findings'];
    return InspectionDetail(
      summary: summary,
      receivedAt: _text(value['received_at']),
      sectionName: _text(value['section_name']),
      findings: [
        if (list is List)
          for (final f in list) ?InspectionFinding.tryParse(f),
      ],
    );
  }

  final InspectionSummary summary;
  final String? receivedAt;
  final String? sectionName;
  final List<InspectionFinding> findings;
}
