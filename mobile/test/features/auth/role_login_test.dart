import 'dart:async';
import 'dart:convert';

import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:mobile/app/app.dart';
import 'package:mobile/app/app_scope.dart';
import 'package:mobile/core/storage/session_store.dart';
import 'package:mobile/features/auth/data/field_auth.dart';
import 'package:mobile/features/auth/screens/login_screen.dart';
import 'package:mobile/features/auth/screens/posko_session_screen.dart';
import 'package:mobile/features/posko/home/beranda_screen.dart';
import 'package:mobile/features/role_home/role_home_pending_screen.dart';

import '../../support/fake_posko_auth.dart';
import '../../support/fake_work_orders.dart';

/// Aplikasi lengkap dengan [auth] terpasang lewat AppScope.
Future<MemorySessionStore> _pumpApp(WidgetTester tester, FieldAuth auth) async {
  tester.view.devicePixelRatio = 1;
  tester.view.physicalSize = const Size(360, 800);
  addTearDown(tester.view.reset);
  final sessions = MemorySessionStore();
  await tester.pumpWidget(
    UlpSribhawonoApp(
      services: AppServices(
        auth: auth,
        sessions: sessions,
        workOrdersFor: (_) => FakeWorkOrderSource(),
      ),
    ),
  );
  await tester.pumpAndSettle(); // tunggu pemulihan sesi selesai
  return sessions;
}

Future<void> _login(
  WidgetTester tester, {
  String username = 'TIM_UJI',
  String password = 'kata-sandi-uji',
  bool settle = true,
}) async {
  await tester.enterText(find.byType(TextFormField).at(0), username);
  await tester.enterText(find.byType(TextFormField).at(1), password);
  await tester.tap(find.text('Masuk'));
  if (settle) await tester.pumpAndSettle();
}

http.Response _json(Object body, int status) => http.Response(
  jsonEncode(body),
  status,
  headers: {'content-type': 'application/json'},
);

/// Auth HTTP sungguhan di atas server palsu.
HttpFieldAuth _httpAuth(
  Future<http.Response> Function(String endpoint) respond,
) => HttpFieldAuth(
  baseUrl: 'https://example.test/api/v1/mobile',
  client: MockClient(
    (request) => respond(request.url.path.split('/mobile/').last),
  ),
);

void main() {
  group('routing berdasarkan role dari server', () {
    testWidgets('POSKO → Beranda POSKO', (tester) async {
      final sessions = await _pumpApp(tester, FakePoskoAuth(role: 'POSKO'));
      await _login(tester);

      expect(find.byType(BerandaScreen), findsOneWidget);
      expect(find.byType(LoginScreen), findsNothing);
      expect((await sessions.read())?['account']['role'], 'POSKO');
    });

    for (final role in ['HARSUS', 'INSPEKSI', 'ROW']) {
      testWidgets('$role → beranda $role (belum tersedia, tanpa data palsu)', (
        tester,
      ) async {
        await _pumpApp(tester, FakePoskoAuth(role: role));
        await _login(tester);

        expect(find.byType(RoleHomePendingScreen), findsOneWidget);
        expect(find.byType(BerandaScreen), findsNothing);
        expect(find.text('TIM $role'), findsOneWidget);
        expect(find.text('Beranda Tim $role sedang disiapkan'), findsOneWidget);
        expect(find.text('Shift A · Pagi'), findsOneWidget);
      });
    }

    testWidgets('tab Akun ROW: identitas server tanpa roster POSKO', (
      tester,
    ) async {
      await _pumpApp(tester, FakePoskoAuth(role: 'ROW'));
      await _login(tester);

      await tester.tap(find.text('Akun'));
      await tester.pumpAndSettle();

      expect(find.byType(PoskoSessionScreen), findsOneWidget);
      expect(find.text('Role: ROW'), findsOneWidget);
      expect(find.text('Tim: Tim ROW ULP'), findsOneWidget);
      expect(find.text('Daftar pasangan dari server'), findsNothing);
      expect(find.text('Lihat WO asli dari Laravel'), findsNothing);
    });
  });

  group('ADMIN dan akun nonaktif', () {
    testWidgets('ADMIN ditolak server (422) tetap di layar Login', (
      tester,
    ) async {
      const msg = 'Akun ini tidak aktif atau bukan akun tim lapangan.';
      await _pumpApp(
        tester,
        _httpAuth(
          (_) async => _json({
            'message': msg,
            'errors': {
              'username': [msg],
            },
          }, 422),
        ),
      );
      await _login(tester, username: 'ADMIN');

      expect(find.text(msg), findsOneWidget);
      expect(find.byType(LoginScreen), findsOneWidget);
    });

    testWidgets('akun ADMIN yang lolos server tetap ditolak aplikasi', (
      tester,
    ) async {
      var logoutCalled = false;
      await _pumpApp(
        tester,
        _httpAuth((endpoint) async {
          if (endpoint == 'auth/logout') {
            logoutCalled = true;
            return _json({
              'data': {'logged_out': true},
            }, 200);
          }
          return _json({
            'data': {
              'token': 'tok-admin',
              'account': {'id': 1, 'username': 'ADMIN', 'role': 'ADMIN'},
            },
          }, 200);
        }),
      );
      await _login(tester, username: 'ADMIN');

      expect(find.text(HttpFieldAuth.adminRejected), findsOneWidget);
      expect(find.byType(LoginScreen), findsOneWidget);
      expect(logoutCalled, isTrue);
    });

    testWidgets('akun dinonaktifkan (403 errors.auth) menampilkan pesan server', (
      tester,
    ) async {
      const msg =
          'Akun tidak berhak memakai aplikasi lapangan atau sudah dinonaktifkan.';
      await _pumpApp(
        tester,
        _httpAuth(
          (endpoint) async => switch (endpoint) {
            'auth/login' => _json({
              'data': {
                'token': 't',
                'account': {
                  'id': 3,
                  'role': 'INSPEKSI',
                  'team': {'id': 'team-i', 'role': 'INSPEKSI'},
                },
              },
            }, 200),
            'me' => _json({
              'message': msg,
              'errors': {
                'auth': [msg],
              },
            }, 403),
            _ => _json({
              'data': {'logged_out': true},
            }, 200),
          },
        ),
      );
      await _login(tester);

      expect(find.text(msg), findsOneWidget);
      expect(find.byType(LoginScreen), findsOneWidget);
    });
  });

  group('loading dan validasi', () {
    testWidgets(
      'saat menghubungkan: indikator tampil, isian dan tombol terkunci',
      (tester) async {
        final pending = Completer<void>();
        final auth = FakePoskoAuth(role: 'HARSUS', pending: pending);
        await _pumpApp(tester, auth);
        await _login(tester, settle: false);
        await tester.pump();

        expect(find.text('Menghubungkan...'), findsOneWidget);
        expect(find.byType(CircularProgressIndicator), findsOneWidget);
        final fields = tester.widgetList<TextField>(find.byType(TextField));
        expect(fields.every((f) => f.enabled == false), isTrue);
        final button = tester.widget<FilledButton>(find.byType(FilledButton));
        expect(button.onPressed, isNull);

        // Ketukan kedua tidak mengirim login ganda.
        await tester.tap(find.text('Menghubungkan...'), warnIfMissed: false);
        expect(auth.loginCalls, 1);

        pending.complete();
        await tester.pumpAndSettle();
        expect(find.byType(RoleHomePendingScreen), findsOneWidget);
      },
    );

    testWidgets('username berisi spasi saja ditolak tanpa memanggil server', (
      tester,
    ) async {
      final auth = FakePoskoAuth();
      await _pumpApp(tester, auth);
      await _login(tester, username: '   ');

      expect(find.text('Username tim wajib diisi'), findsOneWidget);
      expect(auth.loginCalls, 0);
    });
  });
}
