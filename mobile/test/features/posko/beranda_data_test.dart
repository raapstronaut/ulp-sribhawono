import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:mobile/core/storage/local_database.dart';
import 'package:mobile/core/storage/outbox_repository.dart';
import 'package:mobile/features/posko/data/dashboard_snapshot_store.dart';
import 'package:mobile/features/posko/data/posko_ops_source.dart';
import 'package:mobile/features/posko/home/beranda_data.dart';
import 'package:mobile/features/work_orders/models/work_order.dart';
import 'package:mobile/shared/widgets/wo_status_chip.dart';
import 'package:sqflite_common_ffi/sqflite_ffi.dart';

import '../../support/fake_posko_ops.dart';
import '../../support/fake_work_orders.dart';

const _shift = CurrentShift(
  code: 'A',
  name: 'Pagi',
  time: '08:00–16:00 WIB',
  operationalDate: '2026-10-24',
);

BerandaData _build({
  List<WorkOrderItem>? active,
  List<WorkOrderItem>? history,
  List<PasilaSessionSummary>? pasila,
  List<P0Summary>? p0,
  CurrentShift? shift = _shift,
}) => BerandaData.fromApi(
  poskoName: 'JABUNG',
  teamName: 'Tim Jabung A',
  shift: shift,
  active: active ?? sampleActive,
  history: history ?? sampleHistory,
  pasilaSessions: pasila,
  p0Items: p0,
);

void main() {
  group('progres WO APKUK', () {
    test('dihitung dari WO APKUK shift berjalan', () {
      final data = _build();
      expect(data.apkuk.total, 6);
      expect(data.apkuk.done, 2);
      expect(data.apkuk.inProgress, 1);
      expect(data.apkuk.notStarted, 3);
      expect(data.activeCount, 4);
      expect(data.activeInProgress, 1);
    });

    test('WO P0, WO shift lain, dan WO dibatalkan tidak dihitung', () {
      final p0Wo = testWorkOrder(
        7,
        'P0-1',
        WoStatus.ditugaskan,
        workType: 'P0',
      );
      final otherShift = testWorkOrder(
        8,
        'JP-1',
        WoStatus.ditugaskan,
        shiftCode: 'B',
      );
      final cancelled = testWorkOrder(9, 'JP-2', WoStatus.dibatalkan);
      final data = _build(
        active: [...sampleActive, p0Wo, otherShift],
        history: [...sampleHistory, cancelled],
      );
      expect(data.apkuk.total, 6);
      // Pekerjaan aktif = semua WO berjalan tim, termasuk P0.
      expect(data.activeCount, 6);
    });

    test('WO yang muncul di active dan history dihitung sekali', () {
      // ID sama dengan WO aktif pertama (n = 3).
      final moved = testWorkOrder(3, 'JP-045', WoStatus.selesai);
      final data = _build(history: [...sampleHistory, moved]);
      expect(data.apkuk.total, 6);
      expect(data.apkuk.done, 3);
    });

    test('tanpa shift dari server: tidak ada progres yang dikarang', () {
      final data = _build(shift: null);
      expect(data.apkuk.total, 0);
      expect(data.shiftLabel, 'Shift belum tersedia');
    });
  });

  group('P0 shift berjalan', () {
    test('selesai hanya bila WO P0 SELESAI; tidak dilanjutkan diabaikan', () {
      final p0 = P0ShiftProgress.fromItems(_shift, [
        sampleP0(n: 1, stage: 'SELESAI', woStatus: 'SELESAI'),
        sampleP0(
          n: 2,
          stage: 'MENUNGGU_VERIFIKASI',
          woStatus: 'MENUNGGU_VERIFIKASI',
        ),
        sampleP0(n: 3, stage: 'TIDAK_DILANJUTKAN', woStatus: 'DIBATALKAN'),
        sampleP0(n: 4, shift: 'B'),
      ]);
      expect(p0.total, 2);
      expect(p0.done, 1);
      expect(p0.awaitingVerification, 1);
    });

    test('tanpa P0 di shift: total nol, bukan target palsu', () {
      final p0 = P0ShiftProgress.fromItems(_shift, [
        sampleP0(date: '2026-10-23'),
      ]);
      expect(p0.total, 0);
    });
  });

  group('PASILA', () {
    test('memilih sesi is_current', () {
      final card = PasilaCardData.fromSessions(_shift, [
        samplePasila(isCurrent: false, shift: 'C', date: '2026-10-23'),
        samplePasila(patrolStatus: 'ADA_TEMUAN', findingCount: 2),
      ]);
      expect(card.status, '2 temuan · sesi belum ditutup');
      expect(card.detail, 'REC JABO · JAIPONG');
      expect(card.done, isFalse);
    });

    test('tanpa is_current: cocokkan tanggal operasional dan shift', () {
      final card = PasilaCardData.fromSessions(_shift, [
        samplePasila(isCurrent: false, patrolStatus: 'NIHIL'),
      ]);
      expect(card.status, 'Nihil · sesi belum ditutup');
    });

    test('sesi belum dibuat server', () {
      final card = PasilaCardData.fromSessions(_shift, [
        samplePasila(isCurrent: false, shift: 'C', date: '2026-10-23'),
      ]);
      expect(card.session, isNull);
      expect(card.status, 'Sesi shift ini belum dibuat server');
      expect(card.detail, isNull);
    });

    test('sesi ditutup dan section belum ditentukan', () {
      expect(
        PasilaCardData(
          samplePasila(
            status: 'DITUTUP',
            patrolStatus: 'ADA_TEMUAN',
            findingCount: 3,
            closureOutcome: 'ADA_TEMUAN',
          ),
        ).status,
        'Ditutup · 3 temuan',
      );
      final pending = PasilaCardData(samplePasila(section: null));
      expect(pending.status, 'Patroli belum ada laporan');
      expect(pending.detail, 'Section menunggu penentuan Admin');
    });
  });

  test('snapshot offline memuat ulang angka yang sama', () {
    final data = _build(
      pasila: [samplePasila(patrolStatus: 'NIHIL')],
      p0: [sampleP0(stage: 'SELESAI', woStatus: 'SELESAI')],
    );
    final json = data.toSnapshot(
      shift: _shift,
      fetchedAt: DateTime.utc(2026, 10, 24, 2, 30),
    );
    expect(json['shift'], '2026-10-24/A');
    final back = BerandaData.fromSnapshot(
      json,
      poskoName: 'JABUNG',
      teamName: 'Tim Jabung A',
      shift: _shift,
    );
    expect(back.apkuk.total, 6);
    expect(back.apkuk.done, 2);
    expect(back.activeCount, 4);
    expect(back.pasila!.status, 'Nihil · sesi belum ditutup');
    expect(back.p0!.done, 1);
    expect(back.nextTask, isNull);
  });

  group('SQLite', () {
    late Directory dir;
    late LocalDatabase local;

    setUpAll(sqfliteFfiInit);
    setUp(() {
      dir = Directory.systemTemp.createTempSync('ulp_dash_');
      local = LocalDatabase(
        dbFactory: databaseFactoryFfi,
        dbPath: '${dir.path}${Platform.pathSeparator}dash.db',
      );
    });
    tearDown(() async {
      await local.close();
      try {
        dir.deleteSync(recursive: true);
      } on FileSystemException {
        // Windows bisa masih memegang file sesaat.
      }
    });

    test('snapshot dipisah per akun', () async {
      final store = SqliteDashboardSnapshotStore(local);
      await store.save('account:1', {
        'shift': '2026-10-24/A',
        'active_count': 4,
      });
      expect((await store.load('account:1'))!['active_count'], 4);
      expect(await store.load('account:2'), isNull);
    });

    test('hitungan outbox: menunggu vs gagal, per akun', () async {
      final outbox = OutboxRepository(local, 'account:1');
      NewSubmission sub() => const NewSubmission(
        kind: 'WO_REPORT',
        path: 'work-orders/x/reports',
        payload: {'report_type': 'PEMASANGAN_SELESAI'},
        formVersion: 1,
      );
      await outbox.enqueue(sub());
      final retry = await outbox.enqueue(sub());
      await outbox.markRetryable(retry, error: 'timeout');
      final conflict = await outbox.enqueue(sub());
      await outbox.markActionRequired(conflict, statusCode: 409, error: 'x');
      final rejected = await outbox.enqueue(sub());
      await outbox.markRejected(rejected, error: 'x');
      final sent = await outbox.enqueue(sub());
      await outbox.markAcknowledged(sent, serverId: 'r1');

      final counts = await SqliteOutboxStore(local).counts('account:1');
      expect(counts.waiting, 2);
      expect(counts.failed, 2);
      expect((await SqliteOutboxStore(local).counts('account:2')).total, 0);
    });
  });
}
