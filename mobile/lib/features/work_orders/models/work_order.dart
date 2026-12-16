import 'package:mobile/features/work_orders/data/work_order_read_api.dart';
import 'package:mobile/features/work_orders/models/wo_relations.dart';
import 'package:mobile/shared/widgets/server_photos.dart';
import 'package:mobile/shared/widgets/wo_status_chip.dart';
import 'package:mobile/core/time/wib_format.dart';
import 'package:mobile/core/location/geo_point.dart';

/// WO yang ditampilkan di layar Beranda, Daftar WO, dan Detail WO.
/// Dibangun dari respons API (`LiveWorkOrder`), bukan data karangan.
class WorkOrderItem {
  const WorkOrderItem({
    required this.id,
    required this.code,
    required this.status,
    required this.workType,
    required this.targetLabel,
    required this.feeder,
    required this.section,
    this.isOverdue = false,
    this.latitude,
    this.longitude,
    this.targetQuantity,
    this.lastInstalled,
    this.workDate,
    this.shiftCode,
    this.dueAt,
    this.notes,
    this.routeOrder,
    this.reportTypes = const [],
    this.history = const [],
    this.scheduledStartAt,
    this.poskoName,
    this.p0Code,
    this.p0SessionCode,
    this.p0SourceType,
    this.verification,
    this.cachedAt,
    this.requestRows = const {},
    this.teamType = '',
    this.source,
    this.targetRevision,
    this.workCycle,
    this.priorityRequeued = false,
    this.targetType,
    this.idPohon,
    this.treeOrigin,
    this.reportRequiresIdPohon,
    this.relations = WoRelations.none,
  });

  factory WorkOrderItem.fromLive(LiveWorkOrder wo, {int? routeOrder}) =>
      WorkOrderItem(
        id: wo.id,
        code: wo.code,
        status: WoStatus.fromApi(wo.status),
        workType: wo.workType,
        targetLabel: wo.targetLabel,
        feeder: wo.feeder,
        section: wo.section,
        isOverdue: wo.isOverdue,
        latitude: wo.hasCoordinates ? wo.latitude : null,
        longitude: wo.hasCoordinates ? wo.longitude : null,
        targetQuantity: wo.targetQuantity,
        workDate: wo.workDate,
        shiftCode: wo.shiftCode,
        dueAt: parseApiTime(wo.dueAt),
        notes: wo.notes,
        routeOrder: routeOrder,
        reportTypes: wo.reportTypes,
        teamType: wo.teamType,
        source: wo.source,
        scheduledStartAt: parseApiTime(wo.scheduledStartAt),
        poskoName: wo.poskoName,
        p0Code: wo.p0Code,
        p0SessionCode: wo.p0SessionCode,
        p0SourceType: wo.p0SourceType,
        targetRevision: wo.targetRevision,
        workCycle: wo.workCycle,
        priorityRequeued: wo.priorityRequeued,
        targetType: wo.targetType,
        idPohon: wo.idPohon,
        treeOrigin: wo.treeOrigin,
        reportRequiresIdPohon: wo.reportRequiresIdPohon,
      );

  /// Melengkapi WO dari daftar dengan riwayat dari `GET /work-orders/{id}`.
  factory WorkOrderItem.fromDetail(
    LiveWorkOrderDetail detail, {
    int? routeOrder,
  }) {
    final base = WorkOrderItem.fromLive(detail.item, routeOrder: routeOrder);
    final installed = detail.reports
        .map((r) => r['installed_quantity'])
        .whereType<num>()
        .map((n) => n.toInt())
        .lastOrNull;
    return base.copyWith(
      lastInstalled: installed,
      history: buildHistory(base, detail),
      verification: WoVerification.latest(detail.reports),
      requestRows: {
        'reschedules': detail.reschedules,
        'escalations': detail.escalations,
        'issues': detail.issues,
      },
      relations: WoRelations.fromDetail(detail.raw),
    );
  }

  final String id;
  final String code;

  /// Status tersimpan di server.
  final WoStatus status;
  final String workType;

  /// Tim pelaksana (`team_type`: POSKO, HARSUS, ROW).
  final String teamType;

  /// `ADMIN_MANUAL` / `SYSTEM` / `ESCALATION`.
  final String? source;

  /// WP-04. Dibekukan bersama kiriman outbox agar server dapat menolak
  /// pekerjaan untuk target/siklus lama (409). Null = server lama.
  final int? targetRevision;
  final int? workCycle;

  /// Target WO diganti TL; WO berada di urutan terakhir jadwalnya.
  final bool priorityRequeued;

  /// WP-09A B2: jenis target dari server (`POHON`/`LOKASI`/`ASET`/
  /// `TIANG_APKUK`), ID POHON target, sumber pohon, dan apakah laporan
  /// wajib mengisi ID POHON. Semua null untuk server lama.
  final String? targetType;
  final String? idPohon;
  final String? treeOrigin;
  final bool? reportRequiresIdPohon;

  /// WP-09A B1: WO induk/anak limpahan. Kosong sampai detail dimuat.
  final WoRelations relations;

  /// Server mengisi ID POHON dari target; klien menampilkannya read-only.
  bool get vegetationIdLocked =>
      isRow &&
      reportRequiresIdPohon == false &&
      targetType == 'POHON' &&
      (idPohon?.isNotEmpty ?? false);

  /// Server mewajibkan ID POHON pada laporan (target lokasi).
  bool get vegetationIdRequired => isRow && reportRequiresIdPohon == true;

  String? get treeOriginLabel => switch (treeOrigin) {
    'SPS' => 'Pohon data SPS',
    'INTERNAL' => 'Pohon internal TL',
    _ => null,
  };

  /// Field revisi untuk setiap mutasi WO (`start`, `reports`, `reschedules`,
  /// `escalations`, `issues`). Kosong bila server belum mengirim revisi.
  Map<String, dynamic> get revisionFields => {
    'target_revision': ?targetRevision,
    'work_cycle': ?workCycle,
  };
  final String targetLabel;
  final String feeder;
  final String section;
  final bool isOverdue;
  final double? latitude;
  final double? longitude;

  /// Jumlah APKUK yang perlu dipasang (khusus WO APKUK).
  final int? targetQuantity;

  /// Jumlah terpasang pada laporan terakhir, bila ada.
  final int? lastInstalled;
  final String? workDate;
  final String? shiftCode;
  final DateTime? dueAt;
  final String? notes;

  /// Urutan pada daftar aktif (urut batas waktu). Null untuk WO yang sudah ditutup.
  final int? routeOrder;
  final List<String> reportTypes;

  /// Terbaru di atas. Kosong sampai detail dimuat.
  final List<WoHistoryEntry> history;

  /// Mulai jadwal (jam WIB, lihat [parseApiTime]).
  final DateTime? scheduledStartAt;
  final String? poskoName;

  /// Khusus WO P0: kode P0 dan sesi PASILA asalnya.
  final String? p0Code;
  final String? p0SessionCode;

  /// Khusus WO P0: `PASILA_FINDING` / `INSPECTION_FINDING`.
  final String? p0SourceType;

  /// Hasil verifikasi Admin atas laporan terakhir. Null sampai detail
  /// dimuat atau bila belum ada laporan. Hanya dibaca; ACC/tolak dilakukan
  /// Admin di Web.
  final WoVerification? verification;

  bool get isP0 => workType == 'P0';

  /// Terisi bila data ini dari cache HP (offline): waktu unduh terakhir.
  final DateTime? cachedAt;

  /// Pengajuan dari detail server (`reschedules`, `escalations`,
  /// `issues`), dibaca lewat `WoRequest.fromDetail`. Kosong sampai detail
  /// dimuat.
  final Map<String, List<Map<String, dynamic>>> requestRows;

  /// Ada limpahan yang masih menunggu ACC di server (server menolak
  /// limpahan kedua).
  bool get hasPendingEscalation => (requestRows['escalations'] ?? const []).any(
    (e) => e['status'] == 'MENUNGGU_ACC',
  );

  bool get isApkuk => workType == 'PEMASANGAN_APKUK';
  bool get isClosed => status.isClosed;

  /// Status yang ditampilkan: WO aktif yang lewat batas waktu tampil "Terlambat".
  WoStatus get displayStatus =>
      isOverdue && !isClosed ? WoStatus.terlambat : status;

  /// Mulai, lapor, dan reschedule hanya untuk status ini (lihat MOBILE_API_GUIDE).
  bool get canAct =>
      status == WoStatus.ditugaskan ||
      status == WoStatus.dijadwalkanUlang ||
      status == WoStatus.dikerjakan;

  /// Jenis laporan "selesai" sesuai work type: APKUK = pemasangan,
  /// lainnya (P0, HARSUS, ROW) = pekerjaan selesai.
  String get completionReportType =>
      reportTypes.contains('PEMASANGAN_SELESAI') || isApkuk
      ? 'PEMASANGAN_SELESAI'
      : 'PEKERJAAN_SELESAI';

  bool get canReportAlreadyComplete =>
      reportTypes.contains('TEMUAN_SUDAH_LENGKAP');

  String get title => isApkuk ? 'Tiang $targetLabel' : targetLabel;

  String get workTypeLabel => workTypeLabelOf(workType);

  /// Asal WO (`source`): Admin, generator backend, atau limpahan.
  String? get sourceLabel => switch (source) {
    'ADMIN_MANUAL' => 'Ditetapkan Admin',
    'SYSTEM' => 'Diterbitkan sistem (generator backend)',
    'ESCALATION' => 'Limpahan dari tim lain (di-ACC Admin)',
    null || '' => null,
    _ => source,
  };

  /// Label target ROW dari snapshot server, biasanya ID POHON dan nama pohon.
  String get vegetationIdentity => isRow ? targetLabel : '';

  bool get isRow =>
      teamType == 'ROW' &&
      const {'RABAS', 'PANGKAS', 'TEBANG'}.contains(workType);

  String? get shiftName => shiftCode == null ? null : 'Shift $shiftCode';

  bool get hasCoordinates => targetLocation != null;

  /// Koordinat TARGET pekerjaan (tiang/titik) dari server, untuk navigasi.
  /// Berbeda dari lokasi aktual pelaksanaan (`ActualLocation`) yang diambil
  /// dari GPS HP saat melapor.
  TargetLocation? get targetLocation {
    final lat = latitude;
    final lng = longitude;
    if (lat == null || lng == null) return null;
    final point = GeoPoint(lat, lng);
    return point.isValid ? TargetLocation(point, label: title) : null;
  }

  String get coordinates => hasCoordinates
      ? '${latitude!.toStringAsFixed(5)}, ${longitude!.toStringAsFixed(5)}'
      : 'Belum ada koordinat';

  WorkOrderItem copyWith({
    int? lastInstalled,
    List<WoHistoryEntry>? history,
    DateTime? cachedAt,
    Map<String, List<Map<String, dynamic>>>? requestRows,
    WoVerification? verification,
    int? targetRevision,
    int? workCycle,
    WoRelations? relations,
  }) => WorkOrderItem(
    id: id,
    code: code,
    status: status,
    workType: workType,
    targetLabel: targetLabel,
    feeder: feeder,
    section: section,
    isOverdue: isOverdue,
    latitude: latitude,
    longitude: longitude,
    targetQuantity: targetQuantity,
    lastInstalled: lastInstalled ?? this.lastInstalled,
    workDate: workDate,
    shiftCode: shiftCode,
    dueAt: dueAt,
    notes: notes,
    routeOrder: routeOrder,
    reportTypes: reportTypes,
    history: history ?? this.history,
    scheduledStartAt: scheduledStartAt,
    poskoName: poskoName,
    p0Code: p0Code,
    p0SessionCode: p0SessionCode,
    p0SourceType: p0SourceType,
    verification: verification ?? this.verification,
    cachedAt: cachedAt ?? this.cachedAt,
    requestRows: requestRows ?? this.requestRows,
    teamType: teamType,
    source: source,
    targetRevision: targetRevision ?? this.targetRevision,
    workCycle: workCycle ?? this.workCycle,
    priorityRequeued: priorityRequeued,
    targetType: targetType,
    idPohon: idPohon,
    treeOrigin: treeOrigin,
    reportRequiresIdPohon: reportRequiresIdPohon,
    relations: relations ?? this.relations,
  );
}

/// Keputusan Admin atas satu laporan WO (`reports[].verification_status`).
class WoVerification {
  const WoVerification({
    required this.status,
    required this.reportType,
    this.note,
    this.occurredAt,
    this.personnel = const [],
  });

  /// Laporan terbaru (urut `occurred_at`) yang perlu atau sudah diverifikasi.
  /// Laporan `TIDAK_PERLU` diverifikasi dilewati.
  static WoVerification? latest(List<Map<String, dynamic>> reports) {
    final sorted = [...reports]
      ..sort((a, b) => '${b['occurred_at']}'.compareTo('${a['occurred_at']}'));
    for (final r in sorted) {
      final status = r['verification_status']?.toString() ?? '';
      if (status.isEmpty || status == 'TIDAK_PERLU') continue;
      final note = r['verification_note']?.toString().trim() ?? '';
      return WoVerification(
        status: status,
        reportType: r['report_type']?.toString() ?? '',
        note: note.isEmpty ? null : note,
        occurredAt: parseApiTime(r['occurred_at']?.toString()),
        personnel: r['personnel'] is List
            ? [for (final p in r['personnel'] as List) '$p']
            : const [],
      );
    }
    return null;
  }

  /// `MENUNGGU_VERIFIKASI` / `DISETUJUI` / `DITOLAK`.
  final String status;
  final String reportType;
  final String? note;
  final DateTime? occurredAt;
  final List<String> personnel;

  bool get pending => status == 'MENUNGGU_VERIFIKASI';
  bool get approved => status == 'DISETUJUI';
  bool get rejected => status == 'DITOLAK';

  String get label => _verificationLabels[status] ?? status;
}

/// Label jenis pekerjaan (sama dengan `WorkOrder::WORK_TYPE_LABELS`).
String workTypeLabelOf(String workType) => switch (workType) {
  'PEMASANGAN_APKUK' => 'Pemasangan APKUK',
  'P0' => 'Pekerjaan P0',
  'PEKERJAAN_KHUSUS' => 'Pekerjaan khusus',
  'RABAS' => 'Rabas',
  'PANGKAS' => 'Pangkas',
  'TEBANG' => 'Tebang',
  _ => workType,
};

/// Label sumber masalah P0 (sama dengan `P0Item::SOURCE_LABELS`).
String p0SourceLabel(String? sourceType) => switch (sourceType) {
  'PASILA_FINDING' => 'Temuan PASILA',
  'INSPECTION_FINDING' => 'Temuan inspeksi tervalidasi',
  null || '' => 'Sumber tidak tercatat',
  _ => sourceType,
};

class WoHistoryEntry {
  const WoHistoryEntry({
    required this.status,
    required this.title,
    required this.detail,
    this.photos = const [],
  });

  final WoStatus status;

  /// Foto bukti di server untuk entri ini (laporan).
  final List<ServerPhotoRef> photos;
  final String title;
  final String detail;
}

const _reportLabels = {
  'PEMASANGAN_SELESAI': 'Laporan selesai',
  'TEMUAN_SUDAH_LENGKAP': 'Dilaporkan APKUK sudah lengkap',
  'PEKERJAAN_SELESAI': 'Laporan pekerjaan selesai',
};

const _verificationLabels = {
  'MENUNGGU_VERIFIKASI': 'Menunggu verifikasi Admin',
  'DISETUJUI': 'Diterima Admin',
  'DITOLAK': 'Ditolak Admin',
};

/// Versi laporan (WP-04): koreksi TL membuat versi baru, versi lama tetap
/// ada. Hanya `is_current = true` yang berlaku. Null untuk server lama.
String? _reportVersionLabel(Map<String, dynamic> report) {
  final revision = report['report_revision'];
  final isCorrection = report['is_correction'] == true;
  final isCurrent = report['is_current'];
  final reason = report['correction_reason']?.toString().trim() ?? '';
  final parts = [
    if (isCorrection)
      'Koreksi TL${revision is num ? ' (versi ${revision.toInt()})' : ''}'
          '${reason.isEmpty ? '' : ': $reason'}',
    if (isCurrent == false) 'Digantikan versi koreksi',
    if (isCurrent == true &&
        (isCorrection || (revision is num && revision > 1)))
      'Versi berlaku',
  ];
  return parts.isEmpty ? null : parts.join(' · ');
}

/// Riwayat pelaksanaan dari detail API (laporan lalu penugasan), terbaru di
/// atas. Reschedule, limpahan, dan kendala tampil di kartu Pengajuan
/// (`WoRequest`) bersama keputusan Admin.
List<WoHistoryEntry> buildHistory(
  WorkOrderItem item,
  LiveWorkOrderDetail detail,
) {
  final entries = <WoHistoryEntry>[];

  final reports = [...detail.reports]
    ..sort((a, b) => '${b['occurred_at']}'.compareTo('${a['occurred_at']}'));
  for (final report in reports) {
    final when = parseApiTime(report['occurred_at']?.toString());
    final people = report['personnel'] is List
        ? (report['personnel'] as List).join(', ')
        : '';
    final quantity = report['installed_quantity'];
    final verification = report['verification_status']?.toString();
    final note = report['verification_note']?.toString().trim() ?? '';
    entries.add(
      WoHistoryEntry(
        status: switch (verification) {
          'MENUNGGU_VERIFIKASI' => WoStatus.menungguVerifikasi,
          'DITOLAK' => WoStatus.terlambat,
          _ => WoStatus.selesai,
        },
        title:
            _reportLabels[report['report_type']] ??
            '${report['report_type'] ?? 'Laporan'}',
        detail: [
          if (when != null) formatWibDateTime(when),
          if (quantity is num) 'Terpasang ${quantity.toInt()} bh',
          if (people.isNotEmpty) people,
          ?_reportVersionLabel(report),
          ?_verificationLabels[verification],
          if (note.isNotEmpty) 'Catatan Admin: $note',
        ].join(' · '),
        photos: ServerPhotoRef.workOrderPhotos(item.id, report['photos']),
      ),
    );
  }

  entries.add(
    WoHistoryEntry(
      status: WoStatus.ditugaskan,
      title: 'Ditugaskan',
      detail: [
        if (item.workDate != null) formatDateLabel(item.workDate!),
        ?item.shiftName,
      ].join(' · '),
    ),
  );
  return entries;
}
