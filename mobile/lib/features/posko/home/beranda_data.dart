import 'package:mobile/shared/widgets/wo_status_chip.dart';
import 'package:mobile/core/time/wib_format.dart';
import 'package:mobile/features/posko/data/posko_ops_source.dart';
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

  /// Kunci snapshot offline: `2026-10-24/A`.
  String get key => '$operationalDate/$code';

  String get label => name.isEmpty ? 'Shift $code' : 'Shift $code · $name';

  /// `Sabtu, 24 Okt`
  String get dateLabel => formatDateLabel(operationalDate);

  bool includes(WorkOrderItem item) =>
      item.workDate == operationalDate && item.shiftCode == code;

  bool includesP0(P0Summary p0) =>
      p0.workDate == operationalDate && p0.shiftCode == code;
}

/// Progres WO APKUK shift berjalan, dihitung dari `work-feed`.
///
/// Penyebut = jumlah WO APKUK yang benar-benar dijadwalkan server untuk
/// shift ini (bukan angka target tetap). Kuota resmi per shift belum
/// dikirim API.
class ApkukProgress {
  const ApkukProgress({
    required this.total,
    required this.done,
    required this.inProgress,
  });

  factory ApkukProgress.fromWorkOrders(
    CurrentShift? shift,
    List<WorkOrderItem> active,
    List<WorkOrderItem> history,
  ) {
    if (shift == null) return const ApkukProgress.empty();
    // Satu WO bisa muncul di active dan history bila ditutup di antara dua
    // permintaan; hitung sekali dan pakai status tertutup (history).
    final byId = <String, WorkOrderItem>{
      for (final wo in [...active, ...history]) wo.id: wo,
    };
    final inShift = byId.values
        .where(shift.includes)
        .where((wo) => wo.isApkuk && wo.status != WoStatus.dibatalkan)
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
    return ApkukProgress(
      total: inShift.length,
      done: done,
      inProgress: inProgress,
    );
  }

  const ApkukProgress.empty() : total = 0, done = 0, inProgress = 0;

  factory ApkukProgress.fromJson(Map<String, dynamic> json) => ApkukProgress(
    total: (json['total'] as num?)?.toInt() ?? 0,
    done: (json['done'] as num?)?.toInt() ?? 0,
    inProgress: (json['in_progress'] as num?)?.toInt() ?? 0,
  );

  final int total;
  final int done;
  final int inProgress;

  int get notStarted => total - done - inProgress;
  int get remaining => total - done;

  Map<String, dynamic> toJson() => {
    'total': total,
    'done': done,
    'in_progress': inProgress,
  };
}

/// P0 shift berjalan dari `GET /p0`. P0 tidak punya target minimal per shift
/// (P0Service), jadi yang ditampilkan adalah P0 yang ada di shift ini.
class P0ShiftProgress {
  const P0ShiftProgress({
    required this.total,
    required this.done,
    required this.awaitingVerification,
  });

  factory P0ShiftProgress.fromItems(
    CurrentShift? shift,
    List<P0Summary> items,
  ) {
    final inShift = shift == null
        ? const <P0Summary>[]
        : items
              .where(shift.includesP0)
              .where((p0) => p0.stage != 'TIDAK_DILANJUTKAN')
              .toList();
    return P0ShiftProgress(
      total: inShift.length,
      // Selesai hanya bila WO P0 SELESAI (setelah verifikasi Admin), §7.
      done: inShift.where((p0) => p0.workOrderStatus == 'SELESAI').length,
      awaitingVerification: inShift
          .where((p0) => p0.workOrderStatus == 'MENUNGGU_VERIFIKASI')
          .length,
    );
  }

  factory P0ShiftProgress.fromJson(Map<String, dynamic> json) =>
      P0ShiftProgress(
        total: (json['total'] as num?)?.toInt() ?? 0,
        done: (json['done'] as num?)?.toInt() ?? 0,
        awaitingVerification:
            (json['awaiting_verification'] as num?)?.toInt() ?? 0,
      );

  final int total;
  final int done;
  final int awaitingVerification;

  Map<String, dynamic> toJson() => {
    'total': total,
    'done': done,
    'awaiting_verification': awaitingVerification,
  };
}

/// Ringkasan PASILA untuk kartu Beranda.
class PasilaCardData {
  const PasilaCardData(this.session);

  /// Sesi shift berjalan: `is_current`, atau tanggal operasional + shift sama.
  factory PasilaCardData.fromSessions(
    CurrentShift? shift,
    List<PasilaSessionSummary> sessions,
  ) {
    final current =
        sessions.where((s) => s.isCurrent).firstOrNull ??
        (shift == null
            ? null
            : sessions
                  .where(
                    (s) =>
                        s.operationalDate == shift.operationalDate &&
                        s.shiftCode == shift.code,
                  )
                  .firstOrNull);
    return PasilaCardData(current);
  }

  final PasilaSessionSummary? session;

  /// Sesi dibuat server; aplikasi tidak pernah membuatnya (§6).
  String get status {
    final s = session;
    if (s == null) return 'Sesi shift ini belum dibuat server';
    if (s.isClosed) {
      return switch (s.closureOutcome) {
        'NIHIL' => 'Ditutup · nihil',
        'ADA_TEMUAN' => 'Ditutup · ${s.findingCount} temuan',
        _ => 'Sesi sudah ditutup',
      };
    }
    return switch (s.patrolStatus) {
      'ADA_TEMUAN' => '${s.findingCount} temuan · sesi belum ditutup',
      'NIHIL' => 'Nihil · sesi belum ditutup',
      _ => 'Patroli belum ada laporan',
    };
  }

  /// Section patroli, atau keterangan bila Admin belum menentukan.
  String? get detail {
    final s = session;
    if (s == null) return null;
    return s.sectionLabel ?? 'Section menunggu penentuan Admin';
  }

  bool get done => session?.isClosed ?? false;
}

/// Semua angka Beranda POSKO. Setiap bagian bisa kosong bila endpoint-nya
/// gagal; bagian lain tetap tampil.
class BerandaData {
  const BerandaData({
    required this.poskoName,
    required this.teamName,
    required this.shiftLabel,
    required this.shiftSchedule,
    required this.apkuk,
    required this.activeCount,
    required this.activeInProgress,
    required this.nextTask,
    this.pasila,
    this.p0,
    this.hasUnreadNotifications = false,
  });

  factory BerandaData.fromApi({
    required String poskoName,
    required String teamName,
    required CurrentShift? shift,
    required List<WorkOrderItem> active,
    required List<WorkOrderItem> history,
    List<PasilaSessionSummary>? pasilaSessions,
    List<P0Summary>? p0Items,
  }) {
    final actionable = active.where((wo) => wo.canAct).toList();
    final next =
        actionable
            .where((wo) => wo.status == WoStatus.dikerjakan)
            .firstOrNull ??
        actionable.firstOrNull;

    return BerandaData(
      poskoName: poskoName,
      teamName: teamName,
      shiftLabel: _shiftLabel(shift),
      shiftSchedule: _shiftSchedule(shift),
      apkuk: ApkukProgress.fromWorkOrders(shift, active, history),
      activeCount: active.length,
      activeInProgress: active
          .where((wo) => wo.status == WoStatus.dikerjakan)
          .length,
      nextTask: next == null ? null : NextTask.fromItem(next),
      pasila: pasilaSessions == null
          ? null
          : PasilaCardData.fromSessions(shift, pasilaSessions),
      p0: p0Items == null ? null : P0ShiftProgress.fromItems(shift, p0Items),
    );
  }

  /// Hanya identitas dan shift (sebelum data server tiba).
  factory BerandaData.identity({
    required String poskoName,
    required String teamName,
    required CurrentShift? shift,
  }) => BerandaData(
    poskoName: poskoName,
    teamName: teamName,
    shiftLabel: _shiftLabel(shift),
    shiftSchedule: _shiftSchedule(shift),
    apkuk: const ApkukProgress.empty(),
    activeCount: 0,
    activeInProgress: 0,
    nextTask: null,
  );

  /// Snapshot offline (tanpa tugas berikutnya; detail WO butuh server).
  factory BerandaData.fromSnapshot(
    Map<String, dynamic> json, {
    required String poskoName,
    required String teamName,
    required CurrentShift? shift,
  }) {
    final pasila = json['pasila'];
    return BerandaData(
      poskoName: poskoName,
      teamName: teamName,
      shiftLabel: _shiftLabel(shift),
      shiftSchedule: _shiftSchedule(shift),
      apkuk: ApkukProgress.fromJson(_map(json['apkuk'])),
      activeCount: (json['active_count'] as num?)?.toInt() ?? 0,
      activeInProgress: (json['active_in_progress'] as num?)?.toInt() ?? 0,
      nextTask: null,
      pasila: json.containsKey('pasila')
          ? PasilaCardData(
              pasila is Map
                  ? PasilaSessionSummary.fromSnapshot(_map(pasila))
                  : null,
            )
          : null,
      p0: json['p0'] is Map ? P0ShiftProgress.fromJson(_map(json['p0'])) : null,
    );
  }

  final String poskoName;

  /// Nama tim (akun) Posko, mis. `Tim Pugung A`.
  final String teamName;
  final String shiftLabel;
  final String shiftSchedule;
  final ApkukProgress apkuk;

  /// Semua WO berjalan tim (APKUK dan P0) dari `work-feed?scope=active`.
  final int activeCount;
  final int activeInProgress;
  final NextTask? nextTask;

  /// Null = data PASILA tidak tersedia (galat/belum dimuat).
  final PasilaCardData? pasila;

  /// Null = data P0 tidak tersedia (galat/belum dimuat).
  final P0ShiftProgress? p0;
  final bool hasUnreadNotifications;

  /// Angka yang disimpan di HP untuk tampilan offline. Tidak berisi token,
  /// nama petugas, atau koordinat.
  Map<String, dynamic> toSnapshot({
    required CurrentShift shift,
    required DateTime fetchedAt,
  }) => {
    'shift': shift.key,
    'fetched_at': fetchedAt.toUtc().toIso8601String(),
    'apkuk': apkuk.toJson(),
    'active_count': activeCount,
    'active_in_progress': activeInProgress,
    if (pasila != null) 'pasila': pasila!.session?.toJson(),
    if (p0 != null) 'p0': p0!.toJson(),
  };

  BerandaData copyWith({PasilaCardData? pasila, P0ShiftProgress? p0}) =>
      BerandaData(
        poskoName: poskoName,
        teamName: teamName,
        shiftLabel: shiftLabel,
        shiftSchedule: shiftSchedule,
        apkuk: apkuk,
        activeCount: activeCount,
        activeInProgress: activeInProgress,
        nextTask: nextTask,
        pasila: pasila ?? this.pasila,
        p0: p0 ?? this.p0,
        hasUnreadNotifications: hasUnreadNotifications,
      );
}

String _shiftLabel(CurrentShift? shift) =>
    shift?.label ?? 'Shift belum tersedia';

String _shiftSchedule(CurrentShift? shift) => shift == null
    ? ''
    : '${shift.dateLabel} · ${shift.time.replaceAll(' WIB', '')}';

Map<String, dynamic> _map(Object? value) =>
    value is Map ? Map<String, dynamic>.from(value) : <String, dynamic>{};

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
