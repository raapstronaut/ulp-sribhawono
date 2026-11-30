import 'dart:async';

import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:mobile/app/app_scope.dart';
import 'package:mobile/core/storage/outbox_store.dart';
import 'package:mobile/core/storage/session_store.dart';
import 'package:mobile/core/theme/app_theme.dart';
import 'package:mobile/features/auth/screens/login_screen.dart';
import 'package:mobile/features/posko/data/dashboard_snapshot_store.dart';
import 'package:mobile/features/posko/home/beranda_data.dart';
import 'package:mobile/features/posko/home/beranda_screen.dart';
import 'package:mobile/features/work_orders/data/work_order_read_api.dart';
import 'package:mobile/features/work_orders/screens/daftar_wo_screen.dart';
import 'package:mobile/features/work_orders/screens/detail_wo_screen.dart';

import 'support/fake_posko_auth.dart';
import 'support/fake_posko_ops.dart';
import 'support/fake_work_orders.dart';

final _session = fakeSession();
final _key = _session.accountKey;

Future<MemoryDashboardSnapshotStore> pumpBeranda(
  WidgetTester tester, {
  FakeWorkOrderSource? source,
  FakePoskoOps? ops,
  OutboxStore outbox = const EmptyOutboxStore(),
  MemoryDashboardSnapshotStore? snapshots,
  Size size = const Size(360, 800),
  bool settle = true,
}) async {
  tester.view.devicePixelRatio = 1;
  tester.view.physicalSize = size;
  addTearDown(tester.view.reset);
  final store = snapshots ?? MemoryDashboardSnapshotStore();
  final wo = source ?? FakeWorkOrderSource();
  await tester.pumpWidget(
    AppScope(
      services: AppServices(
        auth: FakePoskoAuth(),
        sessions: MemorySessionStore(),
        workOrdersFor: (_) => wo,
        outbox: outbox,
        poskoOpsFor: (_) => ops ?? FakePoskoOps(),
        dashboardSnapshots: store,
      ),
      child: MaterialApp(
        theme: AppTheme.light(),
        home: BerandaScreen(
          session: _session,
          auth: FakePoskoAuth(),
          clock: () => DateTime.utc(2026, 10, 24, 2, 30),
        ),
      ),
    ),
  );
  if (settle) await tester.pumpAndSettle();
  return store;
}

void main() {
  testWidgets('dashboard: identitas, shift, progres, PASILA, P0, sinkron', (
    tester,
  ) async {
    await pumpBeranda(tester);

    expect(find.text('POSKO JABUNG'), findsOneWidget);
    expect(find.text('Shift A · Pagi'), findsOneWidget);
    expect(find.text('Sabtu, 24 Okt · 08:00–16:00'), findsOneWidget);
    // Progres APKUK: 6 WO shift ini dari work-feed, bukan angka target.
    expect(find.text('6 WO shift ini'), findsOneWidget);
    expect(find.text('/ 6 selesai'), findsOneWidget);
    expect(find.text('Selesai 2'), findsOneWidget);
    expect(find.text('Dikerjakan 1'), findsOneWidget);
    expect(find.text('Belum 3'), findsOneWidget);
    // Pekerjaan aktif.
    expect(find.text('4'), findsOneWidget);
    expect(find.text('1 sedang dikerjakan'), findsOneWidget);
    // P0 kosong tidak ditampilkan sebagai 0/1.
    expect(find.text('Belum ada P0 shift ini'), findsOneWidget);
    // PASILA.
    expect(find.text('Patroli belum ada laporan'), findsOneWidget);
    expect(find.text('REC JABO · JAIPONG'), findsOneWidget);
    // Outbox kosong.
    expect(find.text('Semua laporan sudah terkirim'), findsOneWidget);
    // Tugas berikutnya.
    expect(find.text('Tiang JP-045'), findsOneWidget);
  });

  testWidgets('P0 selesai dihitung dari GET /p0 shift ini', (tester) async {
    await pumpBeranda(
      tester,
      ops: FakePoskoOps(
        p0: [
          sampleP0(n: 1, stage: 'SELESAI', woStatus: 'SELESAI'),
          sampleP0(
            n: 2,
            stage: 'MENUNGGU_VERIFIKASI',
            woStatus: 'MENUNGGU_VERIFIKASI',
          ),
        ],
      ),
    );

    expect(find.text('1/2'), findsOneWidget);
    expect(find.text('1 menunggu verifikasi'), findsOneWidget);
  });

  testWidgets('status sinkronisasi dari outbox akun ini', (tester) async {
    final outbox = MemoryOutboxStore({_key: 3})..failed[_key] = 1;
    await pumpBeranda(tester, outbox: outbox);

    expect(find.text('1 laporan gagal terkirim'), findsOneWidget);
    expect(
      find.text('Perlu tindakan di Antrean kiriman · 2 lainnya menunggu'),
      findsOneWidget,
    );
  });

  testWidgets('laporan menunggu tanpa yang gagal', (tester) async {
    await pumpBeranda(tester, outbox: MemoryOutboxStore({_key: 2}));
    expect(find.text('2 laporan menunggu sinkronisasi'), findsOneWidget);
  });

  testWidgets('loading: progres dan tugas menunggu server', (tester) async {
    final source = FakeWorkOrderSource()..hold = Completer<void>();
    await pumpBeranda(tester, source: source, settle: false);
    await tester.pump();

    expect(find.text('Memuat progres dari server...'), findsOneWidget);
    expect(find.text('Memuat pekerjaan dari server...'), findsOneWidget);
    expect(find.text('/ 6 selesai'), findsNothing);

    source.hold!.complete();
    await tester.pumpAndSettle();
    expect(find.text('/ 6 selesai'), findsOneWidget);
  });

  testWidgets('kosong: tanpa WO dan tanpa sesi PASILA', (tester) async {
    await pumpBeranda(
      tester,
      source: FakeWorkOrderSource(active: [], history: []),
      ops: FakePoskoOps(sessions: []),
    );

    expect(find.text('Belum ada WO APKUK untuk shift ini.'), findsOneWidget);
    expect(find.text('Belum ada tugas pada shift ini.'), findsOneWidget);
    expect(find.text('Sesi shift ini belum dibuat server'), findsOneWidget);
  });

  testWidgets('galat work-feed: kartu galat, PASILA tetap tampil', (
    tester,
  ) async {
    await pumpBeranda(
      tester,
      source: FakeWorkOrderSource(
        error: 'Server Laravel sedang mengalami masalah.',
      ),
    );

    expect(
      find.text('Server Laravel sedang mengalami masalah.'),
      findsOneWidget,
    );
    expect(find.text('Coba lagi'), findsOneWidget);
    expect(find.text('Progres belum dapat dimuat.'), findsOneWidget);
    expect(find.text('Patroli belum ada laporan'), findsOneWidget);
  });

  testWidgets('galat PASILA saja: WO tetap tampil', (tester) async {
    await pumpBeranda(
      tester,
      ops: FakePoskoOps(
        pasilaError: const WorkOrderReadError(
          'Server Laravel sedang mengalami masalah.',
        ),
      ),
    );

    expect(find.text('/ 6 selesai'), findsOneWidget);
    expect(
      find.text('Server Laravel sedang mengalami masalah.'),
      findsOneWidget,
    );
  });

  testWidgets('berhasil dimuat: angka disimpan untuk offline', (tester) async {
    final store = await pumpBeranda(tester);

    final saved = store.saved[_key]!;
    expect(saved['shift'], '2026-10-24/A');
    expect(saved['fetched_at'], '2026-10-24T02:30:00.000Z');
    expect(saved.toString(), isNot(contains('token')));
  });

  testWidgets('offline: menampilkan data terakhir dengan waktunya', (
    tester,
  ) async {
    const shift = CurrentShift(
      code: 'A',
      name: 'Pagi',
      time: '08:00–16:00 WIB',
      operationalDate: '2026-10-24',
    );
    final snapshot = BerandaData.fromApi(
      poskoName: 'JABUNG',
      teamName: 'POSKO JABUNG',
      shift: shift,
      active: sampleActive,
      history: sampleHistory,
      pasilaSessions: [samplePasila(patrolStatus: 'NIHIL')],
      p0Items: const [],
    ).toSnapshot(shift: shift, fetchedAt: DateTime.utc(2026, 10, 24, 2, 5));
    final store = MemoryDashboardSnapshotStore()..saved[_key] = snapshot;

    await pumpBeranda(
      tester,
      snapshots: store,
      source: FakeWorkOrderSource(
        error: 'Koneksi timeout. Coba muat ulang.',
        offline: true,
      ),
      ops: FakePoskoOps(
        pasilaError: const WorkOrderReadError('timeout', offline: true),
        p0Error: const WorkOrderReadError('timeout', offline: true),
      ),
    );

    expect(find.text('Offline · server tidak terjangkau'), findsOneWidget);
    expect(
      find.text('Menampilkan data terakhir pukul 09:05 WIB.'),
      findsOneWidget,
    );
    expect(find.text('/ 6 selesai'), findsOneWidget);
    expect(find.text('Nihil · sesi belum ditutup'), findsOneWidget);
    expect(find.textContaining('Detail tugas perlu sinyal'), findsOneWidget);
  });

  testWidgets('offline tanpa data tersimpan shift ini', (tester) async {
    final store = MemoryDashboardSnapshotStore()
      ..saved[_key] = {
        'shift': '2026-10-23/C', // shift lain: tidak dipakai
        'fetched_at': '2026-10-23T20:00:00Z',
        'apkuk': {'total': 6, 'done': 6, 'in_progress': 0},
      };
    await pumpBeranda(
      tester,
      snapshots: store,
      source: FakeWorkOrderSource(error: 'timeout', offline: true),
      ops: FakePoskoOps(
        pasilaError: const WorkOrderReadError('timeout', offline: true),
      ),
    );

    expect(
      find.text('Belum ada data shift ini yang tersimpan di HP.'),
      findsOneWidget,
    );
    expect(find.text('Progres belum dapat dimuat.'), findsOneWidget);
    expect(find.text('/ 6 selesai'), findsNothing);
  });

  testWidgets('sesi tidak berlaku dari PASILA: kembali ke Login', (
    tester,
  ) async {
    await pumpBeranda(
      tester,
      ops: FakePoskoOps(
        pasilaError: const WorkOrderReadError(
          'Sesi berakhir. Silakan login ulang.',
          sessionInvalid: true,
        ),
      ),
    );

    expect(find.byType(LoginScreen), findsOneWidget);
  });

  testWidgets('tombol lanjutkan membuka detail tugas berikutnya', (
    tester,
  ) async {
    await pumpBeranda(tester);

    // Font tes lebih lebar dari font asli, jadi tombol bisa di bawah layar.
    await tester.ensureVisible(find.text('Lanjutkan pekerjaan'));
    await tester.pump();
    await tester.tap(find.text('Lanjutkan pekerjaan'));
    await tester.pumpAndSettle();

    expect(find.byType(DetailWoScreen), findsOneWidget);
    expect(find.text('Tiang JP-045'), findsOneWidget);
  });

  testWidgets('tanpa shell: kartu Aktif membuka Daftar WO', (tester) async {
    await pumpBeranda(tester);

    await tester.tap(find.text('Aktif'));
    await tester.pumpAndSettle();

    expect(find.byType(DaftarWoScreen), findsOneWidget);
    await tester.tap(find.byTooltip('Kembali ke beranda'));
    await tester.pumpAndSettle();
    expect(find.byType(DaftarWoScreen), findsNothing);
  });

  testWidgets('menu yang belum dibuat memberi tahu belum tersedia', (
    tester,
  ) async {
    await pumpBeranda(tester);

    await tester.tap(find.byTooltip('Notifikasi'));
    await tester.pump();

    expect(find.text('Notifikasi belum tersedia'), findsOneWidget);
  });

  testWidgets('tidak overflow pada HP kecil', (tester) async {
    await pumpBeranda(
      tester,
      size: const Size(320, 568),
      outbox: MemoryOutboxStore({_key: 3})..failed[_key] = 1,
    );

    expect(tester.takeException(), isNull);
  });
}
