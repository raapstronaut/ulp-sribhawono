import 'dart:convert';

import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:mobile/features/auth/data/posko_auth.dart';

const _base = 'https://example.test/api/v1/mobile';

http.Response _json(Object body, int status) => http.Response(
  jsonEncode(body),
  status,
  headers: {'content-type': 'application/json'},
);

Map<String, dynamic> _account({String role = 'POSKO'}) => {
  'id': 7,
  'username': 'POSKO_UJI',
  'role': role,
  'team': {'id': 'team-1', 'posko_id': role == 'POSKO' ? 'posko-1' : null},
};

void main() {
  test(
    'login sukses: login → me → bootstrap, token tidak bocor ke sesi publik',
    () async {
      final paths = <String>[];
      final auth = HttpPoskoAuth(
        baseUrl: _base,
        client: MockClient((request) async {
          paths.add(
            '${request.method} ${request.url.path.split('/mobile/').last}',
          );
          return switch (request.url.path.split('/mobile/').last) {
            'auth/login' => _json({
              'data': {'token': 'tok-1', 'account': _account()},
            }, 200),
            'me' => _json({'data': _account()}, 200),
            'bootstrap' => _json({
              'data': {
                'team': {'id': 'team-1', 'name': 'Tim UJI'},
              },
            }, 200),
            _ => _json({}, 404),
          };
        }),
      );

      final session = await auth.login(' POSKO_UJI ', 'pw');

      expect(paths, ['POST auth/login', 'GET me', 'GET bootstrap']);
      expect(session.token, 'tok-1');
      expect(session.teamName, 'Tim UJI');
    },
  );

  test('kredensial salah (422 errors.username) tampil apa adanya', () async {
    final auth = HttpPoskoAuth(
      baseUrl: _base,
      client: MockClient(
        (_) async => _json({
          'message': 'Username atau kata sandi salah.',
          'errors': {
            'username': ['Username atau kata sandi salah.'],
          },
        }, 422),
      ),
    );

    await expectLater(
      auth.login('X', 'salah'),
      throwsA(
        isA<PoskoAuthError>().having(
          (e) => e.message,
          'message',
          'Username atau kata sandi salah.',
        ),
      ),
    );
  });

  test('akun bukan POSKO ditolak dan tokennya dicabut', () async {
    var revoked = false;
    final auth = HttpPoskoAuth(
      baseUrl: _base,
      client: MockClient((request) async {
        if (request.url.path.endsWith('auth/logout')) {
          revoked = request.headers['Authorization'] == 'Bearer tok-2';
          return _json({
            'data': {'logged_out': true},
          }, 200);
        }
        return _json({
          'data': {'token': 'tok-2', 'account': _account(role: 'ROW')},
        }, 200);
      }),
    );

    await expectLater(
      auth.login('ROW_1', 'pw'),
      throwsA(
        isA<PoskoAuthError>().having(
          (e) => e.message,
          'message',
          'Aplikasi uji ini khusus akun POSKO.',
        ),
      ),
    );
    expect(revoked, isTrue);
  });

  test(
    'server mati (5xx) dan tanpa jaringan diberi pesan yang jelas',
    () async {
      final down = HttpPoskoAuth(
        baseUrl: _base,
        client: MockClient((_) async => http.Response('Server Error', 500)),
      );
      await expectLater(
        down.login('X', 'pw'),
        throwsA(
          isA<PoskoAuthError>().having(
            (e) => e.message,
            'message',
            'Server sedang bermasalah. Coba lagi nanti.',
          ),
        ),
      );

      final offline = HttpPoskoAuth(
        baseUrl: _base,
        client: MockClient((_) async => throw http.ClientException('offline')),
      );
      await expectLater(
        offline.login('X', 'pw'),
        throwsA(
          isA<PoskoAuthError>().having(
            (e) => e.message,
            'message',
            startsWith('Koneksi Laravel gagal'),
          ),
        ),
      );
    },
  );

  test('alamat API belum diatur', () async {
    await expectLater(
      HttpPoskoAuth(baseUrl: '').login('X', 'pw'),
      throwsA(
        isA<PoskoAuthError>().having(
          (e) => e.message,
          'message',
          startsWith('Alamat API belum diatur'),
        ),
      ),
    );
  });
}
