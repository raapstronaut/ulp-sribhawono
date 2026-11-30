// Integrasi PASILA: daftar sesi → detail → temuan / nihil / tutup lewat
// outbox → server → status dan peringatan dari server. Layar, SQLite (ffi),
// salinan foto, OutboxSyncEngine, dan ApiClient nyata; hanya Laravel
// (FakePasilaServer), kamera, dan GPS yang ditiru.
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
import 'package:mobile/features/pasila/screens/pasila_forms.dart';
import 'package:mobile/features/pasila/screens/pasila_screens.dart';
import 'package:mobile/shared/widgets/photo_attachment_field.dart';
import 'package:sqflite_common_ffi/sqflite_ffi.dart';

import '../support/fake_location.dart';
import '../support/fake_pasila_server.dart';
import '../support/fake_photo_capture.dart';
import '../support/fake_posko_auth.dart';

void main() {
  late Directory root;
  late LocalDatabase local;
  late FakePasilaServer server;
  late AppServices services;
  late DateTime now;
  final session = fakeSession();

  setUpAll(sqfliteFfiInit);
  setUp(() {
    root = Directory.systemTemp.createTempSync('ulp_pasila_flow_');
    local = LocalDatabase(
      dbFactory: databaseFactoryFfi,
      dbPath: '${root.path}${Platform.pathSeparator}pasila.db',
    );
    now = DateTime.now();
    server = FakePasilaServer(token: session.token, now: now);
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

  /// Buka tab PASILA lalu sesi shift berjalan.
  Future<void> openSession(WidgetTester tester) async {
    tester.view.devicePixelRatio = 1;
    tester.view.physicalSize = const Size(420, 2200);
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
          home: PasilaScreen(session: session),
        ),
      ),
    );
    await settle(tester, until: () => shows('PSL-20261130-A-PUGUNG'));
    await tester.tap(find.text('PSL-20261130-A-PUGUNG'));
    await settle(tester, until: () => shows('SECTION PATROLI'));
    // Selesaikan animasi pindah halaman (daftar tidak lagi tampil).
    await tester.pump(const Duration(seconds: 1));
  }

  Future<void> tapAction(WidgetTester tester, String label) async {
    await tester.tap(
      find
          .ancestor(
            of: find.text(label),
            matching: find.byWidgetPredicate((w) => w is ButtonStyleButton),
          )
          .last,
    );
    // Snackbar sebelumnya ditutup dulu, baru pesan baru tampil.
    await tester.pump(const Duration(seconds: 1));
    await tester.pump(const Duration(seconds: 1));
    await settle(tester);
  }

  Future<void> fillFinding(WidgetTester tester) async {
    await tester.tap(find.byKey(const ValueKey('finding_code')));
    await tester.pumpAndSettle();
    await tester.tap(find.text('Pohon dekat JTM').last);
    await tester.pumpAndSettle();
    await tester.enterText(
      find.byKey(const ValueKey('description')),
      'Dahan bambu menyentuh JTM',
    );
    await tester.tap(
      find.descendant(
        of: find.byType(PhotoAttachmentField),
        matching: find.text('Ambil foto'),
      ),
    );
    await settle(tester);
    await tester.tap(find.text('Ambil lokasi saya'));
    await tester.pump();
    await tester.tap(find.widgetWithText(FilterChip, '0'));
    await tester.pump();
  }

  bool onSession() =>
      find.byType(PasilaSessionScreen).evaluate().isNotEmpty &&
      find.byType(PasilaFindingScreen).evaluate().isEmpty &&
      find.byType(PasilaNilScreen).evaluate().isEmpty &&
      find.byType(PasilaCloseScreen).evaluate().isEmpty;

  testWidgets('offline: temuan + penutupan antre, terkirim berurutan, '
      'peringatan server tampil', (tester) async {
    await openSession(tester);
    // Daftar temuan kosong tidak ditampilkan sebagai nihil.
    expect(find.text('Belum ada laporan patroli'), findsOneWidget);
    expect(shows('Daftar temuan kosong bukan berarti nihil'), isTrue);
    expect(find.text('LBSM GUNUNG MAS · REOG'), findsOneWidget);

    // Belum ada laporan: tutup ditahan dengan alasan.
    await tapAction(tester, 'Tutup sesi');
    expect(shows('Kirim minimal satu temuan atau laporan nihil'), isTrue);

    server.online = false;
    await tapAction(tester, 'Tambah temuan');
    expect(find.byType(PasilaFindingScreen), findsOneWidget);
    await fillFinding(tester);
    await tester.tap(find.text('Simpan temuan'));
    await settle(tester, until: onSession);
    await settle(tester, until: () => shows('Belum terkirim'));
    expect(find.text('Temuan: Pohon dekat JTM'), findsOneWidget);

    // Temuan di HP: nihil ditolak lokal (server pasti 409).
    await tapAction(tester, 'Laporan nihil');
    expect(shows('sudah memiliki temuan'), isTrue);

    // Tutup sesi offline: antre setelah temuan.
    await tapAction(tester, 'Tutup sesi');
    expect(find.byType(PasilaCloseScreen), findsOneWidget);
    await tester.tap(find.widgetWithText(FilterChip, '0'));
    await tester.pump();
    await tester.tap(find.widgetWithText(FilledButton, 'Tutup sesi'));
    await settle(tester, until: onSession);
    final queued = await drive(
      tester,
      () => OutboxRepository(local, session.accountKey).pending(),
    );
    expect(queued.map((e) => e.kind), ['PASILA_FINDING', 'PASILA_CLOSE']);
    expect(server.status, 'DIBUKA');

    // Sinyal kembali (lewat jeda backoff).
    server.online = true;
    now = now.add(const Duration(minutes: 5));
    await drive(tester, services.sync.requestSync);
    await settle(tester, until: () => shows('Ditutup · ada temuan'));

    expect(server.log.where((l) => l.startsWith('POST')).toList(), [
      'POST findings',
      'POST close',
    ]);
    expect(server.findings.single['photo_count'], 1);
    expect(find.text('Ditutup · ada temuan'), findsOneWidget);
    expect(shows('Peringatan dari server'), isTrue);
    expect(shows('1 WO APKUK belum selesai.'), isTrue);
    expect(find.text('Belum terkirim'), findsNothing);
    expect(shows('#1 Pohon dekat JTM'), isTrue);

    // Sinkron ulang tidak membuat temuan ganda.
    await drive(tester, services.sync.requestSync);
    expect(server.findings, hasLength(1));
    await drive(tester, local.close);
  });

  testWidgets('laporan nihil eksplisit', (tester) async {
    await openSession(tester);
    await tapAction(tester, 'Laporan nihil');
    expect(find.byType(PasilaNilScreen), findsOneWidget);

    await tester.tap(find.text('Simpan laporan nihil'));
    await tester.pump();
    expect(
      find.text('Centang pernyataan bahwa patroli selesai tanpa temuan.'),
      findsOneWidget,
    );

    await tester.tap(find.byType(CheckboxListTile));
    await tester.enterText(
      find.byKey(const ValueKey('note')),
      'Penyulang REOG dari LBSM Gunung Mas sampai GH',
    );
    await tester.tap(find.text('Ambil lokasi saya'));
    await tester.pump();
    await tester.tap(find.widgetWithText(FilterChip, '1'));
    await tester.pump();
    await tester.tap(find.text('Simpan laporan nihil'));
    await settle(tester, until: onSession);
    await settle(tester, until: () => shows('Nihil (dilaporkan eksplisit)'));

    expect(server.nil!['status'], 'AKTIF');
    expect(find.text('Nihil (dilaporkan eksplisit)'), findsOneWidget);
    expect(find.text('LAPORAN NIHIL'), findsOneWidget);

    await tapAction(tester, 'Laporan nihil');
    expect(shows('Sesi ini sudah memiliki laporan nihil.'), isTrue);
    await drive(tester, local.close);
  });

  testWidgets('nihil ditolak server (temuan dari HP lain): tetap di HP', (
    tester,
  ) async {
    await openSession(tester);
    // HP lain mengirim temuan setelah sesi dimuat di HP ini.
    server.findings.add({
      'id': 'f-lain',
      'sequence': 1,
      'finding_code': 'ISOLATOR_RETAK',
      'description': 'Isolator retak',
      'latitude': -5.2,
      'longitude': 105.7,
      'occurred_at': now.toUtc().toIso8601String(),
      'received_at': '2026-11-30T02:00:00Z',
      'photo_count': 1,
      'personnel': const [],
    });

    await tapAction(tester, 'Laporan nihil');
    await tester.tap(find.byType(CheckboxListTile));
    await tester.enterText(
      find.byKey(const ValueKey('note')),
      'Penyulang REOG seluruh rute',
    );
    await tester.tap(find.text('Ambil lokasi saya'));
    await tester.pump();
    await tester.tap(find.widgetWithText(FilterChip, '1'));
    await tester.pump();
    await tester.tap(find.text('Simpan laporan nihil'));
    await settle(tester, until: onSession);
    await settle(tester, until: () => shows('Gagal terkirim'));

    expect(shows('sudah memiliki 1 temuan'), isTrue);
    expect(server.nil, isNull);
    final kept = await drive(
      tester,
      () => OutboxRepository(local, session.accountKey).pending(),
    );
    expect(kept.single.state, OutboxState.actionRequired);
    await drive(tester, local.close);
  });

  testWidgets('temuan setelah sesi ditutup nihil: diterima, flag tampil', (
    tester,
  ) async {
    server
      ..nil = {
        'id': 'nil-1',
        'status': 'AKTIF',
        'note': 'Rute REOG aman',
        'occurred_at': now.toUtc().toIso8601String(),
        'personnel': const [],
      }
      ..status = 'DITUTUP'
      ..closure = {
        'outcome': 'NIHIL',
        'occurred_at': now.toUtc().toIso8601String(),
        'received_at': '2026-11-30T01:59:00Z',
      };
    await openSession(tester);
    expect(find.text('Ditutup · nihil'), findsOneWidget);

    await tapAction(tester, 'Tambah temuan');
    expect(shows('Sesi sudah ditutup. Temuan tetap diterima server'), isTrue);
    await fillFinding(tester);
    await tester.tap(find.text('Simpan temuan'));
    await settle(tester, until: onSession);
    await settle(tester, until: () => shows('Digantikan temuan'));

    expect(server.nil!['status'], 'DIGANTIKAN_TEMUAN');
    expect(shows('Ada temuan yang diterima setelah sesi ditutup'), isTrue);
    expect(shows('Ditutup nihil, kemudian ada temuan'), isTrue);
    await drive(tester, local.close);
  });
}
