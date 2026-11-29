import 'dart:convert';

import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:mobile/features/auth/data/field_auth.dart';

const _base = 'https://example.test/api/v1/mobile';

http.Response _json(Object body, int status) => http.Response(
  jsonEncode(body),
  status,
  headers: {'content-type': 'application/json'},
);

Map<String, dynamic> _account(String role, {int id = 7}) => {
  'id': id,
  'username': '${role}_UJI',
  'role': role,
  'team': role == 'ADMIN'
      ? null
      : {
          'id': 'team-$role',
          'role': role,
          'posko_id': role == 'POSKO' ? 'posko-1' : null,
        },
};

String _endpoint(http.BaseRequest r) => r.url.path.split('/mobile/').last;

/// Server palsu: login mengembalikan [loginRole], `me` mengembalikan [meRole].
HttpFieldAuth _server({
  required String loginRole,
  String? meRole,
  void Function(http.Request request)? onRequest,
}) => HttpFieldAuth(
  baseUrl: _base,
  client: MockClient((request) async {
    onRequest?.call(request);
    return switch (_endpoint(request)) {
      'auth/login' => _json({
        'data': {'token': 'tok-1', 'account': _account(loginRole)},
      }, 200),
      'me' => _json({'data': _account(meRole ?? loginRole)}, 200),
      'bootstrap' => _json({
        'data': {
          'team': {
            'id': 'team-${meRole ?? loginRole}',
            'name': 'Tim Uji',
            'role': meRole ?? loginRole,
          },
        },
      }, 200),
      'auth/logout' => _json({
        'data': {'logged_out': true},
      }, 200),
      _ => _json({'message': 'Tidak ada'}, 404),
    };
  }),
);

Matcher _authError(Object message) =>
    throwsA(isA<FieldAuthError>().having((e) => e.message, 'message', message));

void main() {
  for (final role in FieldRole.values) {
    test(
      'login ${role.apiValue}: role dari server, alur login → me → bootstrap',
      () async {
        final calls = <String>[];
        final auth = _server(
          loginRole: role.apiValue,
          onRequest: (r) => calls.add('${r.method} ${_endpoint(r)}'),
        );

        final session = await auth.login(' ${role.apiValue}_UJI ', 'pw');

        expect(calls, ['POST auth/login', 'GET me', 'GET bootstrap']);
        expect(session.role, role);
        expect(session.teamName, 'Tim Uji');
      },
    );
  }

  test(
    'body login tidak membawa role; hanya username, password, perangkat',
    () async {
      late Map<String, dynamic> body;
      final auth = _server(
        loginRole: 'ROW',
        onRequest: (r) {
          if (_endpoint(r) == 'auth/login') body = jsonDecode(r.body);
        },
      );
      await auth.login('ROW_UJI', 'pw');
      expect(
        body.keys,
        unorderedEquals(['username', 'password', 'device_name']),
      );
    },
  );

  test('ADMIN ditolak walau server mengizinkan, dan token dicabut', () async {
    var revoked = false;
    final auth = _server(
      loginRole: 'ADMIN',
      onRequest: (r) {
        if (_endpoint(r) == 'auth/logout') {
          revoked = r.headers['Authorization'] == 'Bearer tok-1';
        }
      },
    );
    await expectLater(
      auth.login('ADMIN', 'pw'),
      _authError(HttpFieldAuth.adminRejected),
    );
    expect(revoked, isTrue);
  });

  test('role tak dikenal ditolak', () async {
    await expectLater(
      _server(loginRole: 'SUPERVISOR').login('X', 'pw'),
      _authError(HttpFieldAuth.unknownRole),
    );
  });

  test('role di `me` berbeda dari login → identitas tidak cocok', () async {
    await expectLater(
      _server(loginRole: 'POSKO', meRole: 'ROW').login('X', 'pw'),
      _authError('Identitas akun tidak cocok dengan server.'),
    );
  });

  test('kredensial salah dan akun nonaktif: pesan 422 server tampil', () async {
    for (final msg in [
      'Username atau kata sandi salah.',
      'Akun ini tidak aktif atau bukan akun tim lapangan.',
    ]) {
      final auth = _authFor(422, {
        'message': msg,
        'errors': {
          'username': [msg],
        },
      });
      await expectLater(auth.login('X', 'pw'), _authError(msg));
    }
  });

  test('akun dinonaktifkan setelah login (403 errors.auth di me)', () async {
    const msg =
        'Akun tidak berhak memakai aplikasi lapangan atau sudah dinonaktifkan.';
    final auth = HttpFieldAuth(
      baseUrl: _base,
      client: MockClient((r) async {
        return switch (_endpoint(r)) {
          'auth/login' => _json({
            'data': {'token': 't', 'account': _account('HARSUS')},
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
        };
      }),
    );
    await expectLater(auth.login('X', 'pw'), _authError(msg));
  });

  test(
    'server mati (5xx) dan tanpa jaringan diberi pesan yang jelas',
    () async {
      await expectLater(
        _authFor(500, 'Server Error').login('X', 'pw'),
        _authError('Server sedang bermasalah. Coba lagi nanti.'),
      );
      final offline = HttpFieldAuth(
        baseUrl: _base,
        client: MockClient((_) async => throw http.ClientException('offline')),
      );
      await expectLater(
        offline.login('X', 'pw'),
        _authError(startsWith('Koneksi Laravel gagal')),
      );
    },
  );

  test('alamat API belum diatur', () async {
    await expectLater(
      HttpFieldAuth(baseUrl: '').login('X', 'pw'),
      _authError(startsWith('Alamat API belum diatur')),
    );
  });
}

HttpFieldAuth _authFor(int status, Object body) => HttpFieldAuth(
  baseUrl: _base,
  client: MockClient(
    (_) async =>
        body is String ? http.Response(body, status) : _json(body, status),
  ),
);
