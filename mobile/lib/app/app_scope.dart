import 'package:flutter/widgets.dart';

import 'package:mobile/app/background_sync.dart';
import 'package:mobile/core/api/api_client.dart';

import 'package:mobile/core/location/location_service.dart';
import 'package:mobile/core/media/photo_capture.dart';
import 'package:mobile/core/media/photo_store.dart';
import 'package:mobile/core/storage/account_local_store.dart';
import 'package:mobile/core/storage/local_database.dart';
import 'package:mobile/core/storage/outbox_repository.dart';
import 'package:mobile/core/storage/outbox_store.dart';
import 'package:mobile/core/storage/session_store.dart';
import 'package:mobile/core/sync/outbox_media_store.dart';
import 'package:mobile/core/sync/outbox_sync_engine.dart';
import 'package:mobile/core/sync/sync_controller.dart';
import 'package:mobile/core/storage/cache_repositories.dart';
import 'package:mobile/features/auth/data/field_auth.dart';
import 'package:mobile/features/auth/data/session_manager.dart';
import 'package:mobile/features/reports/data/report_submitter.dart';
import 'package:mobile/features/pasila/data/pasila_api.dart';
import 'package:mobile/features/incidents/data/incident_submitter.dart';
import 'package:mobile/features/posko/data/p0_field.dart';
import 'package:mobile/features/pasila/data/pasila_submitter.dart';
import 'package:mobile/features/posko/data/dashboard_snapshot_store.dart';
import 'package:mobile/features/posko/data/p0_source.dart';
import 'package:mobile/features/posko/data/posko_ops_source.dart';
import 'package:mobile/features/work_orders/data/wo_request_submitter.dart';
import 'package:mobile/features/work_orders/data/work_order_actions.dart';
import 'package:mobile/features/work_orders/data/work_order_source.dart';

/// Semua dependensi aplikasi di satu tempat: API, repository, penyimpanan.
///
/// Layar mengambilnya lewat [AppScope.of], bukan membuat sendiri, sehingga
/// tes bisa memasang versi palsu dan fitur baru (PASILA, INSPEKSI, ROW,
/// HARSUS) cukup menambah satu field di sini.
class AppServices {
  AppServices({
    required this.auth,
    required this.sessions,
    required this.workOrdersFor,
    this.outbox = const EmptyOutboxStore(),
    PhotoStore? photos,
    PhotoCapture? camera,
    LocationService? location,
    LocalDatabase? local,
    OutboxMediaStore? outboxMedia,
    SyncController? sync,
    PoskoOpsSource Function(String token)? poskoOpsFor,
    DashboardSnapshotStore? dashboardSnapshots,
    ApiClient? fieldApi,
    this.pasilaOverride,
    this.p0Override,
  }) : fieldApi = fieldApi ?? ApiClient(),
       poskoOpsFor = poskoOpsFor ?? ApiPoskoOpsSource.new,
       dashboardSnapshots =
           dashboardSnapshots ?? MemoryDashboardSnapshotStore(),
       local = local ?? LocalDatabase(),
       outboxMedia = outboxMedia ?? OutboxMediaStore(),
       sync = sync ?? SyncController.disabled(),
       photos = photos ?? PhotoStore(),
       camera = camera ?? CameraPhotoCapture(),
       location = location ?? GeolocatorLocationService();

  /// Implementasi nyata: API Laravel dari `--dart-define=ULP_API_BASE_URL`,
  /// sesi terenkripsi di Android Keystore.
  factory AppServices.production() {
    final local = LocalDatabase();
    final sessions = SecureSessionStore();
    final media = OutboxMediaStore();
    return AppServices(
      auth: HttpFieldAuth(),
      sessions: sessions,
      workOrdersFor: (session) => ApiWorkOrderSource.forSession(
        session,
        cache: WorkOrderCacheRepository(local, session.accountKey),
      ),
      local: local,
      outbox: SqliteOutboxStore(local),
      outboxMedia: media,
      dashboardSnapshots: SqliteDashboardSnapshotStore(local),
      sync: SyncController(
        engine: OutboxSyncEngine(
          local: local,
          api: ApiClient(),
          credentials: () => credentialsFrom(sessions),
          media: media,
        ),
        onStillPending: scheduleBackgroundSyncOnce,
      ),
    );
  }

  final FieldAuth auth;
  final SessionStore sessions;

  /// Jumlah kiriman outbox per akun (logout, sesi berakhir).
  final OutboxStore outbox;

  /// SQLite lokal: cache, draf, outbox, referensi foto, status sinkron.
  /// Dibuka saat pertama dipakai.
  final LocalDatabase local;

  /// Penyimpanan lokal milik satu akun (`FieldSession.accountKey`).
  AccountLocalStore localStoreFor(String accountKey) =>
      AccountLocalStore(local, accountKey);

  /// Foto laporan/temuan yang tersimpan permanen per akun dan draf.
  final PhotoStore photos;

  /// Kamera HP (palsu di tes).
  final PhotoCapture camera;

  /// GPS HP untuk lokasi aktual pelaksanaan (palsu di tes).
  final LocationService location;

  /// Salinan foto yang dibekukan untuk kiriman outbox.
  final OutboxMediaStore outboxMedia;

  /// Pemicu sinkronisasi outbox (nonaktif di tes kecuali dipasang).
  final SyncController sync;

  /// SUBMIT laporan ke outbox lokal.
  ReportSubmitter get reportSubmitter =>
      ReportSubmitter(local: local, media: outboxMedia, photos: photos);

  /// Repository WO untuk token sesi yang sedang login. Dibuat ulang per
  /// token, jadi data akun sebelumnya tidak terbawa ke akun berikutnya.
  /// WO untuk sesi: token, cakupan tim, dan cache offline milik akun.
  final WorkOrderSource Function(FieldSession session) workOrdersFor;

  /// Klien API lapangan untuk aksi langsung (mis. mulai pekerjaan).
  final ApiClient fieldApi;

  /// Sumber PASILA palsu untuk tes; null = API sungguhan.
  final PasilaSource Function(FieldSession session)? pasilaOverride;

  /// PASILA untuk sesi: `GET /pasila` dengan cache offline milik akun.
  PasilaSource pasilaFor(FieldSession session) =>
      pasilaOverride?.call(session) ??
      ApiPasilaSource(
        session.token,
        api: fieldApi,
        local: local,
        ownerKey: session.accountKey,
      );

  /// Sumber P0 palsu untuk tes; null = API sungguhan.
  final P0Source Function(FieldSession session)? p0Override;

  /// P0 Posko tim untuk sesi: `GET /p0` dengan cache offline milik akun.
  P0Source p0For(FieldSession session) =>
      p0Override?.call(session) ??
      ApiP0Source(
        session.token,
        api: fieldApi,
        local: local,
        ownerKey: session.accountKey,
      );

  /// Temuan, laporan nihil, dan penutupan PASILA ke outbox.
  PasilaSubmitter get pasilaSubmitter =>
      PasilaSubmitter(local: local, media: outboxMedia, photos: photos);

  /// P0 lapangan (buat P0, jadikan temuan) ke outbox.
  P0FieldSubmitter get p0FieldSubmitter =>
      P0FieldSubmitter(local: local, media: outboxMedia, photos: photos);

  /// Laporan gangguan, pemulihan, dan koreksi ke outbox.
  IncidentSubmitter get incidentSubmitter =>
      IncidentSubmitter(local: local, media: outboxMedia, photos: photos);

  /// Reschedule, limpahan, dan kendala ke outbox.
  WoRequestSubmitter get woRequests => WoRequestSubmitter(local);

  /// Mulai pekerjaan: langsung ke server, atau antre di outbox.
  WorkOrderStarter get workOrderStarter =>
      WorkOrderStarter(api: fieldApi, local: local);

  /// PASILA dan P0 Posko tim (`GET /pasila`, `GET /p0`).
  final PoskoOpsSource Function(String token) poskoOpsFor;

  /// Angka Beranda terakhir dari server, untuk tampilan offline.
  final DashboardSnapshotStore dashboardSnapshots;

  /// Pengelola sesi. [authOverride] dipakai layar yang menerima auth lewat
  /// parameter (tes).
  SessionManager sessionManager([FieldAuth? authOverride]) => SessionManager(
    auth: authOverride ?? auth,
    store: sessions,
    outbox: outbox,
  );
}

/// Menyediakan [AppServices] ke seluruh pohon widget.
///
/// Isinya tidak berubah selama aplikasi berjalan, jadi tidak memicu
/// build ulang. State layar tetap dikelola oleh tiap layar.
class AppScope extends InheritedWidget {
  const AppScope({super.key, required this.services, required super.child});

  final AppServices services;

  static AppServices? _fallback;

  /// Boleh dipanggil dari `initState`. Bila tidak ada [AppScope] di atasnya
  /// (mis. tes yang memompa satu layar), dipakai implementasi produksi.
  static AppServices of(BuildContext context) =>
      context.getInheritedWidgetOfExactType<AppScope>()?.services ??
      (_fallback ??= AppServices.production());

  @override
  bool updateShouldNotify(AppScope oldWidget) => services != oldWidget.services;
}
