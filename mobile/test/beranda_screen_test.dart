import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:mobile/screens/beranda_screen.dart';
import 'package:mobile/screens/detail_wo_screen.dart';
import 'package:mobile/screens/daftar_wo_screen.dart';
import 'package:mobile/theme/app_theme.dart';

import 'support/fake_posko_auth.dart';
import 'support/fake_work_orders.dart';

Future<void> pumpBeranda(
  WidgetTester tester, {
  FakeWorkOrderSource? source,
  Size size = const Size(360, 800),
}) async {
  tester.view.devicePixelRatio = 1;
  tester.view.physicalSize = size;
  addTearDown(tester.view.reset);
  await tester.pumpWidget(
    MaterialApp(
      theme: AppTheme.light(),
      home: BerandaScreen(
        session: fakeSession(),
        auth: FakePoskoAuth(),
        source: source ?? FakeWorkOrderSource(),
      ),
    ),
  );
  await tester.pumpAndSettle();
}

void main() {
  testWidgets('menampilkan shift, progres, dan tugas berikutnya dari server', (
    tester,
  ) async {
    await pumpBeranda(tester);

    expect(find.text('POSKO JABUNG'), findsOneWidget);
    expect(find.text('Shift A · Pagi'), findsOneWidget);
    expect(find.text('Sabtu, 24 Okt · 08:00–16:00'), findsOneWidget);
    expect(find.text('/ 6 selesai'), findsOneWidget);
    expect(find.text('Selesai 2'), findsOneWidget);
    expect(find.text('Dikerjakan 1'), findsOneWidget);
    expect(find.text('Belum 3'), findsOneWidget);
    expect(find.text('Tiang JP-045'), findsOneWidget);
    expect(find.text('4 sisa di shift ini'), findsOneWidget);
    // Antrean offline belum ada, jadi banner sinkron tidak tampil.
    expect(find.textContaining('menunggu sinkronisasi'), findsNothing);
  });

  testWidgets('tanpa WO aktif menampilkan pesan kosong', (tester) async {
    await pumpBeranda(
      tester,
      source: FakeWorkOrderSource(active: [], history: []),
    );

    expect(find.text('Belum ada tugas pada shift ini.'), findsOneWidget);
    expect(find.text('/ 0 selesai'), findsOneWidget);
  });

  testWidgets('galat server tampil dengan tombol coba lagi', (tester) async {
    await pumpBeranda(
      tester,
      source: FakeWorkOrderSource(
        error: 'Sesi berakhir. Logout lalu login kembali.',
      ),
    );

    expect(
      find.text('Sesi berakhir. Logout lalu login kembali.'),
      findsOneWidget,
    );
    expect(find.text('Coba lagi'), findsOneWidget);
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

  testWidgets(
    'tanpa shell: pintasan WO APKUK membuka Daftar WO dengan tombol kembali',
    (tester) async {
      await pumpBeranda(tester);

      await tester.ensureVisible(find.text('WO APKUK'));
      await tester.tap(find.text('WO APKUK'));
      await tester.pumpAndSettle();

      expect(find.byType(DaftarWoScreen), findsOneWidget);
      await tester.tap(find.byTooltip('Kembali ke beranda'));
      await tester.pumpAndSettle();
      expect(find.byType(DaftarWoScreen), findsNothing);
    },
  );

  testWidgets('menu yang belum dibuat memberi tahu belum tersedia', (
    tester,
  ) async {
    await pumpBeranda(tester);

    await tester.tap(find.byTooltip('Notifikasi'));
    await tester.pump();

    expect(find.text('Notifikasi belum tersedia'), findsOneWidget);
  });

  testWidgets('tidak overflow pada HP kecil', (tester) async {
    await pumpBeranda(tester, size: const Size(320, 568));

    expect(tester.takeException(), isNull);
  });
}
