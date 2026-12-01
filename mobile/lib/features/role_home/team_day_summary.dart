import 'package:mobile/features/work_orders/data/work_order_read_api.dart';
import 'package:mobile/features/work_orders/data/work_order_source.dart';
import 'package:mobile/features/work_orders/models/work_order.dart';
import 'package:mobile/shared/widgets/wo_status_chip.dart';

/// Hasil memuat semua halaman `work-feed?scope=all&work_date=` untuk satu
/// tanggal kerja.
///
/// Server memfilter tanggal sebelum pagination (50 WO per halaman), jadi
/// halaman 1 saja belum tentu seluruh pekerjaan hari itu. [complete] hanya
/// true bila semua halaman termuat, jumlahnya cocok dengan `meta.total`,
/// dan data tidak berubah selama pemuatan.
class TeamDayLoad {
  const TeamDayLoad({
    required this.items,
    required this.serverTotal,
    required this.complete,
    this.cachedAt,
    this.incompleteReason,
  });

  /// Unik per UUID WO, urutan dari server.
  final List<WorkOrderItem> items;

  /// `meta.total` halaman pertama; offline = jumlah di cache HP.
  final int serverTotal;
  final bool complete;

  /// Terisi bila dari cache HP (offline).
  final DateTime? cachedAt;

  /// Alasan [complete] false, untuk ditampilkan apa adanya.
  final String? incompleteReason;
}

/// Batas halaman per pemuatan agar tidak membanjiri server
/// (10 × 50 = 500 WO per hari untuk satu tim).
const teamDayMaxPages = 10;

/// Memuat semua halaman pekerjaan [workDate] dari [source]. Galat halaman 1
/// diteruskan ke pemanggil; galat halaman berikutnya tidak membuang halaman
/// yang sudah termuat, tetapi hasilnya ditandai belum lengkap.
Future<TeamDayLoad> loadTeamDay(
  WorkOrderSource source,
  String workDate, {
  int maxPages = teamDayMaxPages,
}) async {
  final first = await source.day(workDate);
  final byId = <String, WorkOrderItem>{for (final wo in first.items) wo.id: wo};
  // Halaman offline tidak berhalaman: isinya semua yang tersimpan di HP.
  if (first.cachedAt != null) {
    return TeamDayLoad(
      items: byId.values.toList(),
      serverTotal: byId.length,
      complete: false,
      cachedAt: first.cachedAt,
      incompleteReason:
          'Offline: hanya WO yang pernah diunduh ke HP, bukan total terbaru '
          'server.',
    );
  }

  String? reason;
  var page = first.page;
  var lastPage = first.lastPage;
  var changed = false;
  while (page < lastPage) {
    if (page >= maxPages) {
      reason =
          'Baru $maxPages halaman pertama yang dimuat '
          '(${byId.length} dari ${first.total} WO).';
      break;
    }
    try {
      final next = await source.day(workDate, page: page + 1);
      for (final wo in next.items) {
        // WO yang bergeser ke halaman berikutnya tidak dihitung dua kali.
        byId[wo.id] = wo;
      }
      if (next.total != first.total) changed = true;
      page = next.page;
      lastPage = next.lastPage;
    } on WorkOrderReadError catch (e) {
      reason =
          'Halaman ${page + 1} gagal dimuat (${e.message}). Baru '
          '${byId.length} dari ${first.total} WO.';
      break;
    }
  }
  if (reason == null && (changed || byId.length != first.total)) {
    reason =
        'Data berubah saat dimuat (${byId.length} dari ${first.total} WO). '
        'Tarik ke bawah untuk memuat ulang.';
  }
  return TeamDayLoad(
    items: byId.values.toList(),
    serverTotal: first.total,
    complete: reason == null,
    incompleteReason: reason,
  );
}

/// Ringkasan pekerjaan tim HARSUS/ROW pada satu tanggal kerja, dihitung dari
/// WO yang dikirim server. Tidak ada target atau kuota buatan HP: WO
/// ROW/HARSUS diterbitkan Admin atau generator backend.
///
/// Status dipisah sesuai maknanya: hanya `SELESAI` yang berarti pekerjaan
/// tuntas. `SELESAI_DITERUSKAN` = dilimpahkan ke tim lain (bukan pekerjaan
/// fisik tim ini), `DIBATALKAN` = tidak dikerjakan, dan
/// `MENUNGGU_VERIFIKASI` = dilaporkan tetapi belum diverifikasi Admin.
class TeamDaySummary {
  const TeamDaySummary({
    required this.items,
    required this.byWorkType,
    required this.notStarted,
    required this.inProgress,
    required this.awaitingVerification,
    required this.done,
    required this.forwarded,
    required this.cancelled,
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
    final done = count({WoStatus.selesai});
    final forwarded = count({WoStatus.selesaiDiteruskan});
    final cancelled = count({WoStatus.dibatalkan});
    return TeamDaySummary(
      items: items,
      byWorkType: byType,
      notStarted: notStarted,
      inProgress: inProgress,
      awaitingVerification: awaiting,
      done: done,
      forwarded: forwarded,
      cancelled: cancelled,
      other:
          items.length -
          notStarted -
          inProgress -
          awaiting -
          done -
          forwarded -
          cancelled,
    );
  }

  /// Urut: yang perlu dikerjakan dulu, lalu yang sudah dilaporkan/ditutup.
  final List<WorkOrderItem> items;

  /// `RABAS` → 2, `PANGKAS` → 1, ...
  final Map<String, int> byWorkType;
  final int notStarted;
  final int inProgress;

  /// Dilaporkan selesai, menunggu verifikasi Admin (belum selesai).
  final int awaitingVerification;

  /// `SELESAI`: pekerjaan tuntas.
  final int done;

  /// `SELESAI_DITERUSKAN`: dilimpahkan ke tim lain.
  final int forwarded;

  /// `DIBATALKAN`.
  final int cancelled;

  /// Reschedule diajukan, dsb.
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
