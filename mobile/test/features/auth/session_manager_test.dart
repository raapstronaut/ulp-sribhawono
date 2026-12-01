import 'dart:convert';

import 'package:flutter_secure_storage/flutter_secure_storage.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:mobile/core/storage/outbox_store.dart';
import 'package:mobile/core/storage/session_store.dart';
import 'package:mobile/features/auth/data/field_auth.dart';
import 'package:mobile/features/auth/data/session_manager.dart';

import '../../support/fake_posko_auth.dart';

SessionManager _manager(
  FakePoskoAuth auth, {
  SessionStore? store,
  OutboxStore outbox = const EmptyOutboxStore(),
}) => SessionManager(
  auth: auth,
  store: store ?? MemorySessionStore(),
  outbox: outbox,
);

http.Response _json(Object body, int status) => http.Response(
  jsonEncode(body),
  status,
  headers: {'content-type': 'application/json'},
);

void main() {
  setUp(() => FlutterSecureStorage.setMockInitialValues({}));

  group('SecureSessionStore', () {
    test(
      'menyimpan dan membaca ulang sesi (bertahan antar instance)',
      () async {
        await SecureSessionStore().save(fakeSession().toJson());

        // Instance baru = aplikasi dibuka ulang.
        final restored = FieldSession.fromJson(
          await SecureSessionStore().read(),
        );
        expect(restored?.token, 'fake-token-never-used-on-network');
        expect(restored?.role, FieldRole.posko);
      },
    );

    test('data rusak dibuang, bukan membuat aplikasi macet', () async {
      FlutterSecureStorage.setMockInitialValues({
        SecureSessionStore.key: '{bukan json',
      });
      final store = SecureSessionStore();
      expect(await store.read(), isNull);
      expect(
        await const FlutterSecureStorage().read(key: SecureSessionStore.key),
        isNull,
      );
    });

    test('password tidak pernah tersimpan setelah login HTTP', () async {
      const password = 'Sandi-Rahasia-9';
      final auth = HttpFieldAuth(
        baseUrl: 'https://example.test/api/v1/mobile',
        client: MockClient((r) async {
          final account = {
            'id': 5,
            'username': 'ROW_UJI',
            'role': 'ROW',
            'team': {'id': 'team-row', 'role': 'ROW'},
          };
          return switch (r.url.path.split('/mobile/').last) {
            'auth/login' => _json({
              'data': {'token': 'tok-row', 'account': account},
            }, 200),
            'me' => _json({'data': account}, 200),
            _ => _json({
              'data': {
                'team': {'id': 'team-row', 'role': 'ROW', 'name': 'Tim ROW'},
              },
            }, 200),
          };
        }),
      );
      final session = await auth.login('ROW_UJI', password);
      await SessionManager(
        auth: auth,
        store: SecureSessionStore(),
      ).saveAfterLogin(session);

      final raw = await const FlutterSecureStorage().read(
        key: SecureSessionStore.key,
      );
      expect(raw, isNotNull);
      expect(raw, isNot(contains(password)));
      expect(raw, isNot(contains('password')));
      // Hanya token, data akun/bootstrap dari server, dan waktu unduh
      // bootstrap (untuk menandai data shift lama); tanpa kredensial.
      expect((jsonDecode(raw!) as Map).keys.toList(), [
        'token',
        'account',
        'bootstrap',
        'bootstrap_fetched_at',
      ]);
    });
  });

  group('restore saat aplikasi dibuka', () {
    test('tanpa sesi tersimpan â†’ NoSession', () async {
      expect(await _manager(FakePoskoAuth()).restore(), isA<NoSession>());
    });

    test('sesi sah â†’ dipulihkan dengan data terbaru dari server', () async {
      final store = MemorySessionStore();
      await store.save(fakeSession(role: 'HARSUS').toJson());
      final auth = FakePoskoAuth();

      final result = await _manager(auth, store: store).restore();

      expect(result, isA<SessionRestored>());
      final restored = (result as SessionRestored).session;
      expect(restored.role, FieldRole.harsus);
      expect(result.offline, isFalse);
      expect(auth.refreshCalls, 1);
      // Data terbaru ikut disimpan.
      expect((await store.read())?['bootstrap']['refreshed'], isTrue);
    });

    test(
      'offline â†’ tetap masuk dengan akun tersimpan, token tidak dihapus',
      () async {
        final store = MemorySessionStore();
        await store.save(fakeSession().toJson());

        final result = await _manager(
          FakePoskoAuth(refreshFailure: FieldAuthFailure.network),
          store: store,
        ).restore();

        expect(result, isA<SessionRestored>());
        expect((result as SessionRestored).offline, isTrue);
        expect(await store.read(), isNotNull);
      },
    );

    for (final (failure, message) in [
      (FieldAuthFailure.invalidToken, 'Sesi berakhir. Silakan login ulang.'),
      (
        FieldAuthFailure.accountDisabled,
        'Akun tidak berhak memakai aplikasi lapangan atau sudah dinonaktifkan.',
      ),
      (FieldAuthFailure.identityChanged, HttpFieldAuth.identityChanged),
    ]) {
      test('${failure.name} â†’ sesi dihapus, laporan offline tetap', () async {
        final store = MemorySessionStore();
        final session = fakeSession();
        await store.save(session.toJson());
        final outbox = MemoryOutboxStore({session.accountKey: 2});

        final result = await _manager(
          FakePoskoAuth(refreshFailure: failure),
          store: store,
          outbox: outbox,
        ).restore();

        expect(result, isA<SessionEnded>());
        final ended = result as SessionEnded;
        expect(ended.message, startsWith(message));
        expect(ended.message, contains('2 laporan tertunda tetap tersimpan'));
        expect(ended.pendingReports, 2);
        expect(await store.read(), isNull);
        expect(outbox.pending[session.accountKey], 2);
      });
    }

    test('sesi tersimpan tanpa role lapangan sah dibuang', () async {
      final store = MemorySessionStore();
      await store.save({
        'token': 't',
        'account': {'id': 1, 'role': 'ADMIN'},
        'bootstrap': {},
      });
      final auth = FakePoskoAuth();
      expect(await _manager(auth, store: store).restore(), isA<NoSession>());
      expect(auth.refreshCalls, 0);
      expect(await store.read(), isNull);
    });
  });

  group('logout', () {
    test('berhasil: sesi dihapus, laporan offline tidak disentuh', () async {
      final store = MemorySessionStore();
      final session = fakeSession();
      await store.save(session.toJson());
      final outbox = MemoryOutboxStore({session.accountKey: 3});

      final result = await _manager(
        FakePoskoAuth(),
        store: store,
        outbox: outbox,
      ).logout(session);

      expect(result, isA<LoggedOut>());
      expect((result as LoggedOut).pendingReports, 3);
      expect(await store.read(), isNull);
      expect(outbox.pending[session.accountKey], 3);
    });

    test('offline: logout dibatalkan dan sesi tetap', () async {
      final store = MemorySessionStore();
      final session = fakeSession();
      await store.save(session.toJson());

      final result = await _manager(
        FakePoskoAuth(logoutFailure: FieldAuthFailure.network),
        store: store,
      ).logout(session);

      expect(result, isA<LogoutFailed>());
      expect((result as LogoutFailed).message, contains('koneksi internet'));
      expect(await store.read(), isNotNull);
    });

    test('token sudah tidak berlaku: tetap dianggap keluar', () async {
      final store = MemorySessionStore();
      final session = fakeSession();
      await store.save(session.toJson());

      final result = await _manager(
        FakePoskoAuth(logoutFailure: FieldAuthFailure.invalidToken),
        store: store,
      ).logout(session);

      expect(result, isA<LoggedOut>());
      expect(await store.read(), isNull);
    });
  });

  group('HttpFieldAuth.refresh', () {
    final stored = fakeSession(role: 'INSPEKSI', token: 'tok-i', id: 9);

    HttpFieldAuth server(
      Future<http.Response> Function(String endpoint) respond, {
      List<String>? calls,
    }) => HttpFieldAuth(
      baseUrl: 'https://example.test/api/v1/mobile',
      client: MockClient((r) {
        final endpoint = r.url.path.split('/mobile/').last;
        calls?.add(endpoint);
        expect(r.headers['Authorization'], 'Bearer tok-i');
        return respond(endpoint);
      }),
    );

    test('akun dan tim sama â†’ sesi dengan bootstrap terbaru', () async {
      final calls = <String>[];
      final fresh = await server((endpoint) async {
        return endpoint == 'me'
            ? _json({'data': stored.account}, 200)
            : _json({
                'data': {
                  'team': {'id': 'team-INSPEKSI', 'name': 'Tim Baru'},
                },
              }, 200);
      }, calls: calls).refresh(stored);

      expect(calls, ['me', 'bootstrap']);
      expect(fresh.token, 'tok-i');
      expect(fresh.teamName, 'Tim Baru');
    });

    test('401 â†’ invalidToken', () async {
      await expectLater(
        server((_) async => _json({'message': 'Unauthenticated.'}, 401))
            .refresh(stored),
        throwsA(
          isA<FieldAuthError>().having(
            (e) => e.failure,
            'failure',
            FieldAuthFailure.invalidToken,
          ),
        ),
      );
    });

    test(
      'role/tim berubah di server â†’ identityChanged, token dicabut',
      () async {
        final calls = <String>[];
        await expectLater(
          server((endpoint) async {
            if (endpoint == 'auth/logout') {
              return _json({
                'data': {'logged_out': true},
              }, 200);
            }
            return _json({
              'data': {
                ...stored.account,
                'role': 'ROW',
                'team': {'id': 'team-ROW'},
              },
            }, 200);
          }, calls: calls).refresh(stored),
          throwsA(
            isA<FieldAuthError>().having(
              (e) => e.failure,
              'failure',
              FieldAuthFailure.identityChanged,
            ),
          ),
        );
        expect(calls, contains('auth/logout'));
      },
    );

    test('tanpa jaringan dan 5xx â†’ network (bukan akhir sesi)', () async {
      for (final respond in [
        (String _) async => throw http.ClientException('offline'),
        (String _) async => http.Response('Server Error', 503),
      ]) {
        await expectLater(
          server(respond).refresh(stored),
          throwsA(
            isA<FieldAuthError>().having(
              (e) => e.failure,
              'failure',
              FieldAuthFailure.network,
            ),
          ),
        );
      }
    });
  });

  group('outbox tidak bisa dibaca', () {
    test('akhir sesi dan logout tetap jalan; tidak ada yang dihapus', () async {
      final store = MemorySessionStore();
      final session = fakeSession();
      await store.save(session.toJson());
      final manager = _manager(
        FakePoskoAuth(refreshFailure: FieldAuthFailure.invalidToken),
        store: store,
        outbox: _BrokenOutbox(),
      );

      expect(await manager.pendingReports(session), isNull);
      final ended = await manager.restore();
      expect(ended, isA<SessionEnded>());
      expect(
        (ended as SessionEnded).message,
        'Sesi berakhir. Silakan login ulang.',
      );

      await store.save(session.toJson());
      final result = await _manager(
        FakePoskoAuth(),
        store: store,
        outbox: _BrokenOutbox(),
      ).logout(session);
      expect(result, isA<LoggedOut>());
      expect(await store.read(), isNull);
    });
  });
}

class _BrokenOutbox implements OutboxStore {
  @override
  Future<int> pendingCount(String accountKey) =>
      Future.error(StateError('database tidak bisa dibuka'));

  @override
  Future<OutboxCounts> counts(String accountKey) =>
      Future.error(StateError('database tidak bisa dibuka'));
}
