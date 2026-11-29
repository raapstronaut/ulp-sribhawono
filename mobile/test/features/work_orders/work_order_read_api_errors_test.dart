import 'dart:convert';

import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:mobile/features/work_orders/data/work_order_read_api.dart';

const _base = 'http://127.0.0.1:8000/api/v1/mobile';
const _id = '01a1960d-ed3d-7000-8000-000000000001';

WorkOrderReadApi _api(int status, Object body) => WorkOrderReadApi(
  baseUrl: _base,
  client: MockClient(
    (_) async => http.Response(
      body is String ? body : jsonEncode(body),
      status,
      headers: {'content-type': 'application/json'},
    ),
  ),
);

Matcher _errorWith(String message) => throwsA(
  isA<WorkOrderReadError>().having((e) => e.message, 'message', message),
);

void main() {
  test('feed membaca meta paginasi dari envelope', () async {
    final api = _api(200, {
      'data': [],
      'meta': {'page': 2, 'last_page': 3, 'total': 120},
    });
    final page = await api.feed('t', scope: 'history', page: 2);
    expect(page.items, isEmpty);
    expect(page.page, 2);
    expect(page.lastPage, 3);
    expect(page.total, 120);
  });

  test('404 dan 403 → data tidak tersedia untuk tim ini', () async {
    await expectLater(
      _api(404, {'message': 'WO tidak ditemukan.'}).detail('t', _id),
      _errorWith('Data tidak tersedia untuk akun POSKO ini.'),
    );
    await expectLater(
      _api(403, {'message': 'Dilarang.'}).feed('t', scope: 'active'),
      _errorWith('Data tidak tersedia untuk akun POSKO ini.'),
    );
  });

  test('403 akun dinonaktifkan memakai pesan server', () async {
    const msg =
        'Akun tidak berhak memakai aplikasi lapangan atau sudah dinonaktifkan.';
    await expectLater(
      _api(403, {
        'message': msg,
        'errors': {
          'auth': [msg],
        },
      }).feed('t', scope: 'active'),
      _errorWith(msg),
    );
  });

  test('5xx → server bermasalah; data bukan daftar → pesan khusus', () async {
    await expectLater(
      _api(502, 'Bad Gateway').feed('t', scope: 'active'),
      _errorWith('Server Laravel sedang mengalami masalah.'),
    );
    await expectLater(
      _api(200, {'data': {}}).feed('t', scope: 'active'),
      _errorWith('Daftar pekerjaan tidak tersedia.'),
    );
  });

  test('ID bukan UUID ditolak tanpa memanggil server', () async {
    var called = false;
    final api = WorkOrderReadApi(
      baseUrl: _base,
      client: MockClient((_) async {
        called = true;
        return http.Response('{}', 200);
      }),
    );
    await expectLater(
      api.detail('t', '1 OR 1=1'),
      _errorWith('ID pekerjaan tidak valid.'),
    );
    expect(called, isFalse);
  });
}
