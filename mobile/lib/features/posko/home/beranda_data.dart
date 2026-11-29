import 'package:mobile/shared/widgets/wo_status_chip.dart';
import 'package:mobile/core/time/wib_format.dart';
import 'package:mobile/features/work_orders/models/work_order.dart';

/// Shift berjalan dari `GET /bootstrap` (`current_shift`).
class CurrentShift {
  const CurrentShift({
    required this.code,
    required this.name,
    required this.time,
    required this.operationalDate,
  });

  static CurrentShift? fromBootstrap(Map<String, dynamic> bootstrap) {
    final raw = bootstrap['current_shift'];
    if (raw is! Map || raw['code'] == null) return null;
    return CurrentShift(
      code: raw['code'].toString(),
      name: (raw['name'] ?? '').toString(),
      time: (raw['time'] ?? '').toString(),
      operationalDate: (raw['operational_date'] ?? '').toString(),
    );
  }

  final String code;
  final String name;

  /// `08:00–16:00 WIB`
  final String time;

  /// `2026-10-24`. Shift C setelah 00:00 tetap memakai tanggal hari sebelumnya.
  final String operationalDate;

  String get label => name.isEmpty ? 'Shift $code' : 'Shift $code · $name';

  /// `Sabtu, 24 Okt`
  String get dateLabel => formatDateLabel(operationalDate);

  bool includes(WorkOrderItem item) =>
      item.workDate == operationalDate && item.shiftCode == code;
}

class BerandaData {
  const BerandaData({
    required this.teamName,
    required this.shiftLabel,
    required this.shiftSchedule,
    required this.woTarget,
    required this.woDone,
    required this.woInProgress,
    required this.pendingSyncCount,
    required this.nextTask,
    required this.pasilaSummary,
    this.hasUnreadNotifications = false,
  });

  /// Menghitung progres shift berjalan dari daftar WO server.
  factory BerandaData.fromWorkOrders({
    required String teamName,
    required CurrentShift? shift,
    required List<WorkOrderItem> active,
    required List<WorkOrderItem> history,
  }) {
    final inShift = shift == null
        ? const <WorkOrderItem>[]
        : [...active, ...history]
              .where(shift.includes)
              .where((wo) => wo.status != WoStatus.dibatalkan)
              .toList();

    // Laporan terkirim (termasuk yang menunggu verifikasi) dihitung selesai
    // dari sisi tim; ACC Admin tidak menambah pekerjaan lapangan.
    final done = inShift
        .where(
          (wo) =>
              wo.status == WoStatus.selesai ||
              wo.status == WoStatus.selesaiDiteruskan ||
              wo.status == WoStatus.menungguVerifikasi,
        )
        .length;
    final inProgress = inShift
        .where((wo) => wo.status == WoStatus.dikerjakan)
        .length;

    final actionable = active.where((wo) => wo.canAct).toList();
    final next =
        actionable
            .where((wo) => wo.status == WoStatus.dikerjakan)
            .firstOrNull ??
        actionable.firstOrNull;

    return BerandaData(
      teamName: teamName,
      shiftLabel: shift?.label ?? 'Shift belum tersedia',
      shiftSchedule: shift == null
          ? ''
          : '${shift.dateLabel} · ${shift.time.replaceAll(' WIB', '')}',
      woTarget: inShift.length,
      woDone: done,
      woInProgress: inProgress,
      // Antrean offline belum dibuat; belum ada laporan yang menunggu.
      pendingSyncCount: 0,
      nextTask: next == null ? null : NextTask.fromItem(next),
      pasilaSummary: 'Segera tersedia',
    );
  }

  final String teamName;
  final String shiftLabel;
  final String shiftSchedule;
  final int woTarget;
  final int woDone;
  final int woInProgress;
  final int pendingSyncCount;
  final NextTask? nextTask;
  final String pasilaSummary;
  final bool hasUnreadNotifications;

  int get woNotStarted => woTarget - woDone - woInProgress;
  int get woRemaining => woTarget - woDone;
}

class NextTask {
  const NextTask({
    required this.code,
    required this.status,
    required this.title,
    required this.subtitle,
    this.item,
  });

  factory NextTask.fromItem(WorkOrderItem item) => NextTask(
    code: item.code,
    status: item.displayStatus,
    title: item.title,
    subtitle: [
      'Penyulang ${item.feeder}',
      if (item.targetQuantity != null) 'Kurang ${item.targetQuantity} APKUK',
    ].join(' · '),
    item: item,
  );

  final String code;
  final WoStatus status;
  final String title;
  final String subtitle;
  final WorkOrderItem? item;
}
