import 'dart:io';

import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:mobile/app/app_scope.dart';
import 'package:mobile/core/media/photo_store.dart';
import 'package:mobile/core/storage/draft_repository.dart';
import 'package:mobile/core/storage/local_database.dart';
import 'package:mobile/core/storage/outbox_repository.dart';
import 'package:mobile/core/storage/session_store.dart';
import 'package:mobile/core/sync/outbox_media_store.dart';
import 'package:mobile/core/theme/app_theme.dart';
import 'package:mobile/features/reports/data/report_submitter.dart';
import 'package:mobile/features/reports/screens/work_report_screen.dart';
import 'package:mobile/features/work_orders/data/work_order_actions.dart';
import 'package:mobile/features/work_orders/data/work_order_read_api.dart';
import 'package:mobile/features/work_orders/models/work_order.dart';
import 'package:mobile/features/work_orders/screens/detail_wo_screen.dart';
import 'package:sqflite_common_ffi/sqflite_ffi.dart';

import '../../support/fake_location.dart';
import '../../support/fake_photo_capture.dart';
import '../../support/fake_posko_auth.dart';
import '../../support/fake_wo_server.dart';
import '../../support/fake_work_orders.dart';

/// APKUK DIKERJAKAN, kekurangan 3 (data contoh tes).
final _apkuk = sampleActive.first;
final _clock = DateTime.utc(2026, 10, 24, 3); // 10:00 WIB
const _owner = 'account:1';

void main() {
  late Directory root;
  late LocalDatabase local;

  setUpAll(sqfliteFfiInit);
  setUp(() {
    root = Directory.systemTemp.createTempSync('ulp_draft_');
    local = LocalDatabase(
      dbFactory: databaseFactoryFfi,
      dbPath: '${root.path}${Platform.pathSeparator}draft.db',
    );
  });
  tearDown(() {
    try {
      root.deleteSync(recursive: true);
    } on FileSystemException {
      // Windows bisa masih memegang file sesaat.
    }
  });

  Future<void> settle(WidgetTester tester, {bool Function()? until}) async {
    for (var i = 0; i < 200; i++) {
      await tester.runAsync(
        () => Future<void>.delayed(const Duration(milliseconds: 40)),
      );
      await tester.pump(const Duration(milliseconds: 50));
      final idle = find.byType(CircularProgressIndicator).evaluate().isEmpty;
      if (i >= 3 && (until?.call() ?? idle)) break;
    }
    await tester.pump();
  }

  /// Jalankan di zona tes lalu pompa sampai selesai (lihat tes integrasi).
  Future<T> drive<T>(WidgetTester tester, Future<T> Function() op) async {
    var done = false;
    final future = op().whenComplete(() => done = true);
    await settle(tester, until: () => done);
    return future;
  }

  AppServices services(MemorySessionStore sessions) => AppServices(
    auth: FakePoskoAuth(),
    sessions: sessions,
    workOrdersFor: (_) => FakeWorkOrderSource(),
    photos: PhotoStore(rootDir: () async => root),
    camera: FakePhotoCapture(),
    location: FakeLocationService(),
    local: local,
    outboxMedia: OutboxMediaStore(rootDir: () async => root),
    fieldApi: FakeWoServer().api(),
  );

  Future<MemorySessionStore> pump(WidgetTester tester, Widget home) async {
    tester.view.devicePixelRatio = 1;
    tester.view.physicalSize = const Size(400, 1600);
    addTearDown(tester.view.reset);
    final sessions = MemorySessionStore();
    await tester.runAsync(() => sessions.save(fakeSession().toJson()));
    await tester.pumpWidget(
      AppScope(
        services: services(sessions),
        child: MaterialApp(theme: AppTheme.light(), home: home),
      ),
    );
    await settle(tester);
    return sessions;
  }

  Widget form() => WorkReportScreen(
    item: _apkuk,
    reportType: 'PEMASANGAN_SELESAI',
    clock: () => _clock,
  );

  group('form laporan: draf lokal', () {
    testWidgets('isian tersimpan sebagai draf dan dipulihkan', (tester) async {
      await pump(tester, form());
      await tester.tap(find.widgetWithText(FilterChip, '2'));
      await tester.enterText(find.byType(TextField).first, '2');
      await tester.enterText(find.byType(TextField).last, 'Tiang miring');
      await tester.pump(const Duration(milliseconds: 500)); // jeda simpan
      await settle(tester);

      final draft = await drive(
        tester,
        () => DraftRepository(
          local,
          _owner,
        ).get(WorkReportScreen.draftKeyFor(_apkuk, 'PEMASANGAN_SELESAI')),
      );
      expect(draft!.kind, woReportKind);
      expect(draft.workOrderId, _apkuk.id);
      expect(draft.formVersion, workReportFormVersion);
      expect(draft.payload['personnel_ids'], ['2']);
      expect(draft.payload['installed_quantity'], '2');
      // Lokasi tidak masuk draf: GPS wajib diambil ulang saat melapor.
      expect(draft.payload.containsKey('latitude'), isFalse);

      // Tutup lalu buka lagi.
      await tester.pumpWidget(const SizedBox());
      await pump(tester, form());
      final chip = tester.widget<FilterChip>(
        find.widgetWithText(FilterChip, '2'),
      );
      expect(chip.selected, isTrue);
      expect(find.text('Tiang miring'), findsOneWidget);
      expect(
        tester.widget<TextField>(find.byType(TextField).first).controller!.text,
        '2',
      );
      await drive(tester, local.close);
    });

    testWidgets('petugas yang tidak lagi aktif dibuang saat dipulihkan', (
      tester,
    ) async {
      await pump(tester, const SizedBox());
      await drive(
        tester,
        () => DraftRepository(local, _owner).save(
          Draft(
            draftKey: WorkReportScreen.draftKeyFor(
              _apkuk,
              'PEMASANGAN_SELESAI',
            ),
            kind: woReportKind,
            formVersion: workReportFormVersion,
            payload: const {
              'personnel_ids': ['1', 'sudah-nonaktif'],
            },
          ),
        ),
      );
      await pump(tester, form());
      expect(
        tester
            .widget<FilterChip>(find.widgetWithText(FilterChip, '1'))
            .selected,
        isTrue,
      );
      await drive(tester, local.close);
    });

    testWidgets('waktu pelaksanaan di masa depan ditolak seperti server', (
      tester,
    ) async {
      await pump(tester, const SizedBox());
      await drive(
        tester,
        () => DraftRepository(local, _owner).save(
          Draft(
            draftKey: WorkReportScreen.draftKeyFor(
              _apkuk,
              'PEMASANGAN_SELESAI',
            ),
            kind: woReportKind,
            formVersion: workReportFormVersion,
            payload: {
              'occurred_at': isoUtc(_clock.add(const Duration(hours: 1))),
            },
          ),
        ),
      );
      await pump(tester, form());
      expect(find.text('24 Okt · 11:00 WIB'), findsOneWidget);

      await tester.tap(find.text('Kirim laporan'));
      await tester.pump();
      expect(
        find.text('Waktu pelaksanaan tidak boleh di masa depan.'),
        findsOneWidget,
      );
      await drive(tester, local.close);
    });

    testWidgets('jumlah melebihi kekurangan data: peringatan, bukan galat', (
      tester,
    ) async {
      await pump(tester, form());
      expect(find.text('Hasil: APKUK terpasang'), findsOneWidget);
      expect(find.text('Sekarang (saat laporan dikirim)'), findsOneWidget);

      await tester.enterText(find.byType(TextField).first, '5');
      await tester.pump();
      expect(
        find.textContaining('Melebihi kekurangan menurut data (3 bh)'),
        findsOneWidget,
      );
      await tester.enterText(find.byType(TextField).first, '0');
      await tester.tap(find.text('Kirim laporan'));
      await tester.pump();
      expect(find.text('Isi jumlah APKUK terpasang (1–1000).'), findsOneWidget);
      await drive(tester, local.close);
    });
  });

  group('Detail WO: aksi mengikuti status server', () {
    WorkOrderItem wo(String status, {String workType = 'PEMASANGAN_APKUK'}) =>
        WorkOrderItem.fromLive(
          LiveWorkOrder.fromJson(
            serverWo(1, status: status, workType: workType),
          ),
        );

    for (final (status, start, report) in [
      ('DITUGASKAN', true, false),
      ('DIJADWALKAN_ULANG', true, false),
      ('DIKERJAKAN', false, true),
      ('MENUNGGU_VERIFIKASI', false, false),
      ('RESCHEDULE_DIAJUKAN', false, false),
      ('SELESAI', false, false),
      ('DIBATALKAN', false, false),
    ]) {
      testWidgets('$status: mulai=$start, laporan=$report', (tester) async {
        await pump(tester, DetailWoScreen(item: wo(status)));
        expect(
          find.text('Mulai pekerjaan'),
          start ? findsOneWidget : findsNothing,
        );
        expect(
          find.text('Laporkan selesai'),
          report ? findsOneWidget : findsNothing,
        );
        await drive(tester, local.close);
      });
    }

    testWidgets('laporan menunggu di HP: tanpa aksi, dengan keterangan', (
      tester,
    ) async {
      await pump(tester, const SizedBox());
      await drive(
        tester,
        () => OutboxRepository(local, _owner).enqueue(
          NewSubmission(
            kind: woReportKind,
            path: 'work-orders/x/reports',
            payload: const {'report_type': 'PEMASANGAN_SELESAI'},
            formVersion: 1,
            groupKey: woGroupKey(wo('DIKERJAKAN').id),
          ),
        ),
      );
      await pump(tester, DetailWoScreen(item: wo('DIKERJAKAN')));
      expect(find.text('Laporkan selesai'), findsNothing);
      expect(find.textContaining('menunggu diterima server'), findsOneWidget);
      await drive(tester, local.close);
    });

    testWidgets('P0 DIKERJAKAN: tanpa "Sudah lengkap"', (tester) async {
      await pump(
        tester,
        DetailWoScreen(item: wo('DIKERJAKAN', workType: 'P0')),
      );
      expect(find.text('Laporkan selesai'), findsOneWidget);
      expect(find.text('Sudah lengkap'), findsNothing);
      await drive(tester, local.close);
    });
  });
}
