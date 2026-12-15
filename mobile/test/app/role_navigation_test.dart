import 'dart:io';

import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:mobile/app/app.dart';
import 'package:mobile/app/app_scope.dart';
import 'package:mobile/app/role_menu.dart';
import 'package:mobile/app/role_shell.dart';
import 'package:mobile/core/media/photo_store.dart';
import 'package:mobile/core/storage/local_database.dart';
import 'package:mobile/core/storage/session_store.dart';
import 'package:mobile/core/theme/app_theme.dart';
import 'package:mobile/features/auth/data/field_auth.dart';
import 'package:mobile/features/auth/screens/posko_session_screen.dart';
import 'package:mobile/features/pasila/screens/pasila_screens.dart';
import 'package:mobile/features/posko/home/beranda_screen.dart';
import 'package:mobile/features/posko/home/p0_screen.dart';
import 'package:mobile/features/role_home/team_home_screen.dart';
import 'package:mobile/features/work_orders/screens/daftar_wo_screen.dart';
import 'package:mobile/shared/widgets/app_bottom_nav.dart';

import '../support/fake_posko_auth.dart';
import '../support/fake_work_orders.dart';

import 'package:sqflite_common_ffi/sqflite_ffi.dart';

/// Menu yang diminta (tabel kebutuhan), urut kiri ke kanan.
const _expectedMenus = {
  'POSKO': ['Beranda', 'Work Order', 'PASILA', 'P0', 'Gangguan', 'Profil'],
  'ROW': ['Beranda', 'Pekerjaan', 'Histori', 'Profil'],
  'HARSUS': ['Beranda', 'Pekerjaan', 'Histori', 'Profil'],
  'INSPEKSI': ['Beranda', 'Inspeksi', 'Histori temuan', 'Profil'],
};

Future<FakeWorkOrderSource> _pumpShell(
  WidgetTester tester,
  String role, {
  Size size = const Size(360, 800),
}) async {
  tester.view.devicePixelRatio = 1;
  tester.view.physicalSize = size;
  addTearDown(tester.view.reset);
  final source = FakeWorkOrderSource();
  final root = Directory.systemTemp.createTempSync('role_shell_');
  addTearDown(() => root.deleteSync(recursive: true));
  final local = LocalDatabase(
    dbFactory: databaseFactoryFfi,
    dbPath: '${root.path}${Platform.pathSeparator}test.db',
  );
  addTearDown(local.close);
  final services = AppServices(
    auth: FakePoskoAuth(role: role),
    sessions: MemorySessionStore(),
    workOrdersFor: (_) => source,
    local: local,
    photos: PhotoStore(rootDir: () async => root),
  );
  await tester.pumpWidget(
    MaterialApp(
      theme: AppTheme.light(),
      home: AppScope(
        services: services,
        child: RoleShell(
          session: fakeSession(role: role),
          auth: FakePoskoAuth(role: role),
          source: source,
        ),
      ),
    ),
  );
  await tester.pumpAndSettle();
  return source;
}

/// Label menu yang benar-benar tampil di navigasi bawah.
List<String> _navLabels(WidgetTester tester) => tester
    .widget<AppBottomNav>(find.byType(AppBottomNav))
    .items
    .map((item) => item.label)
    .toList();

Finder _navTab(String label) =>
    find.descendant(of: find.byType(AppBottomNav), matching: find.text(label));

Future<void> _tapTab(WidgetTester tester, String label) async {
  await tester.tap(_navTab(label));
  await tester.pumpAndSettle();
}

void main() {
  setUpAll(sqfliteFfiInit);

  group('menuFor (sumber hak menu)', () {
    for (final role in FieldRole.values) {
      test('${role.apiValue}: menu sesuai tabel', () {
        expect(
          menuFor(role).map((tab) => tab.label).toList(),
          _expectedMenus[role.apiValue],
        );
      });
    }

    test('PASILA dan P0 hanya untuk POSKO', () {
      for (final role in FieldRole.values) {
        final tabs = menuFor(role);
        final isPosko = role == FieldRole.posko;
        expect(tabs.contains(RoleTab.p0), isPosko, reason: role.apiValue);
        expect(tabs.contains(RoleTab.pasila), isPosko, reason: role.apiValue);
      }
    });

    test('INSPEKSI tidak punya satu pun tab Work Order', () {
      expect(menuFor(FieldRole.inspeksi).any((t) => t.usesWorkOrders), isFalse);
    });
  });

  group('navigasi bawah per role', () {
    for (final entry in _expectedMenus.entries) {
      testWidgets('${entry.key}: label menu tampil sesuai urutan', (
        tester,
      ) async {
        await _pumpShell(tester, entry.key);
        expect(_navLabels(tester), entry.value);
      });
    }

    testWidgets('POSKO 5 menu tidak meluber di HP 320 px', (tester) async {
      await _pumpShell(tester, 'POSKO', size: const Size(320, 568));
      expect(tester.takeException(), isNull);
    });

    testWidgets('menu mengikuti role dari server setelah login (INSPEKSI)', (
      tester,
    ) async {
      tester.view.devicePixelRatio = 1;
      tester.view.physicalSize = const Size(360, 800);
      addTearDown(tester.view.reset);
      await tester.pumpWidget(
        UlpSribhawonoApp(
          services: AppServices(
            auth: FakePoskoAuth(role: 'INSPEKSI'),
            sessions: MemorySessionStore(),
            workOrdersFor: (_) =>
                fail('INSPEKSI tidak boleh membuat repository WO'),
          ),
        ),
      );
      await tester.pumpAndSettle();
      await tester.enterText(find.byType(TextFormField).at(0), 'INSPEKSI_UJI');
      await tester.enterText(find.byType(TextFormField).at(1), 'sandi');
      await tester.tap(find.text('Masuk'));
      await tester.pumpAndSettle();

      expect(_navLabels(tester), _expectedMenus['INSPEKSI']);
    });
  });

  group('isolasi role', () {
    testWidgets('INSPEKSI: semua tab dibuka, API WO tidak pernah dipanggil', (
      tester,
    ) async {
      final source = await _pumpShell(tester, 'INSPEKSI');

      for (final label in _expectedMenus['INSPEKSI']!) {
        await _tapTab(tester, label);
      }

      expect(source.totalCalls, 0);
      expect(find.byType(DaftarWoScreen), findsNothing);
      expect(find.text('Work Order'), findsNothing);
      expect(find.text('Pekerjaan'), findsNothing);
    });

    for (final role in ['HARSUS', 'ROW']) {
      testWidgets('$role: tidak ada PASILA/P0 di menu maupun layar', (
        tester,
      ) async {
        await _pumpShell(tester, role);

        for (final label in _expectedMenus[role]!) {
          await _tapTab(tester, label);
          expect(find.text('P0'), findsNothing);
          expect(find.text('PASILA'), findsNothing);
          expect(find.textContaining('PASILA & P0'), findsNothing);
        }
      });
    }

    testWidgets('RoleShell.select menolak tab di luar menu role', (
      tester,
    ) async {
      await _pumpShell(tester, 'HARSUS');
      final shell = tester.state<RoleShellState>(find.byType(RoleShell));

      shell.select(RoleTab.p0);
      shell.select(RoleTab.workOrder);
      await tester.pumpAndSettle();

      expect(shell.currentTab, RoleTab.beranda);
    });
  });

  group('perpindahan tab', () {
    testWidgets('POSKO: Beranda lalu tiap tab menampilkan layarnya', (
      tester,
    ) async {
      await _pumpShell(tester, 'POSKO');
      expect(find.byType(BerandaScreen), findsOneWidget);

      await _tapTab(tester, 'Work Order');
      expect(find.byType(DaftarWoScreen), findsOneWidget);
      expect(find.text('Semua 6'), findsOneWidget);

      await _tapTab(tester, 'PASILA');
      expect(find.byType(PasilaScreen), findsOneWidget);

      await _tapTab(tester, 'P0');
      expect(find.byType(P0Screen), findsOneWidget);

      await _tapTab(tester, 'Profil');
      expect(find.byType(PoskoSessionScreen), findsOneWidget);
      expect(find.text('Daftar pasangan dari server'), findsOneWidget);
    });

    testWidgets(
      'POSKO: pintasan Beranda berpindah tab, bukan membuka halaman baru',
      (tester) async {
        await _pumpShell(tester, 'POSKO');

        await tester.tap(find.text('Aktif'));
        await tester.pumpAndSettle();
        expect(
          tester.state<RoleShellState>(find.byType(RoleShell)).currentTab,
          RoleTab.workOrder,
        );
        expect(find.byTooltip('Kembali ke beranda'), findsNothing);

        await _tapTab(tester, 'Beranda');
        // Kartu PASILA (ikon lokasi; ikon tab PASILA berbeda).
        await tester.ensureVisible(find.byIcon(Icons.location_on_outlined));
        await tester.tap(find.byIcon(Icons.location_on_outlined));
        await tester.pumpAndSettle();
        expect(
          tester.state<RoleShellState>(find.byType(RoleShell)).currentTab,
          RoleTab.pasila,
        );
        expect(find.byType(PasilaScreen), findsOneWidget);

        await _tapTab(tester, 'Beranda');
        await tester.ensureVisible(find.text('P0 selesai'));
        await tester.tap(find.text('P0 selesai'));
        await tester.pumpAndSettle();
        expect(
          tester.state<RoleShellState>(find.byType(RoleShell)).currentTab,
          RoleTab.p0,
        );
      },
    );

    testWidgets('tab baru dibangun saat dibuka dan keadaannya dipertahankan', (
      tester,
    ) async {
      final source = await _pumpShell(tester, 'POSKO');
      // Hanya Beranda yang memuat data saat aplikasi dibuka.
      expect(source.activeCalls, 1);

      await _tapTab(tester, 'Work Order');
      expect(source.activeCalls, 2);
      await tester.tap(find.text('Selesai 2'));
      await tester.pump();
      expect(find.textContaining('Tiang '), findsNWidgets(2));

      await _tapTab(tester, 'Beranda');
      await _tapTab(tester, 'Work Order');
      // Filter tetap, tanpa memuat ulang.
      expect(find.textContaining('Tiang '), findsNWidgets(2));
      expect(source.activeCalls, 2);
    });

    for (final role in ['ROW', 'HARSUS']) {
      testWidgets('$role: Pekerjaan = WO aktif, Histori = WO selesai', (
        tester,
      ) async {
        final source = await _pumpShell(tester, role);
        expect(find.byType(TeamHomeScreen), findsOneWidget);
        expect(find.text('4'), findsOneWidget); // pekerjaan aktif

        await tester.tap(find.text('Lihat pekerjaan'));
        await tester.pumpAndSettle();
        expect(find.textContaining('Tiang '), findsNWidgets(4));
        expect(find.text('Semua 6'), findsNothing); // tanpa pil filter

        final historyBefore = source.historyCalls;
        await _tapTab(tester, 'Histori');
        expect(find.textContaining('Tiang '), findsNWidgets(2));
        expect(find.text('Tiang JP-045'), findsNothing);
        expect(source.historyCalls, historyBefore + 1);
      });
    }

    testWidgets('INSPEKSI: tombol Buka Inspeksi pindah ke tab Inspeksi', (
      tester,
    ) async {
      await _pumpShell(tester, 'INSPEKSI');
      expect(find.text('Minimal 1 temuan nyata per hari'), findsOneWidget);

      await tester.tap(find.text('Buka Inspeksi'));
      await tester.pumpAndSettle();
      expect(find.text('Kunjungan inspeksi'), findsOneWidget);
      expect(find.text('Ambil GPS kunjungan'), findsOneWidget);
      // The submit button is below the initial viewport in the scrollable
      // form; scroll as a user would before asserting it is available.
      await tester.drag(find.byType(ListView), const Offset(0, -1000));
      await tester.pumpAndSettle();
      expect(find.text('Kirim kunjungan'), findsOneWidget);
    });
  });
}
