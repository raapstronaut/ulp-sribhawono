import 'package:mobile/features/work_orders/models/work_order.dart';
import 'package:mobile/shared/widgets/wo_status_chip.dart';

/// Ringkasan pekerjaan tim HARSUS/ROW pada satu tanggal kerja, dihitung dari
/// WO yang dikirim server (`work-feed?scope=all&work_date=`). Tidak ada
/// target atau kuota buatan HP: WO ROW/HARSUS diterbitkan Admin atau
/// generator backend.
class TeamDaySummary {
  const TeamDaySummary({
    required this.items,
    required this.byWorkType,
    required this.notStarted,
    required this.inProgress,
    required this.awaitingVerification,
    required this.done,
    required this.other,
  });

  factory TeamDaySummary.of(List<WorkOrderItem> items) {
    final byType = <String, int>{};
    for (final wo in items) {
      byType[wo.workType] = (byType[wo.workType] ?? 0) + 1;
    }
    int count(Set<WoStatus> statuses) =>
        items.where((wo) => statuses.contains(wo.status)).length;
    final notStarted = count({WoStatus.ditugaskan, WoStatus.dijadwalkanUlang});
    final inProgress = count({WoStatus.dikerjakan});
    final awaiting = count({WoStatus.menungguVerifikasi});
    final done = count({WoStatus.selesai, WoStatus.selesaiDiteruskan});
    return TeamDaySummary(
      items: items,
      byWorkType: byType,
      notStarted: notStarted,
      inProgress: inProgress,
      awaitingVerification: awaiting,
      done: done,
      other: items.length - notStarted - inProgress - awaiting - done,
    );
  }

  /// Urut: yang perlu dikerjakan dulu, lalu yang sudah dilaporkan/ditutup.
  final List<WorkOrderItem> items;

  /// `RABAS` → 2, `PANGKAS` → 1, ...
  final Map<String, int> byWorkType;
  final int notStarted;
  final int inProgress;
  final int awaitingVerification;
  final int done;

  /// Reschedule diajukan, dibatalkan, dsb.
  final int other;

  int get total => items.length;

  /// Urutan tampil jenis tindakan: urutan baku ROW, lalu jenis lain.
  List<MapEntry<String, int>> get workTypes {
    const order = ['RABAS', 'PANGKAS', 'TEBANG', 'PEKERJAAN_KHUSUS'];
    int rank(String t) {
      final i = order.indexOf(t);
      return i < 0 ? order.length : i;
    }

    return byWorkType.entries.toList()
      ..sort((a, b) => rank(a.key).compareTo(rank(b.key)));
  }
}
