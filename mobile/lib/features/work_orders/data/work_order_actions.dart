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

/// Grup outbox per WO: mulai dikirim sebelum laporan.
String woGroupKey(String workOrderId) => 'wo-$workOrderId';

/// Kiriman WO ini yang masih tersimpan di HP (belum diterima server).
class WoPendingWork {
  const WoPendingWork({this.entries = const []});

  final List<OutboxEntry> entries;

  OutboxEntry? get start =>
      entries.where((e) => e.kind == woStartKind).firstOrNull;
  OutboxEntry? get report =>
      entries.where((e) => e.kind == woReportKind).firstOrNull;
}

/// Aksi yang boleh ditampilkan, mengikuti aturan server
/// (`WorkOrderExecutionService`):
///
/// | Aksi | Status server |
/// |---|---|
/// | Mulai (`POST /start`) | `DITUGASKAN`, `DIJADWALKAN_ULANG` |
/// | Laporan (`POST /reports`) | `DITUGASKAN`, `DIJADWALKAN_ULANG`, `DIKERJAKAN` |
///
/// Alur aplikasi (M15): laporan dibuka setelah pekerjaan dimulai, baik
/// sudah diterima server (`DIKERJAKAN`) maupun masih di antrean HP.
/// Selama laporan WO ini belum diterima server, tidak ada aksi baru agar
/// tidak terjadi laporan ganda. Status tidak pernah diubah di HP.
class WoActions {
  const WoActions._({
    required this.canStart,
    required this.canReport,
    required this.reportTypes,
    this.notice,
  });

  factory WoActions.of(WorkOrderItem item, WoPendingWork pending) {
    final status = item.status;
    if (pending.report != null) {
      return const WoActions._(
        canStart: false,
        canReport: false,
        reportTypes: [],
        notice:
            'Laporan WO ini tersimpan di HP dan menunggu diterima server. '
            'Status WO berubah setelah server menerimanya.',
      );
    }
    final startable = _startable.contains(status);
    final reportable = _reportable.contains(status);
    final started =
        status == WoStatus.dikerjakan || (startable && pending.start != null);
    return WoActions._(
      canStart: startable && pending.start == null,
      canReport: reportable && started && item.reportTypes.isNotEmpty,
      reportTypes: reportable && started ? item.reportTypes : const [],
      notice: pending.start != null && status != WoStatus.dikerjakan
          ? 'Mulai pekerjaan tersimpan di HP dan dikirim otomatis saat ada '
                'sinyal. Laporan sudah boleh diisi.'
          : null,
    );
  }

  static const _startable = {WoStatus.ditugaskan, WoStatus.dijadwalkanUlang};
  static const _reportable = {
    WoStatus.ditugaskan,
    WoStatus.dijadwalkanUlang,
    WoStatus.dikerjakan,
  };

  final bool canStart;
  final bool canReport;

  /// `report_types` dari server yang boleh dibuka sekarang.
  final List<String> reportTypes;

  /// Keterangan antrean untuk petugas.
  final String? notice;

  bool get any => canStart || canReport;
}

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

  Future<WoPendingWork> pending(String ownerKey, String workOrderId) async =>
      WoPendingWork(
        entries: await OutboxRepository(
          local,
          ownerKey,
        ).pendingInGroup(woGroupKey(workOrderId)),
      );

  Future<StartResult> start({
    required FieldSession session,
    required WorkOrderItem item,
  }) async {
    final owner = session.accountKey;
    // Masih ada kiriman WO ini di antrean: ikut antre agar urutan terjaga.
    if ((await pending(owner, item.id)).entries.isNotEmpty) {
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
