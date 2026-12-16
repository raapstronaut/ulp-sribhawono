/// Relasi WO induk dan anak hasil limpahan (WP-09A B1).
///
/// Semua nilai dari server. Jenis limpahan `null` (legacy) tidak pernah
/// ditebak. WO tim lain hanya berupa ringkasan teks; detail dan fotonya
/// tidak boleh dibuka ([RelatedWorkOrder.accessible] false).
library;

/// Ringkasan WO terkait (anak atau induk).
class RelatedWorkOrder {
  const RelatedWorkOrder({
    required this.id,
    required this.code,
    required this.teamType,
    required this.workType,
    required this.status,
    required this.statusLabel,
    required this.accessible,
    this.escalationId,
    this.escalationKind,
  });

  static RelatedWorkOrder? tryParse(Object? value) {
    if (value is! Map) return null;
    final id = _text(value['id']);
    final code = _text(value['code']);
    if (id == null || code == null) return null;
    return RelatedWorkOrder(
      id: id,
      code: code,
      teamType: _text(value['team_type']) ?? '',
      workType: _text(value['work_type']) ?? '',
      status: _text(value['status']) ?? '',
      statusLabel:
          _text(value['status_label']) ?? _text(value['status']) ?? '-',
      // Hanya `true` yang membuka akses; selain itu dianggap tertutup.
      accessible: value['accessible'] == true,
      escalationId: _text(value['escalation_id']),
      escalationKind: _text(value['escalation_kind']),
    );
  }

  final String id;
  final String code;
  final String teamType;
  final String workType;
  final String status;
  final String statusLabel;

  /// Server: akun ini boleh membuka WO tersebut.
  final bool accessible;

  /// Hanya pada WO induk (dari sisi WO anak).
  final String? escalationId;
  final String? escalationKind;

  /// WO sumber sudah diteruskan: bukan selesai fisik.
  bool get isForwarded => status == 'SELESAI_DITERUSKAN';
}

/// Satu limpahan beserta jenis dan WO tindak lanjutnya.
class EscalationLink {
  const EscalationLink({
    required this.id,
    required this.status,
    required this.kind,
    this.childWorkOrderId,
    this.child,
  });

  static EscalationLink? tryParse(Object? value) {
    if (value is! Map) return null;
    final id = _text(value['id']);
    if (id == null) return null;
    return EscalationLink(
      id: id,
      status: _text(value['status']) ?? '',
      kind: _text(value['escalation_kind']),
      childWorkOrderId: _text(value['child_work_order_id']),
      child: RelatedWorkOrder.tryParse(value['child_work_order']),
    );
  }

  final String id;
  final String status;

  /// `UTAMA` / `INDEPENDEN`; null = legacy atau server lama.
  final String? kind;
  final String? childWorkOrderId;
  final RelatedWorkOrder? child;

  String get kindLabel => escalationKindLabel(kind);
}

/// Label jenis limpahan. Null tidak ditebak.
String escalationKindLabel(String? kind) => switch (kind) {
  'UTAMA' => 'Limpahan utama',
  'INDEPENDEN' => 'Limpahan independen',
  null || '' => 'Belum diklasifikasi (legacy)',
  _ => kind,
};

/// Penjelasan singkat jenis limpahan untuk petugas.
String? escalationKindHint(String? kind) => switch (kind) {
  'UTAMA' =>
    'WO asal diteruskan dan ditutup sebagai Selesai Diteruskan; pekerjaan '
        'dilanjutkan WO tindak lanjut.',
  'INDEPENDEN' => 'WO tindak lanjut berdiri sendiri; WO asal tetap berjalan.',
  _ => null,
};

/// Relasi dari `GET /work-orders/{id}`.
class WoRelations {
  const WoRelations({this.parent, this.escalations = const []});

  static const none = WoRelations();

  factory WoRelations.fromDetail(Map<String, dynamic> detail) {
    final list = detail['escalations'];
    return WoRelations(
      parent: RelatedWorkOrder.tryParse(detail['parent_work_order']),
      escalations: [
        if (list is List)
          for (final e in list) ?EscalationLink.tryParse(e),
      ],
    );
  }

  /// Pada WO anak limpahan: WO induknya. Null untuk WO biasa.
  final RelatedWorkOrder? parent;
  final List<EscalationLink> escalations;

  EscalationLink? linkFor(String escalationId) {
    for (final e in escalations) {
      if (e.id == escalationId) return e;
    }
    return null;
  }

  bool get isEmpty => parent == null && escalations.isEmpty;
}

String? _text(Object? value) {
  final text = value?.toString().trim() ?? '';
  return text.isEmpty ? null : text;
}
