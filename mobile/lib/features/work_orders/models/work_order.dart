import 'package:mobile/features/work_orders/data/work_order_read_api.dart';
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
    this.cachedAt,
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
        scheduledStartAt: parseApiTime(wo.scheduledStartAt),
        poskoName: wo.poskoName,
        p0Code: wo.p0Code,
        p0SessionCode: wo.p0SessionCode,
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
    );
  }

  final String id;
  final String code;

  /// Status tersimpan di server.
  final WoStatus status;
  final String workType;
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

  /// Terisi bila data ini dari cache HP (offline): waktu unduh terakhir.
  final DateTime? cachedAt;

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

  String get workTypeLabel => switch (workType) {
    'PEMASANGAN_APKUK' => 'Pemasangan APKUK',
    'P0' => 'Pekerjaan P0',
    'PEKERJAAN_KHUSUS' => 'Pekerjaan khusus',
    _ => workType,
  };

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
    cachedAt: cachedAt ?? this.cachedAt,
  );
}

class WoHistoryEntry {
  const WoHistoryEntry({
    required this.status,
    required this.title,
    required this.detail,
  });

  final WoStatus status;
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

const _rescheduleLabels = {
  'MENUNGGU_ACC': 'Reschedule diajukan',
  'DISETUJUI': 'Reschedule disetujui',
  'DITOLAK': 'Reschedule ditolak',
};

/// Riwayat dari data detail API, terbaru di atas.
/// API belum mengirim waktu reschedule/limpahan/kendala, jadi urutannya
/// mengikuti jenis kejadian, bukan jam.
List<WoHistoryEntry> buildHistory(
  WorkOrderItem item,
  LiveWorkOrderDetail detail,
) {
  final entries = <WoHistoryEntry>[];

  for (final issue in detail.issues.reversed) {
    entries.add(
      WoHistoryEntry(
        status: WoStatus.terlambat,
        title: 'Kendala dilaporkan',
        detail: issue['status'] == 'SELESAI'
            ? 'Sudah ditindaklanjuti Admin'
            : 'Menunggu tindak lanjut Admin',
      ),
    );
  }

  for (final esc in detail.escalations.reversed) {
    entries.add(
      WoHistoryEntry(
        status: WoStatus.selesaiDiteruskan,
        title: 'Limpahan ke ${esc['target_team_type'] ?? 'tim lain'}',
        detail: switch (esc['status']) {
          'DISETUJUI' => 'Disetujui Admin',
          'DITOLAK' => 'Ditolak Admin',
          _ => 'Menunggu ACC Admin',
        },
      ),
    );
  }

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
          ?_verificationLabels[verification],
          if (note.isNotEmpty) 'Catatan Admin: $note',
        ].join(' · '),
      ),
    );
  }

  for (final reschedule in detail.reschedules.reversed) {
    final date = reschedule['proposed_work_date']?.toString();
    final shift = reschedule['proposed_shift_code'];
    entries.add(
      WoHistoryEntry(
        status: WoStatus.rescheduleDiajukan,
        title:
            _rescheduleLabels[reschedule['status']] ?? 'Pengajuan reschedule',
        detail: [
          'Usulan',
          if (date != null) formatDateLabel(date),
          if (shift != null) 'Shift $shift',
        ].join(' '),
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
