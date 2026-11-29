import 'dart:async';
import 'dart:convert';

import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:mobile/core/api/api_client.dart';

const _base = 'http://127.0.0.1:8000/api/v1/mobile/';
const _token = 'rahasia-token-123';

http.Response _json(Object body, int status, {Map<String, String>? headers}) =>
    http.Response(
      jsonEncode(body),
      status,
      headers: {'content-type': 'application/json', ...?headers},
    );

ApiClient _client(
  MockClientHandler handler, {
  ApiLogger? logger,
  Duration timeout = const Duration(seconds: 5),
}) => ApiClient(
  baseUrl: _base,
  client: MockClient(handler),
  logger: logger,
  timeout: timeout,
);

/// Respons galat dari server palsu → [ApiHttpException] yang dilempar client.
Future<ApiHttpException> _errorFor(
  int status,
  Object body, {
  Map<String, String>? headers,
}) async {
  final api = _client((_) async => _json(body, status, headers: headers));
  try {
    await api.get('me', token: _token, parse: asJsonObject);
  } on ApiHttpException catch (e) {
    return e;
  }
  fail('Status $status seharusnya melempar ApiHttpException');
}

void main() {
  group('konfigurasi alamat', () {
    test(
      'menyusun URL dari base URL dan path, membuang garis miring ganda',
      () {
        final api = ApiClient(baseUrl: _base);
        expect(
          api.uri('/work-feed', {'scope': 'active'}).toString(),
          '${_base}work-feed?scope=active',
        );
      },
    );

    test('alamat kosong atau skema salah ditolak sebelum mengirim', () {
      expect(
        () => ApiClient(baseUrl: '').uri('me'),
        throwsA(
          isA<ApiConfigException>().having(
            (e) => e.problem,
            'problem',
            ApiConfigProblem.missingBaseUrl,
          ),
        ),
      );
      expect(
        () => ApiClient(baseUrl: 'ftp://server').uri('me'),
        throwsA(
          isA<ApiConfigException>().having(
            (e) => e.problem,
            'problem',
            ApiConfigProblem.invalidBaseUrl,
          ),
        ),
      );
    });
  });

  group('permintaan', () {
    test(
      'GET mengirim Accept dan Bearer token, mengembalikan data bertipe',
      () async {
        late http.BaseRequest sent;
        final api = _client((request) async {
          sent = request;
          return _json({
            'data': [
              {'code': 'WO-1'},
            ],
            'meta': {'page': 1, 'server_time': '2026-10-29T02:00:00+00:00'},
          }, 200);
        });

        final result = await api.get(
          'work-feed',
          token: _token,
          query: {'scope': 'active'},
          parse: asJsonList,
        );

        expect(sent.method, 'GET');
        expect(sent.url.queryParameters['scope'], 'active');
        expect(sent.headers['Accept'], 'application/json');
        expect(sent.headers['Authorization'], 'Bearer $_token');
        expect(result.data, hasLength(1));
        expect(result.meta['page'], 1);
        expect(result.serverTime, DateTime.utc(2026, 10, 29, 2));
        expect(result.idempotentReplay, isFalse);
      },
    );

    test('POST JSON tanpa token tidak mengirim Authorization', () async {
      late http.Request sent;
      final api = _client((request) async {
        sent = request;
        return _json({
          'data': {'token': 't'},
        }, 200);
      });

      final result = await api.post(
        'auth/login',
        json: {'username': 'POSKO_UJI', 'password': 'pw'},
        parse: asJsonObject,
      );

      expect(sent.method, 'POST');
      expect(sent.headers['Content-Type'], startsWith('application/json'));
      expect(sent.headers.containsKey('Authorization'), isFalse);
      expect(jsonDecode(sent.body), {
        'username': 'POSKO_UJI',
        'password': 'pw',
      });
      expect(result.data['token'], 't');
    });

    test('upload multipart: field array Laravel dan berkas foto', () async {
      late http.Request sent;
      final api = _client((request) async {
        sent = request;
        return _json({
          'data': {'report_id': 'r1'},
          'meta': {'idempotent_replay': true},
        }, 201);
      });

      final result = await api.upload(
        'work-orders/abc/reports',
        token: _token,
        fields: {
          'client_request_id': 'uuid-1',
          'report_type': 'PEMASANGAN_SELESAI',
          'installed_quantity': 3,
          'latitude': -5.21,
          'personnel_ids': ['p1', 'p2'],
          'notes': null,
        },
        files: [
          ApiUploadFile.bytes('photos_before[0]', [
            1,
            2,
            3,
          ], filename: 'sebelum.jpg'),
          ApiUploadFile.bytes('photos_after[0]', [
            4,
            5,
          ], filename: 'sesudah.jpg'),
        ],
        parse: asJsonObject,
      );

      expect(sent.headers['content-type'], startsWith('multipart/form-data'));
      expect(sent.headers['Authorization'], 'Bearer $_token');
      final body = latin1.decode(sent.bodyBytes);
      expect(body, contains('name="personnel_ids[0]"'));
      expect(body, contains('name="personnel_ids[1]"'));
      expect(body, contains('name="installed_quantity"\r\n\r\n3'));
      expect(body, isNot(contains('name="notes"')));
      expect(body, contains('name="photos_before[0]"; filename="sebelum.jpg"'));
      expect(body, contains('name="photos_after[0]"; filename="sesudah.jpg"'));
      expect(result.data['report_id'], 'r1');
      expect(result.idempotentReplay, isTrue);
    });

    test('encodeMultipartFields: bool, tanggal, dan array bersarang', () {
      expect(
        encodeMultipartFields({
          'aktif': true,
          'occurred_at': DateTime.utc(2026, 10, 29, 1, 30),
          'ids': ['a'],
          'kosong': null,
        }),
        {
          'aktif': '1',
          'occurred_at': '2026-10-29T01:30:00.000Z',
          'ids[0]': 'a',
        },
      );
    });
  });

  group('galat HTTP sesuai kontrak Laravel', () {
    test('401 → unauthorized, pesan Inggris Laravel diganti', () async {
      final e = await _errorFor(401, {'message': 'Unauthenticated.'});
      expect(e.kind, ApiErrorKind.unauthorized);
      expect(e.message, 'Sesi tidak valid. Silakan login ulang.');
      expect(e.isRetryable, isFalse);
    });

    test('403 biasa → forbidden dengan pesan server', () async {
      final e = await _errorFor(403, {
        'message': 'Hanya akun tim POSKO yang dapat memakai PASILA.',
      });
      expect(e.kind, ApiErrorKind.forbidden);
      expect(e.message, 'Hanya akun tim POSKO yang dapat memakai PASILA.');
    });

    test('403 + errors.auth → accountDisabled', () async {
      final e = await _errorFor(403, {
        'message': 'Akun tidak berhak memakai aplikasi lapangan atau sudah dinonaktifkan.',
        'errors': {
          'auth': [
            'Akun tidak berhak memakai aplikasi lapangan atau sudah dinonaktifkan.',
          ],
        },
      });
      expect(e.kind, ApiErrorKind.accountDisabled);
    });

    test('404 → notFound', () async {
      final e = await _errorFor(404, {'message': 'WO tidak ditemukan.'});
      expect(e.kind, ApiErrorKind.notFound);
      expect(e.message, 'WO tidak ditemukan.');
    });

    test('409 → conflict dengan errors.workflow', () async {
      const msg = 'WO berstatus Selesai; tindakan ini tidak dapat dilakukan.';
      final e = await _errorFor(409, {
        'message': msg,
        'errors': {
          'workflow': [msg],
        },
      });
      expect(e.kind, ApiErrorKind.conflict);
      expect(e.fieldErrors['workflow'], [msg]);
      expect(e.isRetryable, isFalse);
    });

    test('422 → validation, pesan field pertama tersedia', () async {
      final e = await _errorFor(422, {
        'message': 'The given data was invalid.',
        'errors': {
          'photos': [
            'Penyelesaian pekerjaan wajib menyertakan foto BEFORE dan AFTER.',
          ],
          'latitude': ['Latitude wajib diisi.'],
        },
      });
      expect(e.kind, ApiErrorKind.validation);
      expect(
        e.firstError,
        'Penyelesaian pekerjaan wajib menyertakan foto BEFORE dan AFTER.',
      );
      expect(e.fieldErrors['latitude'], ['Latitude wajib diisi.']);
    });

    test(
      '429 → tooManyRequests dengan Retry-After, boleh dicoba ulang',
      () async {
        final e = await _errorFor(
          429,
          {'message': 'Too Many Attempts.'},
          headers: {'retry-after': '30'},
        );
        expect(e.kind, ApiErrorKind.tooManyRequests);
        expect(e.retryAfter, const Duration(seconds: 30));
        expect(e.isRetryable, isTrue);
        expect(e.message, isNot('Too Many Attempts.'));
      },
    );

    test('5xx (termasuk isi HTML) → server, boleh dicoba ulang', () async {
      final api = _client((_) async => http.Response('<html>oops</html>', 503));
      await expectLater(
        api.get('me', parse: asJsonObject),
        throwsA(
          isA<ApiHttpException>()
              .having((e) => e.kind, 'kind', ApiErrorKind.server)
              .having((e) => e.statusCode, 'status', 503)
              .having((e) => e.isRetryable, 'retryable', isTrue),
        ),
      );
    });

    test('413 → payloadTooLarge walau isi kosong', () async {
      final api = _client((_) async => http.Response('', 413));
      await expectLater(
        api.get('me', parse: asJsonObject),
        throwsA(
          isA<ApiHttpException>().having(
            (e) => e.kind,
            'kind',
            ApiErrorKind.payloadTooLarge,
          ),
        ),
      );
    });
  });

  group('galat jaringan dan format', () {
    test(
      'ClientException → ApiConnectionException (boleh dicoba ulang)',
      () async {
        final api = _client((_) async => throw http.ClientException('offline'));
        await expectLater(
          api.get('me', parse: asJsonObject),
          throwsA(
            isA<ApiConnectionException>().having(
              (e) => e.isRetryable,
              'retryable',
              isTrue,
            ),
          ),
        );
      },
    );

    test('tidak membalas → ApiTimeoutException', () async {
      final api = _client(
        (_) => Completer<http.Response>().future,
        timeout: const Duration(milliseconds: 10),
      );
      await expectLater(
        api.get('me', parse: asJsonObject),
        throwsA(isA<ApiTimeoutException>()),
      );
    });

    test(
      '2xx bukan JSON atau data salah bentuk → ApiFormatException',
      () async {
        final html = _client((_) async => http.Response('<html></html>', 200));
        await expectLater(
          html.get('me', parse: asJsonObject),
          throwsA(isA<ApiFormatException>()),
        );

        final wrongShape = _client((_) async => _json({'data': 'teks'}, 200));
        await expectLater(
          wrongShape.get('me', parse: asJsonObject),
          throwsA(isA<ApiFormatException>()),
        );
      },
    );
  });

  group('keamanan log', () {
    test(
      'logger hanya mencatat metode, path, status; tanpa token & password',
      () async {
        final lines = <String>[];
        final api = _client(
          (_) async => _json({
            'data': {'token': _token},
          }, 200),
          logger: lines.add,
        );

        await api.post(
          'auth/login',
          token: _token,
          json: {'username': 'POSKO_UJI', 'password': 'Sandi-Rahasia-9'},
          parse: asJsonObject,
        );
        await api.get(
          'work-feed',
          token: _token,
          query: {'q': 'x'},
          parse: asJsonObject,
        );

        expect(lines, hasLength(2));
        expect(lines.first, startsWith('POST auth/login → 200'));
        expect(lines.last, startsWith('GET work-feed → 200'));
        for (final line in lines) {
          expect(line, isNot(contains(_token)));
          expect(line, isNot(contains('Sandi-Rahasia-9')));
          expect(line, isNot(contains('Bearer')));
        }
      },
    );

    test('pesan galat tidak membawa token maupun password', () async {
      final api = _client(
        (_) async => _json({'message': 'Unauthenticated.'}, 401),
      );
      try {
        await api.post(
          'auth/login',
          token: _token,
          json: {'password': 'Sandi-Rahasia-9'},
          parse: asJsonObject,
        );
        fail('seharusnya gagal');
      } on ApiHttpException catch (e) {
        expect(e.toString(), isNot(contains(_token)));
        expect(e.toString(), isNot(contains('Sandi-Rahasia-9')));
      }
    });
  });
}
