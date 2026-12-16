// WP-09A B2: ID POHON dari server (terkunci) atau wajib (target lokasi);
// revisi target dan siklus tetap dibekukan di outbox.
import 'dart:io';

import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:mobile/app/app_scope.dart';
import 'package:mobile/core/media/photo_store.dart';
import 'package:mobile/core/storage/local_database.dart';
import 'package:mobile/core/storage/outbox_repository.dart';
import 'package:mobile/core/storage/session_store.dart';
import 'package:mobile/core/sync/outbox_media_store.dart';
import 'package:mobile/core/theme/app_theme.dart';
import 'package:mobile/features/reports/screens/work_report_screen.dart';
import 'package:mobile/features/work_orders/models/work_order.dart';
import 'package:mobile/shared/widgets/photo_attachment_field.dart';
import 'package:mobile/shared/widgets/wo_status_chip.dart';
import 'package:sqflite_common_ffi/sqflite_ffi.dart';

import '../../support/fake_location.dart';
import '../../support/fake_photo_capture.dart';
import '../../support/fake_posko_auth.dart';
import '../../support/fake_wo_server.dart';
import '../../support/fake_work_orders.dart';

const _owner = 'account:1';

WorkOrderItem _row({
  required String targetType,
  String? idPohon,
  String? origin,
  required bool requiresId,
}) => WorkOrderItem(
  id: '01a1960d-ed3d-7000-8000-0000000000aa',
  code: 'WO-ROW-20261024-0001',
  status: WoStatus.dikerjakan,
  workType: 'PANGKAS',
  teamType: 'ROW',
  targetLabel: 'PH-001 · Bambu · F.REOG.000123',
  feeder: 'REOG',
  section: '-',
  reportTypes: const ['PEKERJAAN_SELESAI'],
  targetRevision: 3,
  workCycle: 2,
  targetType: targetType,
  idPohon: idPohon,
  treeOrigin: origin,
  reportRequiresIdPohon: requiresId,
);

void main() {
  late Directory root;
  late LocalDatabase local;

  setUpAll(sqfliteFfiInit);
  setUp(() {
    root = Directory.systemTemp.createTempSync('ulp_row_id_');
    local = LocalDatabase(
      dbFactory: databaseFactoryFfi,
      dbPath: '${root.path}${Platform.pathSeparator}draft.db',
    );
  });
  tearDown(() {
    try {
      root.deleteSync(recursive: true);
    } on FileSystemException {
      // abaikan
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

  Future<T> drive<T>(WidgetTester tester, Future<T> Function() op) async {
    var done = false;
    final future = op().whenComplete(() => done = true);
    await settle(tester, until: () => done);
    return future;
  }

  Future<void> pumpForm(WidgetTester tester, WorkOrderItem item) async {
    tester.view.devicePixelRatio = 1;
    tester.view.physicalSize = const Size(420, 2800);
    addTearDown(tester.view.reset);
    final sessions = MemorySessionStore();
    await tester.runAsync(() => sessions.save(fakeSession().toJson()));
    await tester.pumpWidget(
      AppScope(
        services: AppServices(
          auth: FakePoskoAuth(),
          sessions: sessions,
          workOrdersFor: (_) => FakeWorkOrderSource(),
          photos: PhotoStore(rootDir: () async => root),
          camera: FakePhotoCapture(),
          location: FakeLocationService(),
          local: local,
          outboxMedia: OutboxMediaStore(rootDir: () async => root),
          fieldApi: FakeWoServer().api(),
        ),
        child: MaterialApp(
          theme: AppTheme.light(),
          home: WorkReportScreen(item: item, reportType: 'PEKERJAAN_SELESAI'),
        ),
      ),
    );
    await settle(
      tester,
      until: () => find.byType(PhotoAttachmentField).evaluate().length >= 2,
    );
  }

  Future<void> fillAll(WidgetTester tester) async {
    for (final label in ['Foto Before *', 'Foto After *']) {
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
    await tester.tap(find.text('Ambil lokasi saya'));
    await tester.pump();
    await tester.tap(find.widgetWithText(FilterChip, '1'));
    await tester.pump();
    await tester.enterText(
      find.byKey(const ValueKey('row_condition_before')),
      'Dahan menyentuh JTM',
    );
    await tester.enterText(
      find.byKey(const ValueKey('row_condition_after')),
      'Dahan dipangkas, jarak aman',
    );
    await tester.ensureVisible(
      find.byKey(const ValueKey('row_distance_value')),
    );
    await tester.enterText(
      find.byKey(const ValueKey('row_distance_value')),
      '2,5',
    );
    await tester.tap(find.text('M').last);
    await tester.pump();
  }

  Future<void> submit(WidgetTester tester, {bool expectSaved = true}) async {
    await tester.ensureVisible(find.text('Kirim laporan'));
    await tester.tap(find.text('Kirim laporan'));
    await settle(
      tester,
      until: expectSaved
          ? () => find
                .textContaining('Laporan tersimpan di HP')
                .evaluate()
                .isNotEmpty
          : null,
    );
  }

  testWidgets('pohon dari server: ID terkunci, tidak dikirim, revisi beku', (
    tester,
  ) async {
    await pumpForm(
      tester,
      _row(
        targetType: 'POHON',
        idPohon: 'PH-001',
        origin: 'SPS',
        requiresId: false,
      ),
    );
    expect(find.byKey(const ValueKey('row_id_pohon_locked')), findsOneWidget);
    expect(find.byKey(const ValueKey('row_id_pohon')), findsNothing);
    expect(find.text('PH-001'), findsOneWidget);
    expect(find.textContaining('Pohon data SPS'), findsWidgets);

    await fillAll(tester);
    await submit(tester);
    final entries = await drive(
      tester,
      () => OutboxRepository(local, _owner).pending(),
    );
    expect(entries, hasLength(1));
    final payload = entries.single.payload;
    expect(payload.containsKey('vegetation_id_pohon'), isFalse);
    expect(payload['target_revision'], 3);
    expect(payload['work_cycle'], 2);
    expect(payload['vegetation_distance_value'], '2,5');
    await drive(tester, local.close);
  });

  testWidgets('target lokasi: ID POHON wajib sebelum masuk outbox', (
    tester,
  ) async {
    await pumpForm(tester, _row(targetType: 'LOKASI', requiresId: true));
    expect(find.text('ID POHON (wajib)'), findsOneWidget);
    expect(find.byKey(const ValueKey('row_id_pohon')), findsOneWidget);

    await fillAll(tester);
    await submit(tester);
    expect(
      find.text('ID POHON wajib diisi untuk target lokasi.'),
      findsOneWidget,
    );
    var entries = await drive(
      tester,
      () => OutboxRepository(local, _owner).pending(),
    );
    expect(entries, isEmpty, reason: 'tidak dibekukan tanpa ID POHON');

    await tester.ensureVisible(find.byKey(const ValueKey('row_id_pohon')));
    await tester.enterText(find.byKey(const ValueKey('row_id_pohon')), 'PH-77');
    await submit(tester);
    entries = await drive(
      tester,
      () => OutboxRepository(local, _owner).pending(),
    );
    expect(entries, hasLength(1));
    expect(entries.single.payload['vegetation_id_pohon'], 'PH-77');
    expect(entries.single.payload['target_revision'], 3);
    expect(entries.single.payload['work_cycle'], 2);
    await drive(tester, local.close);
  });

  testWidgets('server lama: ID POHON opsional seperti sebelumnya', (
    tester,
  ) async {
    await pumpForm(
      tester,
      const WorkOrderItem(
        id: '01a1960d-ed3d-7000-8000-0000000000aa',
        code: 'WO-ROW-1',
        status: WoStatus.dikerjakan,
        workType: 'PANGKAS',
        teamType: 'ROW',
        targetLabel: 'PH',
        feeder: 'REOG',
        section: '-',
        reportTypes: ['PEKERJAAN_SELESAI'],
      ),
    );
    expect(find.text('ID POHON (opsional)'), findsOneWidget);
    expect(find.byKey(const ValueKey('row_id_pohon')), findsOneWidget);
  });
}
