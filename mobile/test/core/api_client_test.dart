import 'dart:async';
import 'dart:convert';

import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:mobile/core/api/api_client.dart';

void main() {
  const base = 'http://127.0.0.1:8000/api/v1/mobile/';

  test('menyusun alamat, header token, dan membaca JSON', () async {
    late http.Request sent;
    final api = ApiClient(
      baseUrl: base,
      client: MockClient((request) async {
        sent = request;
        return http.Response(
          jsonEncode({
            'data': {'ok': true},
          }),
          200,
        );
      }),
    );

    final response = await api.get(
      api.uri('work-feed', {'scope': 'active'}),
      token: 'fake-token',
    );

    expect(sent.url.toString(), '${base}work-feed?scope=active');
    expect(sent.headers['Accept'], 'application/json');
    expect(sent.headers['Authorization'], 'Bearer fake-token');
    expect(response.isSuccess, isTrue);
    expect(response.decodeJson(), {
      'data': {'ok': true},
    });
  });

  test('POST JSON mengirim Content-Type dan isi', () async {
    late http.Request sent;
    final api = ApiClient(
      baseUrl: base,
      client: MockClient((request) async {
        sent = request;
        return http.Response('{}', 201);
      }),
    );

    await api.postJson(api.uri('auth/login'), body: {'username': 'X'});

    expect(sent.method, 'POST');
    expect(sent.headers['Content-Type'], startsWith('application/json'));
    expect(jsonDecode(sent.body), {'username': 'X'});
    expect(sent.headers.containsKey('Authorization'), isFalse);
  });

  test('alamat server kosong atau salah ditolak sebelum mengirim', () {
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

  test('gagal jaringan dan timeout menjadi ApiException', () async {
    final offline = ApiClient(
      baseUrl: base,
      client: MockClient((_) async => throw http.ClientException('offline')),
    );
    await expectLater(
      offline.get(offline.uri('me')),
      throwsA(isA<ApiConnectionException>()),
    );

    final slow = ApiClient(
      baseUrl: base,
      timeout: const Duration(milliseconds: 10),
      client: MockClient((_) => Completer<http.Response>().future),
    );
    await expectLater(
      slow.get(slow.uri('me')),
      throwsA(isA<ApiTimeoutException>()),
    );
  });

  test('pesan server: galat per field didahulukan', () {
    expect(
      ApiResponse.serverMessage({
        'message': 'The given data was invalid.',
        'errors': {
          'username': ['Username atau kata sandi salah.'],
        },
      }),
      'Username atau kata sandi salah.',
    );
    expect(
      ApiResponse.serverMessage({'message': 'WO tidak ditemukan.'}),
      'WO tidak ditemukan.',
    );
    expect(ApiResponse.serverMessage({}), isNull);
  });
}
