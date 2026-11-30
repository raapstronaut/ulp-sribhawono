import 'package:mobile/core/api/api_client.dart';
import 'package:mobile/core/storage/local_database.dart';
import 'package:mobile/core/storage/outbox_repository.dart';
import 'package:mobile/features/auth/data/field_auth.dart';
import 'package:mobile/features/work_orders/data/work_order_read_api.dart';
import 'package:mobile/features/work_orders/models/work_order.dart';
import 'package:mobile/shared/widgets/wo_status_chip.dart';

/// Kiriman outbox untuk mulai pekerjaan.
const woStartKind = 'WO_START';

/// Kiriman outbox untuk laporan WO (lihat `ReportSubmitter`).
const woReportKind = 'WO_REPORT';

/// Pengajuan reschedule (`POST /work-orders/{id}/reschedules`).
const woRescheduleKind = 'WO_RESCHEDULE';

/// Pengajuan limpahan (`POST /work-orders/{id}/escalations`).
const woEscalationKind = 'WO_ESCALATION';

/// Laporan kendala (`POST /work-orders/{id}/issues`).
const woIssueKind = 'WO_ISSUE';

/// Grup outbox per WO: mulai, laporan, reschedule, dan limpahan dikirim
/// berurutan.
String woGroupKey(String workOrderId) => 'wo-$workOrderId';

/// Grup terpisah untuk kendala: kendala tetap terkirim walau kiriman lain
/// WO ini sedang gagal (mis. reschedule ditolak 409).
String woIssueGroupKey(String workOrderId) => 'wo-$workOrderId-issues';

/// Kiriman WO ini yang masih tersimpan di HP (belum diterima server).
class WoPendingWork {
  const WoPendingWork({this.entries = const []});

  final List<OutboxEntry> entries;

  OutboxEntry? _of(String kind) =>
      entries.where((e) => e.kind == kind).firstOrNull;

  OutboxEntry? get start => _of(woStartKind);
  OutboxEntry? get report => _of(woReportKind);
  OutboxEntry? get reschedule => _of(woRescheduleKind);
  OutboxEntry? get escalation => _of(woEscalationKind);

  /// Pengajuan (reschedule, limpahan, kendala) yang belum diterima server.
  List<OutboxEntry> get requests => [
    for (final e in entries)
      if (e.kind == woRescheduleKind ||
          e.kind == woEscalationKind ||
          e.kind == woIssueKind)
        e,
  ];
}

/// Aksi yang boleh ditampilkan, mengikuti aturan server
/// (`WorkOrderExecutionService`):
///
/// | Aksi | Status server | Aturan lain |
/// |---|---|---|
/// | Mulai | `DITUGASKAN`, `DIJADWALKAN_ULANG` | |
/// | Laporan | `DITUGASKAN`, `DIJADWALKAN_ULANG`, `DIKERJAKAN` | setelah mulai (alur M15) |
/// | Reschedule | sama dengan laporan | WO → `RESCHEDULE_DIAJUKAN` di server |
/// | Limpahan | sama dengan laporan | bukan P0; satu `MENUNGGU_ACC` per WO |
/// | Kendala | semua status non-terminal | |
///
/// Kiriman yang masih di HP ikut dihitung agar tidak ada pengajuan ganda
/// atau tindakan yang pasti ditolak server. Status tidak pernah diubah di HP.
class WoActions {
  const WoActions._({
    required this.canStart,
    required this.canReport,
    required this.reportTypes,
    required this.canReschedule,
    required this.canEscalate,
    required this.canReportIssue,
    this.escalationBlocked,
    this.notice,
  });

  factory WoActions.of(WorkOrderItem item, WoPendingWork pending) {
    final status = item.status;
    final active = !status.isClosed;
    final workable = _workable.contains(status);

    // Laporan atau reschedule di antrean: setelah diterima server, mulai,
    // laporan, reschedule, dan limpahan akan ditolak (status berubah).
    final blockingLabel = pending.report != null
        ? 'Laporan'
        : pending.reschedule != null
        ? 'Pengajuan reschedule'
        : null;
    if (blockingLabel != null) {
      return WoActions._(
        canStart: false,
        canReport: false,
        reportTypes: const [],
        canReschedule: false,
        canEscalate: false,
        canReportIssue: active,
        notice:
            '$blockingLabel WO ini tersimpan di HP dan menunggu diterima '
            'server. Status WO berubah setelah server menerimanya.',
      );
    }

    final startable = _startable.contains(status);
    final started =
        status == WoStatus.dikerjakan || (startable && pending.start != null);
    final escalationBlocked = !workable
        ? null
        : item.workType == 'P0'
        ? 'P0 adalah pekerjaan POSKO dan tidak dapat dilimpahkan. '
              'Gunakan reschedule atau laporkan kendala.'
        : item.hasPendingEscalation || pending.escalation != null
        ? 'WO ini sudah memiliki permintaan limpahan yang menunggu ACC.'
        : escalationTargets(item.teamType).isEmpty
        ? 'Tidak ada tim tujuan limpahan untuk WO ini.'
        : null;
    return WoActions._(
      canStart: startable && pending.start == null,
      canReport: workable && started && item.reportTypes.isNotEmpty,
      reportTypes: workable && started ? item.reportTypes : const [],
      canReschedule: workable,
      canEscalate: workable && escalationBlocked == null,
      canReportIssue: active,
      escalationBlocked: escalationBlocked,
      notice: pending.start != null && status != WoStatus.dikerjakan
          ? 'Mulai pekerjaan tersimpan di HP dan dikirim otomatis saat ada '
                'sinyal. Laporan sudah boleh diisi.'
          : null,
    );
  }

  static const _startable = {WoStatus.ditugaskan, WoStatus.dijadwalkanUlang};
  static const _workable = {
    WoStatus.ditugaskan,
    WoStatus.dijadwalkanUlang,
    WoStatus.dikerjakan,
  };

  final bool canStart;
  final bool canReport;

  /// `report_types` dari server yang boleh dibuka sekarang.
  final List<String> reportTypes;
  final bool canReschedule;
  final bool canEscalate;
  final bool canReportIssue;

  /// Alasan limpahan tidak tersedia (ditampilkan ke petugas), atau null.
  final String? escalationBlocked;

  /// Keterangan antrean untuk petugas.
  final String? notice;

  bool get any =>
      canStart || canReport || canReschedule || canEscalate || canReportIssue;
}

/// Tim dan jenis pekerjaan tujuan limpahan, sama dengan backend
/// (`WorkOrder::WORK_TYPES_BY_TEAM` dan aturan `createEscalation`: hanya ke
/// HARSUS atau ROW, bukan tim sendiri). API belum mengirim daftar ini.
Map<String, List<String>> escalationTargets(String teamType) => {
  for (final entry in const {
    'HARSUS': ['PEKERJAAN_KHUSUS'],
    'ROW': ['RABAS', 'PANGKAS', 'TEBANG'],
  }.entries)
    if (entry.key != teamType) entry.key: entry.value,
};

/// Hasil tombol "Mulai pekerjaan".
sealed class StartResult {
  const StartResult();
}

/// Server menerima: [item] = ringkasan WO dari respons (`DIKERJAKAN`).
class StartAccepted extends StartResult {
  const StartAccepted(this.item);
  final WorkOrderItem item;
}

/// Server tidak terjangkau: tersimpan di outbox, dikirim otomatis.
class StartQueued extends StartResult {
  const StartQueued();
}

/// Server menolak (mis. 409 status WO sudah berubah). Tidak diantrekan.
class StartRejected extends StartResult {
  const StartRejected(this.message);
  final String message;
}

/// Token tidak berlaku / akun nonaktif: sesi harus diakhiri.
class StartSessionInvalid extends StartResult {
  const StartSessionInvalid(this.message);
  final String message;
}

/// Mulai pekerjaan: langsung ke server bila bisa, antre di outbox bila
/// tidak. `POST /work-orders/{id}/start` idempoten di server (mengulang pada
/// WO yang sudah `DIKERJAKAN` = 200), jadi aman dikirim ulang.
class WorkOrderStarter {
  WorkOrderStarter({required this.api, required this.local, this.clock});

  final ApiClient api;
  final LocalDatabase local;
  final DateTime Function()? clock;

  Future<WoPendingWork> pending(String ownerKey, String workOrderId) async {
    final outbox = OutboxRepository(local, ownerKey);
    return WoPendingWork(
      entries: [
        ...await outbox.pendingInGroup(woGroupKey(workOrderId)),
        ...await outbox.pendingInGroup(woIssueGroupKey(workOrderId)),
      ],
    );
  }

  Future<StartResult> start({
    required FieldSession session,
    required WorkOrderItem item,
  }) async {
    final owner = session.accountKey;
    // Masih ada kiriman WO ini di antrean: ikut antre agar urutan terjaga.
    final ordered = await OutboxRepository(
      local,
      owner,
    ).pendingInGroup(woGroupKey(item.id));
    if (ordered.isNotEmpty) {
      return _queue(owner, item);
    }
    try {
      final result = await api.post(
        'work-orders/${item.id}/start',
        token: session.token,
        json: const {},
        parse: LiveWorkOrder.tryParse,
      );
      final live = result.data;
      if (live == null || live.id != item.id) {
        return const StartRejected('Format respons dari server tidak sesuai.');
      }
      return StartAccepted(
        WorkOrderItem.fromLive(live, routeOrder: item.routeOrder),
      );
    } on ApiTimeoutException {
      // Server mungkin sudah memulai; pengiriman ulang tetap aman.
      return _queue(owner, item);
    } on ApiConnectionException {
      return _queue(owner, item);
    } on ApiHttpException catch (e) {
      return switch (e.kind) {
        ApiErrorKind.unauthorized || ApiErrorKind.accountDisabled =>
          StartSessionInvalid(readErrorFrom(e).message),
        ApiErrorKind.server ||
        ApiErrorKind.tooManyRequests => await _queue(owner, item),
        ApiErrorKind.conflict => StartRejected(e.firstError),
        _ => StartRejected(readErrorFrom(e).message),
      };
    } on ApiException catch (e) {
      return StartRejected(readErrorFrom(e).message);
    }
  }

  Future<StartResult> _queue(String owner, WorkOrderItem item) async {
    await OutboxRepository(local, owner).enqueue(
      NewSubmission(
        kind: woStartKind,
        path: 'work-orders/${item.id}/start',
        // Server tidak membaca body; client_request_id ditambahkan outbox.
        payload: const {},
        formVersion: 1,
        groupKey: woGroupKey(item.id),
      ),
      now: clock?.call(),
    );
    return const StartQueued();
  }
}
