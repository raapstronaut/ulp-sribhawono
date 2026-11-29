import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:mobile/app/role_shell.dart';
import 'package:mobile/screens/beranda_screen.dart';
import 'package:mobile/screens/daftar_wo_screen.dart';
import 'package:mobile/screens/detail_wo_screen.dart';
import 'package:mobile/theme/app_theme.dart';

import 'support/fake_posko_auth.dart';
import 'support/fake_work_orders.dart';

Future<void> pumpScreen(
  WidgetTester tester,
  Widget home, {
  Size size = const Size(360, 1600),
}) async {
  tester.view.devicePixelRatio = 1;
  tester.view.physicalSize = size;
  addTearDown(tester.view.reset);
  await tester.pumpWidget(MaterialApp(theme: AppTheme.light(), home: home));
  await tester.pumpAndSettle();
}

DaftarWoScreen daftar([FakeWorkOrderSource? source]) => DaftarWoScreen(
  source: source ?? FakeWorkOrderSource(),
  subtitle: 'Shift A · Sabtu, 24 Okt',
);

void main() {
  testWidgets('menampilkan WO aktif dan riwayat dengan jumlah per filter', (
    tester,
  ) async {
    await pumpScreen(tester, daftar());

    expect(find.text('Semua 6'), findsOneWidget);
    expect(find.text('Aktif 4'), findsOneWidget);
    expect(find.text('Selesai 2'), findsOneWidget);
    expect(find.textContaining('Tiang '), findsNWidgets(6));
  });

  testWidgets('filter menyaring daftar WO', (tester) async {
    await pumpScreen(tester, daftar());

    await tester.tap(find.text('Selesai 2'));
    await tester.pump();
    expect(find.textContaining('Tiang '), findsNWidgets(2));
    expect(find.text('Tiang JP-045'), findsNothing);

    await tester.tap(find.text('Aktif 4'));
    await tester.pump();
    expect(find.textContaining('Tiang '), findsNWidgets(4));
    expect(find.text('Tiang JP-045'), findsOneWidget);
  });

  testWidgets('menampilkan pesan bila tidak ada WO', (tester) async {
    await pumpScreen(
      tester,
      daftar(FakeWorkOrderSource(active: [], history: [])),
    );

    expect(find.text('Tidak ada WO pada filter ini.'), findsOneWidget);
    expect(find.text('Ajukan reschedule sisa WO'), findsNothing);
  });

  testWidgets('galat server tampil dengan tombol coba lagi', (tester) async {
    await pumpScreen(
      tester,
      daftar(FakeWorkOrderSource(error: 'Koneksi timeout. Coba muat ulang.')),
    );

    expect(find.text('Koneksi timeout. Coba muat ulang.'), findsOneWidget);
    expect(find.text('Coba lagi'), findsOneWidget);
  });

  testWidgets('kartu WO membuka detail WO tersebut', (tester) async {
    await pumpScreen(tester, daftar());

    await tester.tap(find.text('Tiang JP-052'));
    await tester.pumpAndSettle();

    expect(find.byType(DetailWoScreen), findsOneWidget);
    expect(find.text('WO-APKUK-20261024-0004'), findsOneWidget);
  });

  testWidgets('di shell POSKO: tab Work Order lalu tab Beranda kembali', (
    tester,
  ) async {
    await pumpScreen(
      tester,
      RoleShell(
        session: fakeSession(),
        auth: FakePoskoAuth(),
        source: FakeWorkOrderSource(),
      ),
    );

    await tester.tap(find.text('Work Order'));
    await tester.pumpAndSettle();
    expect(find.byType(DaftarWoScreen), findsOneWidget);
    expect(find.byType(BerandaScreen), findsNothing);
    // Sebagai tab utama: tanpa tombol kembali.
    expect(find.byTooltip('Kembali ke beranda'), findsNothing);

    await tester.tap(find.text('Beranda'));
    await tester.pumpAndSettle();
    expect(find.byType(DaftarWoScreen), findsNothing);
    expect(find.byType(BerandaScreen), findsOneWidget);
  });

  testWidgets('tidak overflow pada HP kecil', (tester) async {
    await pumpScreen(tester, daftar(), size: const Size(320, 568));

    expect(tester.takeException(), isNull);
  });
}
