// Kompatibilitas draf laporan ROW: draf versi lama (hanya `notes`) tidak
// kehilangan catatan, draf baru (kondisi sebelum/sesudah) dipulihkan utuh,
// dan isi yang dikirim ke outbox tidak mengarang kondisi.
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
final _clock = DateTime.utc(2026, 10, 24, 3);

const _row = WorkOrderItem(
  id: '01a1960d-ed3d-7000-8000-0000000000aa',
  code: 'WO-ROW-20261024-0001',
  status: WoStatus.dikerjakan,
  workType: 'PANGKAS',
  teamType: 'ROW',
  targetLabel: '100201 · Bambu · JP-11',
  feeder: 'REOG',
  section: '-',
  reportTypes: ['PEKERJAAN_SELESAI'],
);

void main() {
  late Directory root;
  late LocalDatabase local;

  setUpAll(sqfliteFfiInit);
  setUp(() {
    root = Directory.systemTemp.createTempSync('ulp_row_draft_');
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

  Future<T> drive<T>(WidgetTester tester, Future<T> Function() op) async {
    var done = false;
    final future = op().whenComplete(() => done = true);
    await settle(tester, until: () => done);
    return future;
  }

  String draftKey() => WorkReportScreen.draftKeyFor(_row, 'PEKERJAAN_SELESAI');

  Future<void> seedDraft(WidgetTester tester, Map<String, dynamic> payload) =>
      tester.runAsync(
        () => DraftRepository(local, _owner).save(
          Draft(
            draftKey: draftKey(),
            kind: woReportKind,
            workOrderId: _row.id,
            formVersion: workReportFormVersion,
            payload: payload,
          ),
          now: _clock,
        ),
      );

  Future<void> pumpForm(WidgetTester tester) async {
    tester.view.devicePixelRatio = 1;
    tester.view.physicalSize = const Size(420, 2600);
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
          home: const WorkReportScreen(
            item: _row,
            reportType: 'PEKERJAAN_SELESAI',
          ),
        ),
      ),
    );
    await settle(
      tester,
      until: () => find.byType(PhotoAttachmentField).evaluate().length >= 2,
    );
  }

  Future<void> completeRequired(WidgetTester tester) async {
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
  }

  /// WP-05: jarak hasil ukur dan satuan wajib pada laporan ROW selesai.
  Future<void> fillDistance(WidgetTester tester) async {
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

  Future<List<OutboxEntry>> outbox(WidgetTester tester) =>
      drive(tester, () => OutboxRepository(local, _owner).pending());

  String fieldText(WidgetTester tester, String key) =>
      tester.widget<TextField>(find.byKey(ValueKey(key))).controller!.text;

  testWidgets('draf lama (hanya notes): catatan tampil, tidak dibuang, '
      'ikut dikirim berlabel; kondisi tidak dikarang', (tester) async {
    await seedDraft(tester, {
      'report_type': 'PEKERJAAN_SELESAI',
      'notes': 'Bambu condong, sebagian sudah dipotong warga',
    });
    await pumpForm(tester);

    expect(find.text('Catatan dari draf sebelumnya'), findsOneWidget);
    expect(
      fieldText(tester, 'row_legacy_note'),
      'Bambu condong, sebagian sudah dipotong warga',
    );
    // Kondisi tidak diisi otomatis dari catatan lama.
    expect(fieldText(tester, 'row_condition_before'), isEmpty);
    expect(fieldText(tester, 'row_condition_after'), isEmpty);

    await completeRequired(tester);
    await tester.enterText(
      find.byKey(const ValueKey('row_condition_before')),
      'Dahan bambu menyentuh JTM',
    );
    await tester.enterText(
      find.byKey(const ValueKey('row_condition_after')),
      'Dahan dipangkas, jarak aman',
    );
    await tester.pump();
    await fillDistance(tester);
    await tester.tap(find.text('Kirim laporan'));
    await settle(
      tester,
      until: () =>
          find.textContaining('Laporan tersimpan di HP').evaluate().isNotEmpty,
    );

    final entries = await outbox(tester);
    expect(entries, hasLength(1));
    expect(
      entries.single.payload['notes'],
      'Kondisi sebelum: Dahan bambu menyentuh JTM\n'
      'Kondisi sesudah: Dahan dipangkas, jarak aman\n'
      'Catatan: Bambu condong, sebagian sudah dipotong warga',
    );
    // WP-05: kontrak vegetasi dibekukan bersama payload; jarak mentah
    // apa adanya, kondisi = "Kondisi sesudah", tanpa ID POHON bila kosong.
    final payload = entries.single.payload;
    expect(payload['vegetation_contract'], 1);
    expect(payload['vegetation_distance_value'], '2,5');
    expect(payload['vegetation_distance_unit'], 'M');
    expect(payload['vegetation_condition_note'], 'Dahan dipangkas, jarak aman');
    expect(payload.containsKey('vegetation_id_pohon'), isFalse);
    await drive(tester, local.close);
  });

  testWidgets('draf lama tetap tersimpan selama kondisi belum lengkap', (
    tester,
  ) async {
    await seedDraft(tester, {'notes': 'Catatan lama petugas'});
    await pumpForm(tester);
    await tester.enterText(
      find.byKey(const ValueKey('row_condition_before')),
      'Pohon condong',
    );
    await tester.pump(const Duration(milliseconds: 500)); // jeda simpan draf
    await settle(tester);

    final draft = await drive(
      tester,
      () => DraftRepository(local, _owner).get(draftKey()),
    );
    expect(draft!.payload['notes'], 'Catatan lama petugas');
    expect(draft.payload['condition_before'], 'Pohon condong');
    expect(await outbox(tester), isEmpty);
    await drive(tester, local.close);
  });

  testWidgets('draf baru: kedua kondisi dipulihkan, tanpa catatan lama', (
    tester,
  ) async {
    await seedDraft(tester, {
      'condition_before': 'Dahan menyentuh JTM',
      'condition_after': 'Dahan dipangkas',
    });
    await pumpForm(tester);

    expect(find.text('Catatan dari draf sebelumnya'), findsNothing);
    expect(fieldText(tester, 'row_condition_before'), 'Dahan menyentuh JTM');
    expect(fieldText(tester, 'row_condition_after'), 'Dahan dipangkas');
    await fillDistance(tester);

    await completeRequired(tester);
    await tester.tap(find.text('Kirim laporan'));
    await settle(
      tester,
      until: () =>
          find.textContaining('Laporan tersimpan di HP').evaluate().isNotEmpty,
    );
    final entries = await outbox(tester);
    expect(
      entries.single.payload['notes'],
      'Kondisi sebelum: Dahan menyentuh JTM\nKondisi sesudah: Dahan dipangkas',
    );
    await drive(tester, local.close);
  });

  testWidgets('gabungan melebihi 2000 karakter: ditahan, draf tidak hilang', (
    tester,
  ) async {
    await seedDraft(tester, {
      'notes': 'x' * 1500,
      'condition_before': 'a' * 300,
      'condition_after': 'b' * 300,
    });
    await pumpForm(tester);
    await completeRequired(tester);
    await tester.tap(find.text('Kirim laporan'));
    await tester.pump();

    expect(find.textContaining('terlalu panjang'), findsOneWidget);
    expect(find.byType(WorkReportScreen), findsOneWidget);
    expect(await outbox(tester), isEmpty);
    final draft = await drive(
      tester,
      () => DraftRepository(local, _owner).get(draftKey()),
    );
    expect(draft!.payload['notes'], 'x' * 1500);
    await drive(tester, local.close);
  });
}
