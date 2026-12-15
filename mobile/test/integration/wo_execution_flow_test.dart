// Integrasi M15 (DITUGASKAN → DIKERJAKAN → form → outbox → server →
// SELESAI/MENUNGGU_VERIFIKASI). Semua lapisan nyata: layar, SQLite (ffi),
// salinan foto, OutboxSyncEngine, ApiClient, ApiWorkOrderSource. Hanya
// server Laravel yang ditiru (FakeWoServer) dan kamera/GPS.
import 'dart:io';

import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:mobile/app/app_scope.dart';
import 'package:mobile/core/media/photo_store.dart';
import 'package:mobile/core/storage/local_database.dart';
import 'package:mobile/core/storage/outbox_repository.dart';
import 'package:mobile/core/storage/session_store.dart';
import 'package:mobile/core/sync/outbox_media_store.dart';
import 'package:mobile/core/sync/outbox_sync_engine.dart';
import 'package:mobile/core/sync/sync_controller.dart';
import 'package:mobile/core/theme/app_theme.dart';
import 'package:mobile/features/reports/screens/work_report_screen.dart';
import 'package:mobile/features/work_orders/data/work_order_read_api.dart';
import 'package:mobile/features/work_orders/data/work_order_source.dart';
import 'package:mobile/features/work_orders/models/work_order.dart';
import 'package:mobile/features/work_orders/screens/detail_wo_screen.dart';
import 'package:mobile/shared/widgets/photo_attachment_field.dart';
import 'package:sqflite_common_ffi/sqflite_ffi.dart';

import '../support/fake_location.dart';
import '../support/fake_photo_capture.dart';
import '../support/fake_posko_auth.dart';
import '../support/fake_wo_server.dart';
import '../support/work_feed_json.dart';

void main() {
  late Directory root;
  late LocalDatabase local;
  late FakeWoServer server;
  late AppServices services;
  final session = fakeSession();

  /// Jam mesin sinkron; dimajukan untuk melewati jeda backoff.
  late DateTime now;

  setUpAll(sqfliteFfiInit);
  setUp(() {
    root = Directory.systemTemp.createTempSync('ulp_m15_');
    local = LocalDatabase(
      dbFactory: databaseFactoryFfi,
      dbPath: '${root.path}${Platform.pathSeparator}m15.db',
    );
    server = FakeWoServer(token: session.token);
    now = DateTime.now();
  });
  tearDown(() {
    try {
      root.deleteSync(recursive: true);
    } on FileSystemException {
      // Windows mengunci file yang masih ditampilkan Image.file.
    }
  });

  /// IO nyata (SQLite, file, HTTP palsu) tidak berjalan di fake async.
  /// Dibatasi waktu nyata (bukan jumlah putaran) agar tetap stabil saat
  /// seluruh suite berjalan paralel dan mesin sedang sibuk.
  Future<void> settle(WidgetTester tester, {bool Function()? until}) async {
    final watch = Stopwatch()..start();
    var rounds = 0;
    while (watch.elapsed < const Duration(seconds: 30)) {
      await tester.runAsync(
        () => Future<void>.delayed(const Duration(milliseconds: 40)),
      );
      await tester.pump(const Duration(milliseconds: 50));
      rounds++;
      final idle = find.byType(CircularProgressIndicator).evaluate().isEmpty;
      if (rounds >= 4 && (until?.call() ?? idle)) break;
    }
    await tester.pump();
  }

  Future<void> pumpDetail(WidgetTester tester, Map<String, dynamic> wo) async {
    tester.view.devicePixelRatio = 1;
    tester.view.physicalSize = const Size(400, 1600);
    addTearDown(tester.view.reset);
    server.add(wo);
    final sessions = MemorySessionStore();
    await tester.runAsync(() => sessions.save(session.toJson()));
    final media = OutboxMediaStore(rootDir: () async => root);
    services = AppServices(
      auth: FakePoskoAuth(),
      sessions: sessions,
      workOrdersFor: (_) => throw UnimplementedError(),
      photos: PhotoStore(rootDir: () async => root),
      camera: FakePhotoCapture(),
      location: FakeLocationService(),
      local: local,
      outboxMedia: media,
      fieldApi: server.api(),
      sync: SyncController(
        engine: OutboxSyncEngine(
          local: local,
          api: server.api(),
          credentials: () async => SyncCredentials(
            ownerKey: session.accountKey,
            token: session.token,
          ),
          media: media,
          clock: () => now,
        ),
      ),
    );
    final source = ApiWorkOrderSource(
      session.token,
      // Posko akun = Posko WO di server tiruan.
      scope: const WorkOrderTeamScope(teamType: 'POSKO', poskoId: testPoskoId),
      api: WorkOrderReadApi(baseUrl: fakeBaseUrl, client: server.client),
    );
    await tester.pumpWidget(
      AppScope(
        services: services,
        child: MaterialApp(
          theme: AppTheme.light(),
          home: DetailWoScreen(
            item: WorkOrderItem.fromLive(LiveWorkOrder.fromJson(wo)),
            source: source,
          ),
        ),
      ),
    );
    await settle(tester);
  }

  Future<void> fillCompletionForm(WidgetTester tester) async {
    Future<void> photo(String label) async {
      await tester.tap(
        find.descendant(
          of: find.ancestor(
            of: find.text(label),
            matching: find.byType(PhotoAttachmentField),
          ),
          matching: find.text('Ambil foto'),
        ),
      );
      await settle(tester);
    }

    await photo('Foto Before *');
    await photo('Foto After *');
    await tester.tap(find.text('Ambil lokasi saya'));
    await tester.pump();
    await tester.tap(find.widgetWithText(FilterChip, '0'));
    await tester.enterText(find.byType(TextField).first, '3');
    await tester.pump();
  }

  /// Jalankan [op] di zona tes (seperti layar) dan pompa sampai selesai.
  /// Menunggunya lewat runAsync bisa macet di belakang transaksi SQLite
  /// yang dimulai layar di zona tes.
  Future<T> drive<T>(WidgetTester tester, Future<T> Function() op) async {
    var done = false;
    final future = op().whenComplete(() => done = true);
    await settle(tester, until: () => done);
    return future;
  }

  bool onDetail() =>
      find.byType(WorkReportScreen).evaluate().isEmpty &&
      find.byType(DetailWoScreen).evaluate().isNotEmpty;

  testWidgets('offline penuh: mulai + laporan antre, terkirim berurutan, '
      'status SELESAI hanya dari server', (tester) async {
    server.online = false;
    await pumpDetail(tester, serverWo(1));

    // DITUGASKAN: hanya Mulai pekerjaan.
    expect(find.text('Mulai pekerjaan'), findsOneWidget);
    expect(find.text('Laporkan selesai'), findsNothing);

    await tester.tap(find.text('Mulai pekerjaan'));
    await settle(
      tester,
      until: () =>
          find
              .textContaining('Mulai pekerjaan tersimpan di HP')
              .evaluate()
              .isNotEmpty &&
          find.text('Laporkan selesai').evaluate().isNotEmpty,
    );
    expect(
      find.textContaining('Mulai pekerjaan tersimpan di HP'),
      findsWidgets,
    );
    // Status tetap dari server (belum diterima): chip Ditugaskan.
    expect(find.text('Ditugaskan'), findsWidgets);
    expect(find.text('Dikerjakan'), findsNothing);

    await tester.tap(find.text('Laporkan selesai'));
    await settle(tester);
    expect(find.byType(WorkReportScreen), findsOneWidget);
    await fillCompletionForm(tester);
    await tester.tap(find.text('Kirim laporan'));
    await settle(tester, until: onDetail);

    // Laporan menunggu di HP: tidak ada aksi baru, status belum berubah.
    expect(find.byType(DetailWoScreen), findsOneWidget);
    expect(
      find.textContaining('Laporan WO ini tersimpan di HP'),
      findsOneWidget,
    );
    expect(find.text('Laporkan selesai'), findsNothing);
    expect(find.text('Mulai pekerjaan'), findsNothing);
    expect(server.statusOf(woId(1)), 'DITUGASKAN');
    final queued = await drive(
      tester,
      () => OutboxRepository(local, session.accountKey).pending(),
    );
    expect(queued.map((e) => e.kind), ['WO_START', 'WO_REPORT']);
    // Isian draf ikut terhapus saat laporan masuk outbox.
    final drafts = await drive(
      tester,
      () => services.localStoreFor(session.accountKey).drafts.list(),
    );
    expect(drafts, isEmpty);

    // Sinyal kembali setelah jeda backoff percobaan offline (30 dtk).
    server.online = true;
    now = now.add(const Duration(minutes: 5));
    await drive(tester, services.sync.requestSync);
    await settle(
      tester,
      until: () => find.text('Selesai').evaluate().isNotEmpty,
    );

    expect(server.log.where((l) => l.startsWith('POST')).toList(), [
      'POST start ${woId(1)}',
      'POST reports ${woId(1)}',
    ]);
    expect(server.reports[woId(1)], hasLength(1));
    // Status SELESAI berasal dari server (PEMASANGAN_SELESAI).
    expect(server.statusOf(woId(1)), 'SELESAI');
    expect(find.text('Selesai'), findsWidgets);
    // Pemberitahuan antrean di Detail hilang setelah server menerima.
    expect(find.textContaining('Laporan WO ini tersimpan di HP'), findsNothing);
    expect(
      find.textContaining('Mulai pekerjaan tersimpan di HP'),
      findsNothing,
    );
    expect(find.text('Laporkan selesai'), findsNothing);

    // Sinkron ulang tidak membuat laporan ganda.
    await drive(tester, services.sync.requestSync);
    expect(server.reports[woId(1)], hasLength(1));
    await drive(tester, local.close);
  });

  testWidgets('online: mulai langsung, P0 ke MENUNGGU_VERIFIKASI dari server', (
    tester,
  ) async {
    await pumpDetail(tester, serverWo(2, workType: 'P0'));

    await tester.tap(find.text('Mulai pekerjaan'));
    await settle(
      tester,
      until: () =>
          find.text('Pekerjaan dimulai.').evaluate().isNotEmpty &&
          find.text('Laporkan selesai').evaluate().isNotEmpty,
    );
    expect(find.text('Pekerjaan dimulai.'), findsOneWidget);
    expect(server.statusOf(woId(2)), 'DIKERJAKAN');
    // P0 tidak menerima laporan "APKUK sudah lengkap".
    expect(find.text('Sudah lengkap'), findsNothing);

    await tester.tap(find.text('Laporkan selesai'));
    await settle(tester);
    // P0: tanpa jumlah APKUK.
    expect(find.text('Jumlah APKUK terpasang *'), findsNothing);
    expect(find.text('Hasil: pekerjaan selesai'), findsOneWidget);

    Future<void> photo(String label) async {
      await tester.tap(
        find.descendant(
          of: find.ancestor(
            of: find.text(label),
            matching: find.byType(PhotoAttachmentField),
          ),
          matching: find.text('Ambil foto'),
        ),
      );
      await settle(tester);
    }

    await photo('Foto Before *');
    await photo('Foto After *');
    await tester.tap(find.text('Ambil lokasi saya'));
    await tester.pump();
    await tester.tap(find.widgetWithText(FilterChip, '1'));
    await tester.pump();
    await tester.tap(find.text('Kirim laporan'));
    await settle(
      tester,
      until: () =>
          onDetail() && find.text('Menunggu Verifikasi').evaluate().isNotEmpty,
    );

    expect(server.statusOf(woId(2)), 'MENUNGGU_VERIFIKASI');
    expect(find.text('Menunggu Verifikasi'), findsWidgets);
    expect(find.text('Laporkan selesai'), findsNothing);
    await drive(tester, local.close);
  });

  testWidgets('konflik saat mulai (WO sudah berubah di server)', (
    tester,
  ) async {
    await pumpDetail(tester, serverWo(3));
    // Admin mengubah WO setelah daftar dimuat.
    server.workOrders[woId(3)]!
      ..['status'] = 'DIBATALKAN'
      ..['status_label'] = 'Dibatalkan';

    await tester.tap(find.text('Mulai pekerjaan'));
    await settle(
      tester,
      until: () => find.text('Mulai pekerjaan').evaluate().isEmpty,
    );

    expect(
      find.text('WO berstatus Dibatalkan; tindakan ini tidak dapat dilakukan.'),
      findsOneWidget,
    );
    // Detail dimuat ulang dari server: tidak ada aksi untuk WO batal.
    expect(find.text('Mulai pekerjaan'), findsNothing);
    expect(find.text('Laporkan selesai'), findsNothing);
    expect(
      await drive(
        tester,
        () => OutboxRepository(local, session.accountKey).pendingCount(),
      ),
      0,
    );
    await drive(tester, local.close);
  });
}
