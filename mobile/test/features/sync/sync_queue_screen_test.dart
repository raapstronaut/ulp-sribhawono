import 'dart:io';

import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:mobile/app/app_scope.dart';
import 'package:mobile/core/api/api_client.dart';
import 'package:mobile/core/storage/local_database.dart';
import 'package:mobile/core/storage/outbox_repository.dart';
import 'package:mobile/core/storage/session_store.dart';
import 'package:mobile/core/theme/app_theme.dart';
import 'package:mobile/features/sync/screens/sync_queue_screen.dart';
import 'package:mobile/core/sync/outbox_sync_engine.dart';
import 'package:mobile/core/sync/sync_controller.dart';
import 'package:sqflite_common_ffi/sqflite_ffi.dart';

import '../../support/fake_posko_auth.dart';
import '../../support/fake_work_orders.dart';

class _SessionInvalidEngine extends OutboxSyncEngine {
  _SessionInvalidEngine(LocalDatabase local, String owner)
    : super(
        local: local,
        api: ApiClient(baseUrl: 'https://invalid.test/api/v1/mobile'),
        credentials: () async =>
            SyncCredentials(ownerKey: owner, token: 'test-token'),
      );

  @override
  Future<SyncReport> runOnce({int maxItems = 50}) async =>
      const SyncReport(SyncStop.sessionInvalid);
}

void main() {
  late Directory dir;
  late LocalDatabase local;
  const owner = 'account:1';

  setUpAll(sqfliteFfiInit);
  setUp(() {
    dir = Directory.systemTemp.createTempSync('ulp_queue_');
    local = LocalDatabase(
      dbFactory: databaseFactoryFfi,
      dbPath: '${dir.path}${Platform.pathSeparator}queue.db',
    );
  });
  tearDown(() {
    try {
      dir.deleteSync(recursive: true);
    } on FileSystemException {
      // Windows bisa masih memegang file sesaat.
    }
  });

  Future<void> settle(WidgetTester tester, Finder until) async {
    for (var i = 0; i < 60; i++) {
      await tester.runAsync(
        () => Future<void>.delayed(const Duration(milliseconds: 40)),
      );
      await tester.pump(const Duration(milliseconds: 40));
      if (until.evaluate().isNotEmpty) return;
    }
  }

  testWidgets('menampilkan status kiriman dan Kirim ulang untuk yang gagal', (
    tester,
  ) async {
    tester.view.devicePixelRatio = 1;
    tester.view.physicalSize = const Size(400, 1200);
    addTearDown(tester.view.reset);
    final repo = OutboxRepository(local, owner);
    late int failedId;
    await tester.runAsync(() async {
      await repo.enqueue(
        const NewSubmission(
          kind: 'WO_REPORT',
          path: 'work-orders/a/reports',
          payload: {'report_type': 'PEMASANGAN_SELESAI'},
          formVersion: 1,
        ),
      );
      failedId = await repo.enqueue(
        const NewSubmission(
          kind: 'WO_REPORT',
          path: 'work-orders/b/reports',
          payload: {'report_type': 'PEKERJAAN_SELESAI'},
          formVersion: 1,
        ),
      );
      await repo.markSending(failedId);
      await repo.markActionRequired(
        failedId,
        statusCode: 409,
        error: 'WO berstatus Selesai',
      );
      // Antrean akun lain tidak boleh tampil.
      await OutboxRepository(local, 'account:2').enqueue(
        const NewSubmission(
          kind: 'PASILA_FINDING',
          path: 'pasila/x/findings',
          payload: {},
          formVersion: 1,
        ),
      );
    });

    await tester.pumpWidget(
      AppScope(
        services: AppServices(
          auth: FakePoskoAuth(),
          sessions: MemorySessionStore(),
          workOrdersFor: (_) => FakeWorkOrderSource(),
          local: local,
        ),
        child: MaterialApp(
          theme: AppTheme.light(),
          home: const SyncQueueScreen(ownerKey: owner),
        ),
      ),
    );
    await settle(tester, find.text('Kirim ulang'));

    expect(find.text('Laporan pekerjaan'), findsNWidgets(2));
    expect(find.text('Tersimpan di HP'), findsOneWidget);
    expect(find.text('Gagal — tetap tersimpan'), findsOneWidget);
    expect(find.text('WO berstatus Selesai'), findsOneWidget);
    expect(find.text('Temuan PASILA'), findsNothing);

    await tester.tap(find.text('Kirim ulang'));
    await settle(tester, find.text('Kirim ulang').hitTestable());
    await tester.runAsync(() async {
      for (var i = 0; i < 20; i++) {
        final entry = await repo.get(failedId);
        if (entry!.state == OutboxState.queued) break;
        await Future<void>.delayed(const Duration(milliseconds: 30));
      }
    });
    final retried = (await tester.runAsync(() => repo.get(failedId)))!;
    expect(retried.state, OutboxState.queued);
    await tester.runAsync(local.close);
  });

  testWidgets('401 mengakhiri sesi ke Login dan mempertahankan outbox', (
    tester,
  ) async {
    final sessions = MemorySessionStore();
    await sessions.save(fakeSession().toJson());
    final repo = OutboxRepository(local, owner);
    final id = (await tester.runAsync(
      () => repo.enqueue(
        const NewSubmission(
          kind: 'WO_REPORT',
          path: 'work-orders/wo-1/reports',
          payload: {'report_type': 'PEKERJAAN_SELESAI'},
          formVersion: 1,
        ),
      ),
    ))!;
    final sync = SyncController(engine: _SessionInvalidEngine(local, owner));
    await tester.pumpWidget(
      AppScope(
        services: AppServices(
          auth: FakePoskoAuth(),
          sessions: sessions,
          workOrdersFor: (_) => FakeWorkOrderSource(),
          local: local,
          sync: sync,
        ),
        child: MaterialApp(home: const SyncQueueScreen(ownerKey: owner)),
      ),
    );
    await tester.tap(find.text('Kirim sekarang'));
    await settle(
      tester,
      find.text('Sesi berakhir. Silakan login ulang dengan akun yang sama.'),
    );
    expect(find.text('Masuk'), findsOneWidget);
    expect(await sessions.read(), isNull);
    final pending = await tester.runAsync(() => repo.get(id));
    expect(pending!.state, OutboxState.queued);
    await tester.runAsync(local.close);
  });
}
