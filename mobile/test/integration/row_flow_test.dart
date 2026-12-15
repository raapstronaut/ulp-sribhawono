// Integrasi M19 ROW: dashboard tim (work-feed aktif + hari ini dari filter
// server) → Detail WO ROW (identitas pohon, tindakan dari Admin) → mulai →
// laporan kondisi sebelum/sesudah + foto BEFORE/AFTER + GPS + personel lewat
// outbox (termasuk offline) → MENUNGGU_VERIFIKASI dari server.
// Layar, SQLite (ffi), salinan foto, OutboxSyncEngine, ApiClient, dan
// ApiWorkOrderSource (dengan cache) nyata; hanya Laravel, kamera, dan GPS
// yang ditiru. Tidak ada WO yang dibuat di HP.
import 'dart:io';

import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:mobile/app/app_scope.dart';
import 'package:mobile/core/media/photo_store.dart';
import 'package:mobile/core/storage/cache_repositories.dart';
import 'package:mobile/core/storage/local_database.dart';
import 'package:mobile/core/storage/outbox_repository.dart';
import 'package:mobile/core/storage/session_store.dart';
import 'package:mobile/core/sync/outbox_media_store.dart';
import 'package:mobile/core/sync/outbox_sync_engine.dart';
import 'package:mobile/core/sync/sync_controller.dart';
import 'package:mobile/core/theme/app_theme.dart';
import 'package:mobile/features/auth/data/field_auth.dart';
import 'package:mobile/features/reports/screens/work_report_screen.dart';
import 'package:mobile/features/role_home/team_home_screen.dart';
import 'package:mobile/features/work_orders/data/work_order_read_api.dart';
import 'package:mobile/features/work_orders/data/work_order_source.dart';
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
  late DateTime now;
  final session = fakeSession(username: 'row_uji', role: 'ROW', id: 7);

  setUpAll(sqfliteFfiInit);
  setUp(() {
    root = Directory.systemTemp.createTempSync('ulp_row_flow_');
    local = LocalDatabase(
      dbFactory: databaseFactoryFfi,
      dbPath: '${root.path}${Platform.pathSeparator}row.db',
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

  Future<T> drive<T>(WidgetTester tester, Future<T> Function() op) async {
    var done = false;
    final future = op().whenComplete(() => done = true);
    await settle(tester, until: () => done);
    return future;
  }

  bool shows(String text) => find.textContaining(text).evaluate().isNotEmpty;

  /// WO ROW dari Admin/generator backend. DATA CONTOH khusus tes.
  Map<String, dynamic> rowWo(
    int n, {
    String workType = 'PANGKAS',
    String status = 'DITUGASKAN',
    String date = '2026-10-24',
    String source = 'SYSTEM',
  }) {
    final wo = woJson(
      n,
      teamType: 'ROW',
      workType: workType,
      status: status,
      workDate: date,
      quantity: null,
    );
    return {
      ...wo,
      'code': 'WO-ROW-${date.replaceAll('-', '')}-000$n',
      'source': source,
      'posko': null,
      'target': {
        ...(wo['target'] as Map<String, dynamic>),
        'label': '10020$n · Bambu · JP-1$n',
      },
    };
  }

  Future<void> pumpDashboard(WidgetTester tester) async {
    tester.view.devicePixelRatio = 1;
    tester.view.physicalSize = const Size(420, 2400);
    addTearDown(tester.view.reset);
    final sessions = MemorySessionStore();
    await tester.runAsync(() => sessions.save(session.toJson()));
    final media = OutboxMediaStore(rootDir: () async => root);
    services = AppServices(
      auth: FakePoskoAuth(role: 'ROW'),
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
      scope: const WorkOrderTeamScope(teamType: 'ROW'),
      api: WorkOrderReadApi(baseUrl: fakeBaseUrl, client: server.client),
      cache: WorkOrderCacheRepository(local, session.accountKey),
    );
    await tester.pumpWidget(
      AppScope(
        services: services,
        child: MaterialApp(
          theme: AppTheme.light(),
          home: TeamHomeScreen(
            session: session,
            role: FieldRole.row,
            source: source,
            onOpenWork: () {},
          ),
        ),
      ),
    );
    await settle(tester, until: () => shows('PEKERJAAN HARI INI'));
    await settle(tester);
  }

  Future<void> openWo(WidgetTester tester, String label) async {
    await tester.tap(find.text(label).last);
    await settle(tester, until: () => shows('RIWAYAT'));
    await tester.pump(const Duration(seconds: 1));
  }

  Future<void> photo(WidgetTester tester, String label) async {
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

  testWidgets('dashboard ROW: aktif + pekerjaan hari ini per tindakan dan '
      'status dari filter server', (tester) async {
    server
      ..add(rowWo(1))
      ..add(rowWo(2, workType: 'RABAS', status: 'SELESAI'))
      ..add(rowWo(3, workType: 'TEBANG', date: '2026-10-25'));
    await pumpDashboard(tester);

    // Hari ini = tanggal operasional shift dari bootstrap, disaring server.
    expect(server.log, contains('GET work-feed all 2026-10-24'));
    expect(find.text('2'), findsWidgets); // aktif: PANGKAS hari ini + TEBANG
    expect(find.text('Pangkas 1'), findsOneWidget);
    expect(find.text('Rabas 1'), findsOneWidget);
    expect(find.text('Tebang 1'), findsNothing); // besok, bukan hari ini
    expect(find.text('100201 · Bambu · JP-11'), findsWidgets);
    expect(find.text('100202 · Bambu · JP-12'), findsOneWidget);

    await openWo(tester, '100201 · Bambu · JP-11');
    expect(find.text('Identitas pohon / titik vegetasi'), findsOneWidget);
    expect(find.text('Tindakan: PANGKAS'), findsOneWidget);
    expect(shows('Diterbitkan sistem (generator backend)'), isTrue);
    expect(find.text('REOG'), findsOneWidget); // penyulang
    expect(find.text('-5.20000, 105.70000'), findsOneWidget); // GPS target
    expect(find.text('Mulai pekerjaan'), findsOneWidget);
    // ROW boleh mengajukan limpahan (ke HARSUS) dan kendala.
    expect(find.text('Limpahkan'), findsOneWidget);
    expect(find.text('Kendala'), findsOneWidget);
    await drive(tester, local.close);
  });

  testWidgets('pelaksanaan ROW offline: kondisi sebelum/sesudah wajib, '
      'antre di HP, terkirim, MENUNGGU_VERIFIKASI dari server', (tester) async {
    server.add(rowWo(4, workType: 'TEBANG', source: 'ADMIN_MANUAL'));
    await pumpDashboard(tester);
    await openWo(tester, '100204 · Bambu · JP-14');
    expect(find.text('Tindakan: TEBANG'), findsOneWidget);
    expect(shows('Ditetapkan Admin'), isTrue);

    server.online = false;
    await tester.tap(find.text('Mulai pekerjaan'));
    await settle(tester, until: () => shows('Laporkan selesai'));
    await tester.tap(find.text('Laporkan selesai'));
    await settle(
      tester,
      until: () => find.byType(PhotoAttachmentField).evaluate().length >= 2,
    );
    await tester.pump(const Duration(seconds: 1));
    expect(find.text('Kondisi sebelum *'), findsOneWidget);
    expect(find.text('Kondisi sesudah *'), findsOneWidget);
    expect(find.text('Catatan (opsional)'), findsNothing);

    await photo(tester, 'Foto Before *');
    await photo(tester, 'Foto After *');
    await tester.tap(find.text('Ambil lokasi saya'));
    await tester.pump();
    await tester.tap(find.widgetWithText(FilterChip, '1'));
    await tester.pump();

    // Kondisi kosong: ditahan di HP dengan pesan per isian.
    await tester.ensureVisible(find.text('Kirim laporan'));
    await tester.tap(find.text('Kirim laporan'));
    await tester.pump();
    expect(
      find.text('Kondisi sebelum wajib diisi (minimal 5 karakter).'),
      findsOneWidget,
    );
    expect(
      find.text('Kondisi sesudah wajib diisi (minimal 5 karakter).'),
      findsOneWidget,
    );
    expect(find.byType(WorkReportScreen), findsOneWidget);

    await tester.enterText(
      find.byKey(const ValueKey('row_condition_before')),
      'Pohon bambu condong ke JTM, jarak 0,5 m',
    );
    await tester.enterText(
      find.byKey(const ValueKey('row_condition_after')),
      'Pohon ditebang, jalur jaringan bersih',
    );
    await tester.pump();
    expect(shows('wajib diisi (minimal 5 karakter)'), isFalse);

    // WP-05: jarak hasil ukur + satuan wajib; tanpa itu ditahan di HP.
    await tester.ensureVisible(find.text('Kirim laporan'));
    await tester.tap(find.text('Kirim laporan'));
    await tester.pump();
    expect(find.byType(WorkReportScreen), findsOneWidget);
    expect(shows('Jarak hasil ukur wajib diisi'), isTrue);
    await tester.ensureVisible(
      find.byKey(const ValueKey('row_distance_value')),
    );
    await tester.enterText(
      find.byKey(const ValueKey('row_distance_value')),
      '3,2',
    );
    await tester.tap(find.text('M').last);
    await tester.pump();
    await tester.ensureVisible(find.text('Kirim laporan'));
    await tester.tap(find.text('Kirim laporan'));
    await settle(
      tester,
      until: () =>
          find.byType(WorkReportScreen).evaluate().isEmpty &&
          shows('Laporan WO ini tersimpan di HP'),
    );

    final queued = await drive(
      tester,
      () => OutboxRepository(local, session.accountKey).pending(),
    );
    expect(queued.map((e) => e.kind), ['WO_START', 'WO_REPORT']);
    expect(server.statusOf(woId(4)), 'DITUGASKAN');

    // Sinyal kembali setelah jeda backoff.
    server.online = true;
    now = now.add(const Duration(minutes: 5));
    await drive(tester, services.sync.requestSync);
    await settle(tester, until: () => shows('HASIL VERIFIKASI ADMIN'));

    expect(server.statusOf(woId(4)), 'MENUNGGU_VERIFIKASI');
    final report = server.reports[woId(4)]!.single;
    expect(report['report_type'], 'PEKERJAAN_SELESAI');
    expect(
      report['notes'],
      'Kondisi sebelum: Pohon bambu condong ke JTM, jarak 0,5 m\n'
      'Kondisi sesudah: Pohon ditebang, jalur jaringan bersih',
    );
    // Observasi vegetasi dikirim apa adanya (WP-05).
    expect(report['vegetation_contract'], '1');
    expect(report['vegetation_distance_value'], '3,2');
    expect(report['vegetation_distance_unit'], 'M');
    expect(
      report['vegetation_condition_note'],
      'Pohon ditebang, jalur jaringan bersih',
    );
    expect(find.text('Menunggu verifikasi Admin'), findsWidgets);
    expect(find.text('Laporkan selesai'), findsNothing);
    await drive(tester, local.close);
  });

  testWidgets('offline: pekerjaan hari ini dari cache HP dengan penanda', (
    tester,
  ) async {
    server
      ..add(rowWo(5))
      ..add(rowWo(6, workType: 'RABAS', status: 'SELESAI'));
    await pumpDashboard(tester);
    expect(find.text('Pangkas 1'), findsOneWidget);

    server.online = false;
    await tester.fling(find.text('PEKERJAAN TIM'), const Offset(0, 900), 1000);
    await settle(tester, until: () => shows('Offline · dari data tersimpan'));
    // Dari cache WO aktif (dan riwayat bila pernah dibuka) bertanggal sama;
    // WO selesai yang belum pernah diunduh tidak dikarang.
    expect(find.text('Pangkas 1'), findsOneWidget);
    expect(find.text('100205 · Bambu · JP-15'), findsWidgets);
    expect(find.text('Rabas 1'), findsNothing);
    await drive(tester, local.close);
  });
}
