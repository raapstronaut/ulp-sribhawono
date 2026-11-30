import 'package:flutter/material.dart';
import 'package:flutter_secure_storage/flutter_secure_storage.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:mobile/app/app.dart';
import 'package:mobile/app/app_scope.dart';
import 'package:mobile/core/storage/outbox_store.dart';
import 'package:mobile/core/storage/session_store.dart';
import 'package:mobile/features/auth/data/field_auth.dart';
import 'package:mobile/features/auth/screens/login_screen.dart';
import 'package:mobile/features/auth/screens/posko_session_screen.dart';
import 'package:mobile/features/posko/home/beranda_screen.dart';
import 'package:mobile/features/role_home/team_home_screen.dart';
import 'package:mobile/features/work_orders/data/work_order_source.dart';

import '../../support/fake_posko_auth.dart';
import '../../support/fake_work_orders.dart';

Future<void> _pumpApp(
  WidgetTester tester, {
  required FieldAuth auth,
  required SessionStore sessions,
  OutboxStore outbox = const EmptyOutboxStore(),
  WorkOrderSource Function(FieldSession session)? workOrdersFor,
}) async {
  tester.view.devicePixelRatio = 1;
  tester.view.physicalSize = const Size(360, 800);
  addTearDown(tester.view.reset);
  await tester.pumpWidget(
    UlpSribhawonoApp(
      services: AppServices(
        auth: auth,
        sessions: sessions,
        outbox: outbox,
        workOrdersFor: workOrdersFor ?? (_) => FakeWorkOrderSource(),
      ),
    ),
  );
  await tester.pumpAndSettle();
}

Future<MemorySessionStore> _storeWith(FieldSession session) async {
  final store = MemorySessionStore();
  await store.save(session.toJson());
  return store;
}

Future<void> _login(WidgetTester tester, String username) async {
  await tester.enterText(find.byType(TextFormField).at(0), username);
  await tester.enterText(find.byType(TextFormField).at(1), 'kata-sandi-uji');
  await tester.tap(find.text('Masuk'));
  await tester.pumpAndSettle();
}

Future<void> _openAccountAndLogout(WidgetTester tester) async {
  await tester.tap(find.text('Profil'));
  await tester.pumpAndSettle();
  await tester.scrollUntilVisible(find.text('Logout dari server'), 200);
  await tester.tap(find.text('Logout dari server'));
  await tester.pumpAndSettle();
}

void main() {
  setUp(() => FlutterSecureStorage.setMockInitialValues({}));

  group('aplikasi dibuka ulang', () {
    testWidgets(
      'sesi tersimpan terenkripsi → langsung ke beranda tanpa login',
      (tester) async {
        final auth = FakePoskoAuth();
        // Pertama kali: login lewat layar Login dengan penyimpanan terenkripsi.
        await _pumpApp(tester, auth: auth, sessions: SecureSessionStore());
        await _login(tester, 'POSKO_UJI');
        expect(find.byType(BerandaScreen), findsOneWidget);

        // "Restart": pohon widget dan instance penyimpanan baru.
        await tester.pumpWidget(const SizedBox());
        await _pumpApp(tester, auth: auth, sessions: SecureSessionStore());

        expect(find.byType(LoginScreen), findsNothing);
        expect(find.byType(BerandaScreen), findsOneWidget);
        expect(auth.refreshCalls, 1);
      },
    );

    testWidgets('role dari sesi tersimpan menentukan beranda (ROW)', (
      tester,
    ) async {
      await _pumpApp(
        tester,
        auth: FakePoskoAuth(),
        sessions: await _storeWith(fakeSession(role: 'ROW')),
      );
      expect(find.byType(TeamHomeScreen), findsOneWidget);
    });

    testWidgets('tanpa sesi → layar Login', (tester) async {
      await _pumpApp(
        tester,
        auth: FakePoskoAuth(),
        sessions: MemorySessionStore(),
      );
      expect(find.byType(LoginScreen), findsOneWidget);
    });

    testWidgets('token tidak berlaku → Login dengan pesan, sesi dihapus', (
      tester,
    ) async {
      final store = await _storeWith(fakeSession());
      await _pumpApp(
        tester,
        auth: FakePoskoAuth(refreshFailure: FieldAuthFailure.invalidToken),
        sessions: store,
      );

      expect(find.byType(LoginScreen), findsOneWidget);
      expect(find.text('Sesi berakhir. Silakan login ulang.'), findsOneWidget);
      expect(await store.read(), isNull);
    });

    testWidgets(
      'akun nonaktif → Login dengan pesan server dan info laporan tertunda',
      (tester) async {
        final session = fakeSession();
        final outbox = MemoryOutboxStore({session.accountKey: 1});
        await _pumpApp(
          tester,
          auth: FakePoskoAuth(refreshFailure: FieldAuthFailure.accountDisabled),
          sessions: await _storeWith(session),
          outbox: outbox,
        );

        expect(find.byType(LoginScreen), findsOneWidget);
        expect(find.textContaining('sudah dinonaktifkan'), findsOneWidget);
        expect(
          find.textContaining('1 laporan tertunda tetap tersimpan'),
          findsOneWidget,
        );
        expect(outbox.pending[session.accountKey], 1);
      },
    );

    testWidgets('offline → beranda dengan akun tersimpan dan pemberitahuan', (
      tester,
    ) async {
      final store = await _storeWith(fakeSession());
      await _pumpApp(
        tester,
        auth: FakePoskoAuth(refreshFailure: FieldAuthFailure.network),
        sessions: store,
      );

      expect(find.byType(BerandaScreen), findsOneWidget);
      expect(
        find.textContaining('Offline: memakai akun tersimpan'),
        findsOneWidget,
      );
      expect(await store.read(), isNotNull);
    });
  });

  group('token tidak berlaku saat aplikasi dipakai', () {
    testWidgets('401 saat memuat Beranda → kembali ke Login, sesi dihapus', (
      tester,
    ) async {
      final store = await _storeWith(fakeSession());
      await _pumpApp(
        tester,
        auth: FakePoskoAuth(),
        sessions: store,
        workOrdersFor: (_) => FakeWorkOrderSource(
          error: 'Sesi berakhir. Silakan login ulang.',
          sessionInvalid: true,
        ),
      );

      expect(find.byType(BerandaScreen), findsNothing);
      expect(find.byType(LoginScreen), findsOneWidget);
      expect(find.text('Sesi berakhir. Silakan login ulang.'), findsOneWidget);
      expect(await store.read(), isNull);
    });
  });

  group('logout', () {
    testWidgets('ada laporan tertunda: konfirmasi, Batal tidak keluar', (
      tester,
    ) async {
      final session = fakeSession();
      final store = await _storeWith(session);
      final outbox = MemoryOutboxStore({session.accountKey: 2});
      await _pumpApp(
        tester,
        auth: FakePoskoAuth(),
        sessions: store,
        outbox: outbox,
      );

      await _openAccountAndLogout(tester);
      expect(find.text('Laporan belum terkirim'), findsOneWidget);
      expect(find.textContaining('Ada 2 laporan'), findsOneWidget);
      expect(
        find.descendant(
          of: find.byType(AlertDialog),
          matching: find.textContaining('tidak dihapus'),
        ),
        findsOneWidget,
      );

      await tester.tap(find.text('Batal'));
      await tester.pumpAndSettle();
      expect(find.byType(PoskoSessionScreen), findsOneWidget);
      expect(await store.read(), isNotNull);

      await tester.tap(find.text('Logout dari server'));
      await tester.pumpAndSettle();
      await tester.tap(find.text('Tetap logout'));
      await tester.pumpAndSettle();

      expect(find.byType(LoginScreen), findsOneWidget);
      expect(await store.read(), isNull);
      expect(outbox.pending[session.accountKey], 2);
    });

    testWidgets('offline: logout dibatalkan dengan pesan, sesi tetap', (
      tester,
    ) async {
      final store = await _storeWith(fakeSession());
      await _pumpApp(
        tester,
        auth: FakePoskoAuth(logoutFailure: FieldAuthFailure.network),
        sessions: store,
      );

      await _openAccountAndLogout(tester);

      expect(find.byType(PoskoSessionScreen), findsOneWidget);
      expect(find.textContaining('butuh koneksi internet'), findsOneWidget);
      expect(await store.read(), isNotNull);
    });
  });

  testWidgets('akun berikutnya tidak melihat data pekerjaan akun sebelumnya', (
    tester,
  ) async {
    final tokensUsed = <String>[];
    final store = MemorySessionStore();
    await _pumpApp(
      tester,
      auth: FakePoskoAuth(perUserToken: true),
      sessions: store,
      workOrdersFor: (session) {
        tokensUsed.add(session.token);
        // Tiap akun hanya punya WO miliknya sendiri.
        return session.token == 'token-POSKO_A'
            ? FakeWorkOrderSource()
            : FakeWorkOrderSource(active: [], history: []);
      },
    );

    await _login(tester, 'POSKO_A');
    expect(find.text('Tiang JP-045'), findsOneWidget);

    await _openAccountAndLogout(tester);
    expect(find.byType(LoginScreen), findsOneWidget);

    await _login(tester, 'POSKO_B');
    expect(find.byType(BerandaScreen), findsOneWidget);
    expect(find.text('Tiang JP-045'), findsNothing);
    expect(find.text('Belum ada tugas pada shift ini.'), findsOneWidget);
    expect(tokensUsed, ['token-POSKO_A', 'token-POSKO_B']);
    expect((await store.read())?['token'], 'token-POSKO_B');
  });
}
