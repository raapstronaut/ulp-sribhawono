import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:mobile/app/app_scope.dart';
import 'package:mobile/core/storage/session_store.dart';
import 'package:mobile/core/theme/app_theme.dart';
import 'package:mobile/features/auth/screens/login_screen.dart';
import 'package:mobile/features/work_orders/data/work_order_read_api.dart';
import 'package:mobile/features/work_orders/screens/daftar_wo_screen.dart';
import 'package:mobile/features/work_orders/screens/detail_wo_screen.dart';
import 'package:mobile/features/work_orders/screens/work_order_live_screen.dart';
import 'package:mobile/shared/widgets/wo_status_chip.dart';

import '../../support/fake_posko_auth.dart';
import '../../support/fake_work_orders.dart';

/// 5 WO aktif (halaman 2 per 2) di dua tanggal, lalu 2 riwayat.
final _active = [
  for (var n = 1; n <= 5; n++)
    testWorkOrder(
      10 + n,
      'PG-0$n',
      n == 1 ? WoStatus.dikerjakan : WoStatus.ditugaskan,
      order: n,
    ),
];

Future<void> _pump(
  WidgetTester tester,
  Widget home, {
  Size size = const Size(360, 1600),
}) async {
  tester.view.devicePixelRatio = 1;
  tester.view.physicalSize = size;
  addTearDown(tester.view.reset);
  await tester.pumpWidget(
    AppScope(
      services: AppServices(
        auth: FakePoskoAuth(),
        sessions: MemorySessionStore(),
        workOrdersFor: (_) => FakeWorkOrderSource(),
      ),
      child: MaterialApp(theme: AppTheme.light(), home: home),
    ),
  );
  await tester.pumpAndSettle();
}

DaftarWoScreen _daftar(FakeWorkOrderSource source) =>
    DaftarWoScreen(source: source, subtitle: 'Shift A');

void main() {
  group('paginasi', () {
    testWidgets('jumlah dari server; muat lebih banyak per cakupan', (
      tester,
    ) async {
      final source = FakeWorkOrderSource(active: _active, pageSize: 2);
      await _pump(tester, _daftar(source));

      // Jumlah pil = meta.total, bukan jumlah yang sudah dimuat.
      expect(find.text('Aktif 5'), findsOneWidget);
      expect(find.textContaining('Tiang PG-'), findsNWidgets(2));
      expect(
        find.text('Muat lebih banyak WO aktif (2 dari 5)'),
        findsOneWidget,
      );

      await tester.tap(find.text('Muat lebih banyak WO aktif (2 dari 5)'));
      await tester.pumpAndSettle();
      expect(find.textContaining('Tiang PG-'), findsNWidgets(4));

      await tester.tap(find.text('Muat lebih banyak WO aktif (4 dari 5)'));
      await tester.pumpAndSettle();
      expect(find.textContaining('Tiang PG-'), findsNWidgets(5));
      expect(find.textContaining('Muat lebih banyak WO aktif'), findsNothing);
      expect(source.pagesRequested, [
        'active:1',
        'history:1',
        'active:2',
        'active:3',
      ]);
    });

    testWidgets('tarik untuk refresh memuat ulang dari halaman 1', (
      tester,
    ) async {
      final source = FakeWorkOrderSource(active: _active, pageSize: 2);
      await _pump(tester, _daftar(source));
      await tester.tap(find.text('Muat lebih banyak WO aktif (2 dari 5)'));
      await tester.pumpAndSettle();

      await tester.fling(
        find.textContaining('Tiang PG-').first,
        const Offset(0, 400),
        1000,
      );
      await tester.pumpAndSettle();
      expect(source.pagesRequested.skip(3).toList(), ['active:1', 'history:1']);
      expect(find.textContaining('Tiang PG-'), findsNWidgets(2));
    });

    testWidgets('halaman berikutnya gagal: daftar tetap, pesan tampil', (
      tester,
    ) async {
      final source = FakeWorkOrderSource(active: _active, pageSize: 2)
        ..failMorePages = const WorkOrderReadError(
          'Koneksi timeout. Coba muat ulang.',
          offline: true,
        );
      await _pump(tester, _daftar(source));
      await tester.tap(find.text('Muat lebih banyak WO aktif (2 dari 5)'));
      await tester.pumpAndSettle();

      expect(find.text('Koneksi timeout. Coba muat ulang.'), findsOneWidget);
      expect(find.textContaining('Tiang PG-'), findsNWidgets(2));
      expect(
        find.text('Muat lebih banyak WO aktif (2 dari 5)'),
        findsOneWidget,
      );
    });
  });

  group('filter', () {
    testWidgets('status (di HP) menyaring WO yang sudah dimuat', (
      tester,
    ) async {
      await _pump(tester, _daftar(FakeWorkOrderSource()));

      await tester.tap(find.byTooltip('Filter status'));
      await tester.pumpAndSettle();
      await tester.tap(find.text('Dikerjakan').last);
      await tester.pumpAndSettle();
      expect(find.textContaining('Tiang '), findsOneWidget);
      expect(find.text('Tiang JP-045'), findsOneWidget);

      await tester.tap(find.byTooltip('Filter status'));
      await tester.pumpAndSettle();
      await tester.tap(find.text('Semua').last);
      await tester.pumpAndSettle();
      expect(find.textContaining('Tiang '), findsNWidgets(6));
    });

    testWidgets('tanggal kerja (di HP) dengan peringatan halaman sisa', (
      tester,
    ) async {
      final source = FakeWorkOrderSource(
        active: [
          testWorkOrder(
            30,
            'LAIN-1',
            WoStatus.ditugaskan,
            workDate: '2026-10-25',
          ),
          ..._active,
        ],
        pageSize: 4,
      );
      await _pump(tester, _daftar(source));

      await tester.tap(find.byTooltip('Filter tanggal kerja'));
      await tester.pumpAndSettle();
      await tester.tap(find.text('Minggu, 25 Okt').last);
      await tester.pumpAndSettle();
      expect(find.textContaining('Tiang '), findsOneWidget);
      expect(find.text('Tiang LAIN-1'), findsOneWidget);
      // Halaman 2 belum dimuat: petugas diberi tahu filter hanya lokal.
      expect(
        find.textContaining('Filter status/tanggal hanya menyaring'),
        findsOneWidget,
      );
    });

    testWidgets('filter Selesai = cakupan riwayat server', (tester) async {
      await _pump(tester, _daftar(FakeWorkOrderSource()));
      await tester.tap(find.text('Selesai 2'));
      await tester.pumpAndSettle();
      expect(find.textContaining('Tiang '), findsNWidgets(2));
    });
  });

  group('offline dan galat', () {
    testWidgets('dari cache: pemberitahuan offline dengan waktu unduh', (
      tester,
    ) async {
      await _pump(
        tester,
        _daftar(
          FakeWorkOrderSource(cachedAt: DateTime.utc(2026, 10, 24, 1, 15)),
        ),
      );
      expect(
        find.textContaining(
          'Offline · daftar tersimpan di HP, diunduh 24 Okt · 08:15 WIB',
        ),
        findsOneWidget,
      );
      expect(find.textContaining('Muat lebih banyak'), findsNothing);
      expect(find.textContaining('Tiang '), findsNWidgets(6));
    });

    testWidgets('offline tanpa cache: kartu galat dengan coba lagi', (
      tester,
    ) async {
      await _pump(
        tester,
        _daftar(
          FakeWorkOrderSource(
            error: 'Tidak bisa menghubungi Laravel.',
            offline: true,
          ),
        ),
      );
      expect(find.text('Tidak bisa menghubungi Laravel.'), findsOneWidget);
      expect(find.text('Coba lagi'), findsOneWidget);
    });

    testWidgets('sesi tidak berlaku: kembali ke Login', (tester) async {
      await _pump(
        tester,
        _daftar(
          FakeWorkOrderSource(
            error: 'Sesi berakhir. Silakan login ulang.',
            sessionInvalid: true,
          ),
        ),
      );
      expect(find.byType(LoginScreen), findsOneWidget);
    });

    testWidgets('kosong: cakupan aktif tanpa WO', (tester) async {
      await _pump(
        tester,
        DaftarWoScreen(
          source: FakeWorkOrderSource(active: [], history: []),
          subtitle: 'Tim',
          scope: WoListScope.active,
        ),
      );
      expect(find.text('Belum ada pekerjaan aktif.'), findsOneWidget);
    });
  });

  testWidgets('detail dari cache memberi tahu offline', (tester) async {
    await _pump(
      tester,
      DetailWoScreen(
        item: sampleActive.first,
        source: FakeWorkOrderSource(
          cachedAt: DateTime.utc(2026, 10, 24, 1, 15),
        ),
      ),
    );
    expect(
      find.textContaining(
        'Offline · detail tersimpan di HP, diunduh 24 Okt · 08:15 WIB',
      ),
      findsOneWidget,
    );
  });

  testWidgets('WorkOrderLiveScreen membuka modul Daftar WO yang sama', (
    tester,
  ) async {
    final source = FakeWorkOrderSource();
    await _pump(
      tester,
      WorkOrderLiveScreen(session: fakeSession(), source: source),
    );
    expect(find.byType(DaftarWoScreen), findsOneWidget);
    expect(find.text('Shift A · Sabtu, 24 Okt'), findsOneWidget);
    await tester.tap(find.text('Tiang JP-045'));
    await tester.pumpAndSettle();
    expect(find.byType(DetailWoScreen), findsOneWidget);
  });
}
