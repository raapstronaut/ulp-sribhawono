// Integrasi pengajuan WO (reschedule, limpahan, kendala) dan keputusan
// Admin. Layar, SQLite (ffi), outbox, OutboxSyncEngine, ApiClient, dan
// ApiWorkOrderSource nyata; hanya Laravel yang ditiru (FakeWoServer).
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
import 'package:mobile/features/auth/data/field_auth.dart';
import 'package:mobile/features/work_orders/data/work_order_read_api.dart';
import 'package:mobile/features/work_orders/data/work_order_source.dart';
import 'package:mobile/features/work_orders/models/work_order.dart';
import 'package:mobile/features/work_orders/screens/detail_wo_screen.dart';
import 'package:mobile/features/work_orders/screens/wo_request_screen.dart';
import 'package:sqflite_common_ffi/sqflite_ffi.dart';

import '../support/fake_location.dart';
import '../support/fake_photo_capture.dart';
import '../support/fake_posko_auth.dart';
import '../support/fake_wo_server.dart';
import '../support/work_feed_json.dart';

/// Sesi POSKO dengan Master Data dari `bootstrap` (DATA CONTOH tes).
FieldSession _session({bool escalationReasons = true}) {
  final base = fakeSession();
  final wib = DateTime.now().toUtc().add(const Duration(hours: 7));
  final today =
      '${wib.year}-${wib.month.toString().padLeft(2, '0')}-'
      '${wib.day.toString().padLeft(2, '0')}';
  return FieldSession(
    token: base.token,
    account: base.account,
    bootstrap: {
      ...base.bootstrap,
      'current_shift': {
        ...(base.bootstrap['current_shift'] as Map),
        'operational_date': today,
      },
      'reference_codes': {
        'RESCHEDULE_REASON': [
          {'code': 'CUACA', 'label': 'Cuaca buruk'},
          {'code': 'MATERIAL', 'label': 'Material belum tersedia'},
        ],
        'ESCALATION_REASON': escalationReasons
            ? [
                {'code': 'BUTUH_ALAT_BERAT', 'label': 'Butuh alat berat'},
              ]
            : [],
      },
      'issue_types': [
        {'code': 'KENDALA_LAPANGAN', 'label': 'Kendala lapangan'},
        {'code': 'LOKASI_TIDAK_SESUAI', 'label': 'Lokasi tidak sesuai'},
      ],
      'shifts': [
        {'code': 'A', 'name': 'Pagi', 'time': '08:00–16:00 WIB'},
        {'code': 'B', 'name': 'Sore', 'time': '16:00–00:00 WIB'},
        {'code': 'C', 'name': 'Malam', 'time': '00:00–08:00 WIB'},
      ],
    },
  );
}

void main() {
  late Directory root;
  late LocalDatabase local;
  late FakeWoServer server;
  late AppServices services;
  late DateTime now;

  setUpAll(sqfliteFfiInit);
  setUp(() {
    root = Directory.systemTemp.createTempSync('ulp_req_');
    local = LocalDatabase(
      dbFactory: databaseFactoryFfi,
      dbPath: '${root.path}${Platform.pathSeparator}req.db',
    );
    server = FakeWoServer(token: fakeSession().token);
    now = DateTime.now();
  });
  tearDown(() {
    try {
      root.deleteSync(recursive: true);
    } on FileSystemException {
      // Windows bisa masih memegang file sesaat.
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

  Future<T> drive<T>(WidgetTester tester, Future<T> Function() op) async {
    var done = false;
    final future = op().whenComplete(() => done = true);
    await settle(tester, until: () => done);
    return future;
  }

  bool shows(String text) => find.text(text).evaluate().isNotEmpty;

  Future<void> pumpDetail(
    WidgetTester tester,
    Map<String, dynamic> wo, {
    FieldSession? session,
  }) async {
    final s = session ?? _session();
    tester.view.devicePixelRatio = 1;
    tester.view.physicalSize = const Size(400, 1800);
    addTearDown(tester.view.reset);
    server.add(wo);
    final sessions = MemorySessionStore();
    await tester.runAsync(() => sessions.save(s.toJson()));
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
          credentials: () async =>
              SyncCredentials(ownerKey: s.accountKey, token: s.token),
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
          home: DetailWoScreen(
            item: WorkOrderItem.fromLive(LiveWorkOrder.fromJson(wo)),
            source: ApiWorkOrderSource(
              s.token,
              scope: const WorkOrderTeamScope(
                teamType: 'POSKO',
                poskoId: testPoskoId,
              ),
              api: WorkOrderReadApi(
                baseUrl: fakeBaseUrl,
                client: server.client,
              ),
            ),
          ),
        ),
      ),
    );
    await settle(tester);
  }

  Future<void> choose(WidgetTester tester, Finder dropdown, String item) async {
    await tester.tap(dropdown);
    await tester.pumpAndSettle();
    await tester.tap(find.text(item).last);
    await tester.pumpAndSettle();
  }

  Future<void> submitForm(WidgetTester tester) async {
    await tester.tap(find.text('Kirim pengajuan'));
    await settle(
      tester,
      until: () => find.byType(WoRequestScreen).evaluate().isEmpty,
    );
  }

  /// Muat ulang Detail WO (tarik ke bawah) setelah Admin memutuskan.
  Future<void> pullToRefresh(
    WidgetTester tester, {
    required bool Function() until,
  }) async {
    await tester.fling(
      find.text('PENGAJUAN & KEPUTUSAN ADMIN'),
      const Offset(0, 500),
      1000,
    );
    await settle(tester, until: until);
  }

  testWidgets('reschedule offline → server MENUNGGU_ACC → Admin tolak', (
    tester,
  ) async {
    server.online = false;
    await pumpDetail(tester, serverWo(1, status: 'DIKERJAKAN'));

    await tester.tap(find.text('Reschedule'));
    await settle(tester);
    expect(find.byType(WoRequestScreen), findsOneWidget);

    // Kosong: semua galat tampil, tidak tersimpan.
    await tester.tap(find.text('Kirim pengajuan'));
    await tester.pump();
    expect(find.text('Pilih alasan reschedule dari daftar.'), findsOneWidget);
    expect(find.text('Pilih tanggal tujuan.'), findsOneWidget);

    await choose(tester, find.byKey(const ValueKey('reason')), 'Cuaca buruk');
    await tester.tap(find.text('Pilih'));
    await tester.pumpAndSettle();
    await tester.tap(find.text('OK'));
    await tester.pumpAndSettle();
    await choose(
      tester,
      find.byKey(const ValueKey('shift')),
      'Shift C · Malam · 00:00–08:00',
    );
    await tester.enterText(find.byType(TextField), 'Hujan deras sejak pagi');
    await submitForm(tester);

    // Di HP: belum terkirim, aksi yang pasti ditolak server disembunyikan.
    expect(find.text('Belum terkirim'), findsOneWidget);
    expect(
      find.textContaining('Pengajuan reschedule WO ini tersimpan di HP'),
      findsOneWidget,
    );
    expect(find.text('Laporkan selesai'), findsNothing);
    expect(find.widgetWithText(OutlinedButton, 'Reschedule'), findsNothing);
    expect(find.text('Limpahkan'), findsNothing);
    expect(find.text('Kendala'), findsOneWidget);
    expect(server.statusOf(woId(1)), 'DIKERJAKAN');

    // Sinyal kembali (lewat jeda backoff percobaan offline).
    server.online = true;
    now = now.add(const Duration(minutes: 5));
    await drive(tester, services.sync.requestSync);
    await settle(tester, until: () => shows('Menunggu ACC'));

    expect(server.statusOf(woId(1)), 'RESCHEDULE_DIAJUKAN');
    expect(find.text('Menunggu ACC'), findsOneWidget);
    expect(find.text('Reschedule Diajukan'), findsWidgets);
    expect(find.text('Belum terkirim'), findsNothing);
    expect(find.text('Kendala'), findsOneWidget);
    expect(find.text('Mulai pekerjaan'), findsNothing);
    final row = server.reschedules[woId(1)]!.single;
    expect(row['reason_code'], 'CUACA');
    expect(row['proposed_shift_code'], 'C');

    // Admin menolak: WO kembali Ditugaskan, tetap wajib dikerjakan.
    server.decideReschedule(
      woId(1),
      approve: false,
      note: 'Kerjakan sesuai jadwal',
    );
    await pullToRefresh(tester, until: () => shows('Ditolak'));
    expect(find.text('Ditolak'), findsOneWidget);
    expect(
      find.textContaining('Catatan Admin: Kerjakan sesuai jadwal'),
      findsOneWidget,
    );
    expect(find.text('Mulai pekerjaan'), findsOneWidget);

    // Sinkron ulang tidak membuat pengajuan ganda.
    await drive(tester, services.sync.requestSync);
    expect(server.reschedules[woId(1)], hasLength(1));
    await drive(tester, local.close);
  });

  testWidgets('limpahan: status WO tetap, limpahan kedua ditahan', (
    tester,
  ) async {
    await pumpDetail(tester, serverWo(2, status: 'DIKERJAKAN'));

    await tester.tap(find.text('Limpahkan'));
    await settle(tester);
    // POSKO: tujuan HARSUS atau ROW (bukan POSKO).
    expect(find.widgetWithText(ChoiceChip, 'HARSUS'), findsOneWidget);
    expect(find.widgetWithText(ChoiceChip, 'POSKO'), findsNothing);

    await tester.tap(find.widgetWithText(ChoiceChip, 'ROW'));
    await tester.pumpAndSettle();
    await choose(tester, find.text('Pilih jenis pekerjaan'), 'Pangkas');
    await choose(
      tester,
      find.byKey(const ValueKey('reason')),
      'Butuh alat berat',
    );
    await tester.enterText(find.byType(TextField), 'Dahan besar, perlu ROW');
    await submitForm(tester);
    await settle(tester, until: () => shows('Menunggu ACC'));

    final esc = server.escalations[woId(2)]!.single;
    expect(esc['target_team_type'], 'ROW');
    expect(esc['target_work_type'], 'PANGKAS');
    expect(find.text('Limpahan ke ROW'), findsOneWidget);
    // Limpahan tidak mengubah status WO; laporan tetap bisa.
    expect(server.statusOf(woId(2)), 'DIKERJAKAN');
    expect(find.text('Laporkan selesai'), findsOneWidget);

    await tester.tap(find.text('Limpahkan'));
    // Snackbar sebelumnya ditutup dulu, baru pesan ini tampil.
    await tester.pump(const Duration(seconds: 1));
    await tester.pump(const Duration(seconds: 1));
    expect(
      find.text('WO ini sudah memiliki permintaan limpahan yang menunggu ACC.'),
      findsOneWidget,
    );
    expect(find.byType(WoRequestScreen), findsNothing);
    await drive(tester, local.close);
  });

  testWidgets('kendala pada WO menunggu verifikasi', (tester) async {
    await pumpDetail(tester, serverWo(3, status: 'MENUNGGU_VERIFIKASI'));
    expect(find.text('Laporkan selesai'), findsNothing);
    expect(find.widgetWithText(OutlinedButton, 'Reschedule'), findsNothing);

    await tester.tap(find.text('Kendala'));
    await settle(tester);
    await tester.enterText(find.byType(TextField), 'miring');
    await tester.tap(find.text('Kirim pengajuan'));
    await tester.pump();
    expect(find.text('Pilih jenis kendala.'), findsOneWidget);
    expect(find.text('Uraikan kendala (minimal 10 karakter).'), findsOneWidget);

    await choose(
      tester,
      find.byKey(const ValueKey('reason')),
      'Lokasi tidak sesuai',
    );
    await tester.enterText(
      find.byType(TextField),
      'Tiang di peta berbeda 50 meter dari lapangan',
    );
    await submitForm(tester);
    await settle(tester, until: () => shows('Menunggu tindak lanjut'));

    expect(server.issues[woId(3)]!.single['issue_type'], 'LOKASI_TIDAK_SESUAI');
    expect(find.text('Kendala: Lokasi tidak sesuai'), findsOneWidget);
    expect(server.statusOf(woId(3)), 'MENUNGGU_VERIFIKASI');
    await drive(tester, local.close);
  });

  testWidgets('P0 dapat membuka form limpahan HARSUS atau ROW', (tester) async {
    await pumpDetail(tester, serverWo(4, status: 'DIKERJAKAN', workType: 'P0'));
    await tester.tap(find.text('Limpahkan'));
    await settle(tester);
    expect(find.byType(WoRequestScreen), findsOneWidget);
    expect(find.widgetWithText(ChoiceChip, 'HARSUS'), findsOneWidget);
    expect(find.widgetWithText(ChoiceChip, 'ROW'), findsOneWidget);
    expect(find.widgetWithText(ChoiceChip, 'POSKO'), findsNothing);
    expect(server.log.where((l) => l.startsWith('POST')), isEmpty);
    await drive(tester, local.close);
  });

  testWidgets('alasan limpahan kosong di Master Data: tidak bisa dikirim', (
    tester,
  ) async {
    await pumpDetail(
      tester,
      serverWo(5, status: 'DIKERJAKAN'),
      session: _session(escalationReasons: false),
    );
    await tester.tap(find.text('Limpahkan'));
    await settle(
      tester,
      until: () =>
          find.byType(WoRequestScreen).evaluate().isNotEmpty &&
          find
              .textContaining('Alasan limpahan belum diisi Admin')
              .evaluate()
              .isNotEmpty,
    );
    expect(
      find.textContaining('Alasan limpahan belum diisi Admin'),
      findsOneWidget,
    );
    final button = tester.widget<FilledButton>(
      find.ancestor(
        of: find.text('Kirim pengajuan'),
        matching: find.byWidgetPredicate((w) => w is FilledButton),
      ),
    );
    expect(button.onPressed, isNull);
    await drive(tester, local.close);
  });

  testWidgets('ditolak validasi server: data tetap di HP dengan pesan', (
    tester,
  ) async {
    // Kode masih ada di bootstrap HP tetapi sudah dinonaktifkan Admin.
    server.rescheduleReasons = {};
    await pumpDetail(tester, serverWo(6, status: 'DIKERJAKAN'));
    await tester.tap(find.text('Reschedule'));
    await settle(tester);
    await choose(tester, find.byKey(const ValueKey('reason')), 'Cuaca buruk');
    await tester.tap(find.text('Pilih'));
    await tester.pumpAndSettle();
    await tester.tap(find.text('OK'));
    await tester.pumpAndSettle();
    await choose(
      tester,
      find.byKey(const ValueKey('shift')),
      'Shift C · Malam · 00:00–08:00',
    );
    await tester.enterText(find.byType(TextField), 'Hujan deras sejak pagi');
    await submitForm(tester);
    await settle(tester, until: () => shows('Gagal terkirim'));

    expect(find.text('Gagal terkirim'), findsOneWidget);
    expect(
      find.text('Pilih alasan reschedule dari daftar yang tersedia.'),
      findsOneWidget,
    );
    final kept = await drive(
      tester,
      () => OutboxRepository(local, fakeSession().accountKey).pending(),
    );
    expect(kept.single.state, OutboxState.rejectedValidation);
    expect(server.statusOf(woId(6)), 'DIKERJAKAN');
    await drive(tester, local.close);
  });
}
