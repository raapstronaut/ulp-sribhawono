import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:mobile/core/api/api_client.dart';
import 'package:mobile/core/storage/local_database.dart';
import 'package:mobile/core/storage/outbox_repository.dart';
import 'package:mobile/core/sync/outbox_sync_engine.dart';
import 'package:mobile/features/work_orders/data/work_order_actions.dart';
import 'package:mobile/features/work_orders/data/work_order_read_api.dart';
import 'package:mobile/features/work_orders/models/work_order.dart';
import 'package:mobile/shared/widgets/wo_status_chip.dart';
import 'package:sqflite_common_ffi/sqflite_ffi.dart';

import '../../support/fake_posko_auth.dart';
import '../../support/fake_wo_server.dart';
import '../../support/work_feed_json.dart';

WorkOrderItem _item(String status, {String workType = 'PEMASANGAN_APKUK'}) =>
    WorkOrderItem.fromLive(
      LiveWorkOrder.fromJson(serverWo(1, status: status, workType: workType)),
    );

OutboxEntry _entry(String kind) => OutboxEntry(
  id: 1,
  clientRequestId: 'k',
  kind: kind,
  path: 'work-orders/x',
  payload: const {},
  formVersion: 1,
  state: OutboxState.queued,
  attempts: 0,
  createdAt: DateTime.utc(2026),
  media: const [],
);

void main() {
  group('WoActions: aksi mengikuti status server', () {
    test('DITUGASKAN / DIJADWALKAN_ULANG: hanya Mulai', () {
      for (final status in ['DITUGASKAN', 'DIJADWALKAN_ULANG']) {
        final a = WoActions.of(_item(status), const WoPendingWork());
        expect(a.canStart, isTrue, reason: status);
        expect(a.canReport, isFalse, reason: status);
      }
    });

    test('DIKERJAKAN: laporan sesuai report_types server', () {
      final a = WoActions.of(_item('DIKERJAKAN'), const WoPendingWork());
      expect(a.canStart, isFalse);
      expect(a.canReport, isTrue);
      expect(a.reportTypes, ['PEMASANGAN_SELESAI', 'TEMUAN_SUDAH_LENGKAP']);

      final p0 = WoActions.of(
        _item('DIKERJAKAN', workType: 'P0'),
        const WoPendingWork(),
      );
      expect(p0.reportTypes, ['PEKERJAAN_SELESAI']);
    });

    test('menunggu verifikasi / reschedule diajukan: hanya kendala', () {
      for (final status in ['MENUNGGU_VERIFIKASI', 'RESCHEDULE_DIAJUKAN']) {
        final a = WoActions.of(_item(status), const WoPendingWork());
        expect(a.canStart || a.canReport, isFalse, reason: status);
        expect(a.canReschedule || a.canEscalate, isFalse, reason: status);
        expect(a.canReportIssue, isTrue, reason: status);
      }
    });

    test('status terminal: tidak ada aksi sama sekali', () {
      for (final status in ['SELESAI', 'SELESAI_DITERUSKAN', 'DIBATALKAN']) {
        final a = WoActions.of(_item(status), const WoPendingWork());
        expect(a.any, isFalse, reason: status);
      }
    });

    test('mulai di antrean HP: laporan boleh, status tetap dari server', () {
      final item = _item('DITUGASKAN');
      final a = WoActions.of(
        item,
        WoPendingWork(entries: [_entry(woStartKind)]),
      );
      expect(a.canStart, isFalse);
      expect(a.canReport, isTrue);
      expect(a.notice, contains('Mulai pekerjaan tersimpan di HP'));
      expect(item.status, WoStatus.ditugaskan);
    });

    test('laporan di antrean HP: tidak ada aksi baru (cegah ganda)', () {
      final a = WoActions.of(
        _item('DIKERJAKAN'),
        WoPendingWork(entries: [_entry(woReportKind)]),
      );
      expect(a.canStart || a.canReport, isFalse);
      expect(a.canReschedule || a.canEscalate, isFalse);
      // Kendala tetap boleh: WO masih aktif.
      expect(a.canReportIssue, isTrue);
      expect(a.notice, contains('menunggu diterima server'));
    });
  });

  group('WorkOrderStarter', () {
    late Directory dir;
    late LocalDatabase local;
    late FakeWoServer server;
    final session = fakeSession();
    final owner = session.accountKey;

    setUpAll(sqfliteFfiInit);
    setUp(() {
      dir = Directory.systemTemp.createTempSync('ulp_start_');
      local = LocalDatabase(
        dbFactory: databaseFactoryFfi,
        dbPath: '${dir.path}${Platform.pathSeparator}start.db',
      );
      server = FakeWoServer(token: session.token)..add(serverWo(1));
    });
    tearDown(() async {
      await local.close();
      try {
        dir.deleteSync(recursive: true);
      } on FileSystemException {
        // Windows bisa masih memegang file sesaat.
      }
    });

    WorkOrderStarter starter([ApiClient? api]) =>
        WorkOrderStarter(api: api ?? server.api(), local: local);

    test('online: status DIKERJAKAN berasal dari respons server', () async {
      final result = await starter().start(
        session: session,
        item: _item('DITUGASKAN'),
      );
      expect(result, isA<StartAccepted>());
      expect((result as StartAccepted).item.status, WoStatus.dikerjakan);
      expect(server.statusOf(woId(1)), 'DIKERJAKAN');
      expect(await OutboxRepository(local, owner).pendingCount(), 0);
    });

    test('offline: antre di outbox grup WO, status tidak diubah', () async {
      server.online = false;
      final result = await starter().start(
        session: session,
        item: _item('DITUGASKAN'),
      );
      expect(result, isA<StartQueued>());
      final entry = (await OutboxRepository(local, owner).pending()).single;
      expect(entry.kind, woStartKind);
      expect(entry.path, 'work-orders/${woId(1)}/start');
      expect(entry.groupKey, woGroupKey(woId(1)));
      expect(server.statusOf(woId(1)), 'DITUGASKAN');
    });

    test('5xx: antre untuk dicoba lagi', () async {
      final api = ApiClient(
        baseUrl: fakeBaseUrl,
        client: MockClient((_) async => http.Response('', 503)),
      );
      expect(
        await starter(api).start(session: session, item: _item('DITUGASKAN')),
        isA<StartQueued>(),
      );
    });

    test('409: ditolak dengan pesan server, tidak diantrekan', () async {
      server.workOrders[woId(1)]!['status'] = 'MENUNGGU_VERIFIKASI';
      server.workOrders[woId(1)]!['status_label'] = 'Menunggu Verifikasi';
      final result = await starter().start(
        session: session,
        item: _item('DITUGASKAN'),
      );
      expect(
        (result as StartRejected).message,
        'WO berstatus Menunggu Verifikasi; tindakan ini tidak dapat dilakukan.',
      );
      expect(await OutboxRepository(local, owner).pendingCount(), 0);
    });

    test('401: sesi tidak berlaku', () async {
      final result = await starter(FakeWoServer(token: 'lain').api())
          .start(session: session, item: _item('DITUGASKAN'));
      expect(result, isA<StartSessionInvalid>());
    });

    test(
      'masih ada kiriman WO ini: ikut antre tanpa memanggil server',
      () async {
        server.online = false;
        await starter().start(session: session, item: _item('DITUGASKAN'));
        server.online = true;
        server.log.clear();
        final again = await starter().start(
          session: session,
          item: _item('DITUGASKAN'),
        );
        expect(again, isA<StartQueued>());
        expect(server.log, isEmpty);
      },
    );

    test(
      'sinkron: mulai dikirim sebelum laporan, status dari server',
      () async {
        server.online = false;
        await starter().start(session: session, item: _item('DITUGASKAN'));
        // Laporan PEKERJAAN tanpa foto tidak sah; cukup jenis TEMUAN dengan
        // payload JSON untuk menguji urutan dan penolakan server.
        await OutboxRepository(local, owner).enqueue(
          NewSubmission(
            kind: woReportKind,
            path: 'work-orders/${woId(1)}/reports',
            payload: const {
              'report_type': 'PEMASANGAN_SELESAI',
              'installed_quantity': 3,
              'personnel_ids': ['p1'],
            },
            formVersion: 1,
            groupKey: woGroupKey(woId(1)),
          ),
        );

        server.online = true;
        final engine = OutboxSyncEngine(
          local: local,
          api: server.api(),
          credentials: () async =>
              SyncCredentials(ownerKey: owner, token: session.token),
        );
        await engine.runOnce();

        expect(server.log, [
          'POST start ${woId(1)}',
          'POST reports ${woId(1)}',
        ]);
        // Tanpa foto BEFORE/AFTER server menolak (422): WO tetap DIKERJAKAN,
        // laporan tetap di HP untuk diperbaiki. HP tidak menandai SELESAI.
        expect(server.statusOf(woId(1)), 'DIKERJAKAN');
        final left = await OutboxRepository(local, owner).pending();
        expect(left.single.kind, woReportKind);
        expect(left.single.state, OutboxState.rejectedValidation);
      },
    );
  });
}
