// Integrasi P0 POSKO: daftar `/p0` → Detail WO bersama → mulai → laporan
// (foto BEFORE/AFTER, GPS, personel) lewat outbox → MENUNGGU_VERIFIKASI dari
// server → keputusan Admin (di Web, ditiru server) tampil di aplikasi.
// Layar, SQLite (ffi), salinan foto, OutboxSyncEngine, ApiClient,
// ApiP0Source, dan ApiWorkOrderSource nyata; hanya Laravel, kamera, dan GPS
// yang ditiru.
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
import 'package:mobile/features/pasila/data/pasila_api.dart';
import 'package:mobile/features/pasila/screens/pasila_screens.dart';
import 'package:mobile/features/posko/data/p0_source.dart';
import 'package:mobile/features/posko/home/p0_screen.dart';
import 'package:mobile/features/reports/screens/work_report_screen.dart';
import 'package:mobile/features/work_orders/data/work_order_read_api.dart';
import 'package:mobile/features/work_orders/data/work_order_source.dart';
import 'package:mobile/features/work_orders/screens/wo_request_screen.dart';
import 'package:mobile/shared/widgets/photo_attachment_field.dart';
import 'package:sqflite_common_ffi/sqflite_ffi.dart';

import '../support/fake_location.dart';
import '../support/fake_photo_capture.dart';
import '../support/fake_posko_auth.dart';
import '../support/fake_wo_server.dart';
import '../support/work_feed_json.dart';

/// PASILA tiruan: hanya mencatat sesi yang dibuka dari kartu P0.
class _RecordingPasila implements PasilaSource {
  final opened = <String>[];

  @override
  Future<PasilaSessionDetail> detail(String sessionId) async {
    opened.add(sessionId);
    throw const WorkOrderReadError('Sesi PASILA contoh tidak tersedia.');
  }

  @override
  Future<PasilaPage> sessions({int page = 1}) async =>
      const PasilaPage(sessions: [], page: 1, lastPage: 1);
}

void main() {
  late Directory root;
  late LocalDatabase local;
  late FakeWoServer server;
  late AppServices services;
  late _RecordingPasila pasila;
  late DateTime now;
  final session = fakeSession();

  setUpAll(sqfliteFfiInit);
  setUp(() {
    root = Directory.systemTemp.createTempSync('ulp_p0_flow_');
    local = LocalDatabase(
      dbFactory: databaseFactoryFfi,
      dbPath: '${root.path}${Platform.pathSeparator}p0.db',
    );
    server = FakeWoServer(token: session.token);
    pasila = _RecordingPasila();
    now = DateTime.now();
  });
  tearDown(() {
    try {
      root.deleteSync(recursive: true);
    } on FileSystemException {
      // Windows mengunci file yang masih ditampilkan Image.file.
    }
  });

  /// Dibatasi waktu nyata agar stabil saat suite berjalan paralel.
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

  /// WO P0 pada shift berjalan sesi tes (24 Okt, shift A).
  Map<String, dynamic> p0Wo(int n, {String status = 'DITUGASKAN'}) => woJson(
    n,
    status: status,
    workType: 'P0',
    workDate: '2026-10-24',
    quantity: null,
    p0: {
      'code': 'P0-20261029-A-PUGUNG-${n.toString().padLeft(2, '0')}',
      'pasila_session_code': 'PSL-20261029-A-PUGUNG',
      'source_type': 'PASILA_FINDING',
    },
  );

  Future<void> pumpP0(WidgetTester tester) async {
    tester.view.devicePixelRatio = 1;
    tester.view.physicalSize = const Size(420, 2400);
    addTearDown(tester.view.reset);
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
    await tester.pumpWidget(
      AppScope(
        services: services,
        child: MaterialApp(
          theme: AppTheme.light(),
          home: P0Screen(
            session: session,
            source: ApiP0Source(
              session.token,
              api: server.api(),
              local: local,
              ownerKey: session.accountKey,
            ),
            workOrders: ApiWorkOrderSource(
              session.token,
              scope: const WorkOrderTeamScope(
                teamType: 'POSKO',
                poskoId: testPoskoId,
              ),
              api: WorkOrderReadApi(
                baseUrl: fakeBaseUrl,
                client: server.client,
              ),
            ),
            pasila: pasila,
          ),
        ),
      ),
    );
    await settle(
      tester,
      until: () => shows('PROGRES P0') || shows('Hanya akun tim POSKO'),
    );
  }

  Future<void> openP0(WidgetTester tester, String code) async {
    await tester.tap(find.text(code));
    await settle(
      tester,
      until: () => shows('RIWAYAT') && shows('P0 · SUMBER & SESI PASILA'),
    );
    await tester.pump(const Duration(seconds: 1));
  }

  Future<void> back(WidgetTester tester) async {
    await tester.tap(find.byTooltip('Kembali').last);
    await settle(tester, until: () => shows('PROGRES P0'));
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

  /// Mulai → laporan selesai lengkap → diterima server.
  Future<void> executeP0(WidgetTester tester) async {
    await tester.tap(find.text('Mulai pekerjaan'));
    await settle(tester, until: () => shows('Laporkan selesai'));
    await tester.tap(find.text('Laporkan selesai'));
    await settle(
      tester,
      until: () => find.byType(PhotoAttachmentField).evaluate().length >= 2,
    );
    await tester.pump(const Duration(seconds: 1));
    // P0 tanpa jumlah APKUK; foto BEFORE dan AFTER wajib.
    expect(find.text('Jumlah APKUK terpasang *'), findsNothing);
    await photo(tester, 'Foto Before *');
    await photo(tester, 'Foto After *');
    await tester.tap(find.text('Ambil lokasi saya'));
    await tester.pump();
    await tester.tap(find.widgetWithText(FilterChip, '1'));
    await tester.pump();
    await tester.tap(find.text('Kirim laporan'));
    await settle(
      tester,
      until: () =>
          find.byType(WorkReportScreen).evaluate().isEmpty &&
          shows('HASIL VERIFIKASI ADMIN'),
    );
  }

  testWidgets('P0 aktif → pelaksanaan → menunggu verifikasi → '
      'diterima Admin; progres shift dan konteks PASILA', (tester) async {
    server.addP0(1, wo: p0Wo(1));
    server.addP0(2, wo: p0Wo(2, status: 'SELESAI'));
    await pumpP0(tester);

    // Progres shift: selesai hanya yang sudah diverifikasi Admin.
    expect(find.text('1/2 selesai'), findsOneWidget);
    expect(shows('tidak termasuk kuota enam WO APKUK'), isTrue);
    expect(find.text('Aktif (1)'), findsOneWidget);
    expect(find.text('Selesai (1)'), findsOneWidget);
    // Kelompok Aktif: P0 selesai tidak tampil.
    expect(find.text('P0-20261029-A-PUGUNG-01'), findsOneWidget);
    expect(find.text('P0-20261029-A-PUGUNG-02'), findsNothing);
    expect(shows('Temuan PASILA · PASILA PSL-20261029-A-PUGUNG'), isTrue);

    await openP0(tester, 'P0-20261029-A-PUGUNG-01');
    // Detail WO dari server (bukan dicari di daftar WO) + konteks P0.
    expect(server.log, contains('GET detail ${woId(1)}'));
    expect(find.text('Isolator retak di tiang 1'), findsOneWidget);
    expect(find.text('LBSM GUNUNG MAS · REOG'), findsOneWidget);
    expect(find.text('Aktif (dikerjakan POSKO)'), findsOneWidget);
    expect(shows('Hasil pekerjaan diverifikasi Admin di Web'), isTrue);

    // P0 boleh mengajukan limpahan ke HARSUS atau ROW.
    // Membuka form saja tidak mengirim permintaan.
    await tester.tap(find.text('Limpahkan'));
    await settle(
      tester,
      until: () => find.byType(WoRequestScreen).evaluate().isNotEmpty,
    );
    expect(find.byType(WoRequestScreen), findsOneWidget);
    expect(find.widgetWithText(ChoiceChip, 'HARSUS'), findsOneWidget);
    expect(find.widgetWithText(ChoiceChip, 'ROW'), findsOneWidget);
    expect(find.widgetWithText(ChoiceChip, 'POSKO'), findsNothing);

    // Kembali ke detail WO untuk melanjutkan pengujian laporan P0.
    await tester.tap(find.byTooltip('Kembali ke detail WO'));
    await settle(
      tester,
      until: () =>
          find.byType(WoRequestScreen).evaluate().isEmpty &&
          shows('Laporkan selesai'),
    );

    await executeP0(tester);
    expect(server.statusOf(woId(1)), 'MENUNGGU_VERIFIKASI');
    expect(find.text('Menunggu verifikasi Admin'), findsWidgets);
    expect(shows('dihitung selesai setelah diverifikasi Admin'), isTrue);
    expect(find.text('Laporkan selesai'), findsNothing);
    // Tidak ada tombol persetujuan di aplikasi.
    expect(find.textContaining('Setujui'), findsNothing);
    final queued = await drive(
      tester,
      () => OutboxRepository(local, session.accountKey).pending(),
    );
    expect(queued, isEmpty);

    await back(tester);
    // Daftar dimuat ulang dari server setelah kembali dari detail.
    await settle(tester, until: () => shows('Verifikasi (1)'));
    expect(find.text('Verifikasi (1)'), findsOneWidget);
    expect(find.text('1/2 selesai'), findsOneWidget);

    // Admin menyetujui di Web.
    server.adminVerify(woId(1), approve: true, note: 'Foto jelas, sesuai.');
    await tester.fling(
      find.text('PROGRES P0 SHIFT INI'),
      const Offset(0, 900),
      1000,
    );
    await settle(tester, until: () => shows('2/2 selesai'));
    expect(find.text('2/2 selesai'), findsOneWidget);

    await tester.tap(find.text('Selesai (2)'));
    await tester.pump();
    await openP0(tester, 'P0-20261029-A-PUGUNG-01');
    expect(find.text('Diterima Admin'), findsOneWidget);
    expect(find.text('Foto jelas, sesuai.'), findsOneWidget);
    expect(find.text('Mulai pekerjaan'), findsNothing);
    await drive(tester, local.close);
  });

  testWidgets('ditolak Admin: catatan tampil, laporan ulang diizinkan '
      'server', (tester) async {
    server.addP0(3, wo: p0Wo(3));
    await pumpP0(tester);
    await openP0(tester, 'P0-20261029-A-PUGUNG-03');
    await executeP0(tester);

    server.adminVerify(
      woId(3),
      approve: false,
      note: 'Foto after tidak menunjukkan isolator.',
    );
    await tester.fling(
      find.text('HASIL VERIFIKASI ADMIN'),
      const Offset(0, 500),
      1000,
    );
    await settle(tester, until: () => shows('Ditolak Admin'));
    expect(find.text('Ditolak Admin'), findsWidgets);
    expect(find.text('Foto after tidak menunjukkan isolator.'), findsWidgets);
    // Status dari server (DIKERJAKAN): laporan perbaikan boleh dikirim.
    expect(find.text('Laporkan selesai'), findsOneWidget);
    await drive(tester, local.close);
  });

  testWidgets('sesi PASILA terkait dibuka dari kartu P0', (tester) async {
    server.addP0(4, wo: p0Wo(4));
    await pumpP0(tester);
    await openP0(tester, 'P0-20261029-A-PUGUNG-04');

    await tester.tap(find.text('Buka sesi PASILA'));
    await settle(tester, until: () => pasila.opened.isNotEmpty);
    expect(find.byType(PasilaSessionScreen), findsOneWidget);
    expect(pasila.opened, ['01a1960e-5050-4000-8000-000000000001']);
    await drive(tester, local.close);
  });

  testWidgets('offline: daftar P0 dari cache HP dengan penanda waktu', (
    tester,
  ) async {
    server.addP0(5, wo: p0Wo(5));
    await pumpP0(tester);
    expect(find.text('P0-20261029-A-PUGUNG-05'), findsOneWidget);

    server.online = false;
    await tester.fling(
      find.text('PROGRES P0 SHIFT INI'),
      const Offset(0, 900),
      1000,
    );
    await settle(tester, until: () => shows('Offline · daftar P0'));
    expect(shows('Offline · daftar P0 tersimpan di HP'), isTrue);
    expect(find.text('P0-20261029-A-PUGUNG-05'), findsOneWidget);
    await drive(tester, local.close);
  });

  testWidgets('akun non-POSKO: pesan 403 dari server', (tester) async {
    server.p0Forbidden = true;
    await pumpP0(tester);
    await settle(tester, until: () => shows('Hanya akun tim POSKO'));
    expect(
      find.text('Hanya akun tim POSKO yang dapat melihat P0.'),
      findsOneWidget,
    );
    await drive(tester, local.close);
  });
}
