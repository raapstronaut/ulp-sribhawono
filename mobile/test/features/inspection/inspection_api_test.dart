import 'dart:convert';

import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:mobile/core/api/api_client.dart';
import 'package:mobile/features/inspection/inspection_api.dart';

const token = 'field-token-test';
const visitId = 'fba6842a-8e90-49cb-8dd4-3bc8e79c294f';
const feederId = 'de5e3d86-a6c2-437b-9216-a098e43712e2';
const personnelId = '1a16044e-e1e3-442d-b5ce-04523edc9b12';

http.Response ok(Object? data, {int status = 200}) => http.Response(
  jsonEncode({
    'data': data,
    'meta': {'server_time': '2026-12-10T10:00:00Z'},
  }),
  status,
  headers: {'content-type': 'application/json'},
);

void main() {
  test(
    'histori memakai GET inspections, token, dan paginasi backend',
    () async {
      final client = MockClient((request) async {
        expect(request.method, 'GET');
        expect(request.url.path, '/api/v1/mobile/inspections');
        expect(request.url.queryParameters, {'page': '2'});
        expect(request.headers['authorization'], 'Bearer $token');
        return ok([
          {
            'id': visitId,
            'code': 'INS-20261210-0001',
            'visited_at': '2026-12-10T17:00:00+07:00',
            'has_finding': true,
            'finding_count': 1,
          },
        ]);
      });
      final api = InspectionApi(
        api: ApiClient(
          client: client,
          baseUrl: 'https://field.test/api/v1/mobile',
        ),
        token: token,
      );

      final result = await api.history(page: 2);
      final visit = result.data.single as Map<String, dynamic>;
      expect(visit, containsPair('id', visitId));
      expect(visit, containsPair('finding_count', 1));
      client.close();
    },
  );

  test('submit mengirim request id, roster, banyak temuan, GPS, saran, dan foto multipart', () async {
    final client = MockClient((request) async {
      expect(request.method, 'POST');
      expect(request.url.path, '/api/v1/mobile/inspections');
      expect(request.headers['authorization'], 'Bearer $token');
      expect(
        request.headers['content-type'],
        startsWith('multipart/form-data;'),
      );
      final body = request.body;
      for (final field in [
        'client_request_id',
        visitId,
        'penyulang_id',
        feederId,
        'section_name',
        'Section 4',
        'visited_at',
        'latitude',
        'longitude',
        'gps_accuracy_m',
        'personnel_ids[0]',
        personnelId,
        'findings[0][finding_code]',
        'POHON_DEKAT_JTM',
        'findings[0][description]',
        'Dahan dekat konduktor',
        'findings[0][suggested_team_type]',
        'ROW',
        'findings[1][finding_code]',
        'ISOLATOR_RUSAK',
        'findings[1][description]',
        'Isolator retak terlihat',
        'findings[1][suggested_team_type]',
        'HARSUS',
        'findings[0][photos][0]',
        'findings[1][photos][0]',
        'image-proof',
      ]) {
        expect(body, contains(field), reason: 'multipart memuat $field');
      }
      return ok({
        'id': visitId,
        'code': 'INS-20261210-0001',
        'has_finding': true,
        'findings': [
          {
            'id': 'finding-1',
            'finding_code': 'POHON_DEKAT_JTM',
            'validation_status': 'MENUNGGU',
          },
          {
            'id': 'finding-2',
            'finding_code': 'ISOLATOR_RUSAK',
            'validation_status': 'MENUNGGU',
          },
        ],
      }, status: 201);
    });
    final api = InspectionApi(
      api: ApiClient(
        client: client,
        baseUrl: 'https://field.test/api/v1/mobile',
      ),
      token: token,
    );

    final result = await api.submit(
      fields: {
        'client_request_id': visitId,
        'penyulang_id': feederId,
        'section_name': 'Section 4',
        'visited_at': '2026-12-10T17:00:00+07:00',
        'summary': '',
        'latitude': -5.1,
        'longitude': 105.2,
        'gps_accuracy_m': 8.5,
        'personnel_ids': [personnelId],
        'findings[0][finding_code]': 'POHON_DEKAT_JTM',
        'findings[0][description]': 'Dahan dekat konduktor',
        'findings[0][latitude]': -5.1,
        'findings[0][longitude]': 105.2,
        'findings[0][suggested_team_type]': 'ROW',
        'findings[1][finding_code]': 'ISOLATOR_RUSAK',
        'findings[1][description]': 'Isolator retak terlihat',
        'findings[1][latitude]': -5.11,
        'findings[1][longitude]': 105.21,
        'findings[1][suggested_team_type]': 'HARSUS',
      },
      files: [
        ApiUploadFile.bytes(
          'findings[0][photos][0]',
          'image-proof'.codeUnits,
          filename: 'finding-0.jpg',
        ),
        ApiUploadFile.bytes(
          'findings[1][photos][0]',
          'image-proof'.codeUnits,
          filename: 'finding-1.jpg',
        ),
      ],
    );

    expect(result.data['id'], visitId);
    expect((result.data['findings'] as List).length, 2);
    expect(
      (result.data['findings'] as List).first['validation_status'],
      'MENUNGGU',
    );
    client.close();
  });

  for (final (status, expected) in [
    (401, ApiErrorKind.unauthorized),
    (403, ApiErrorKind.forbidden),
    (422, ApiErrorKind.validation),
  ]) {
    test('submit mempertahankan kategori error HTTP $status', () async {
      final client = MockClient(
        (_) async => http.Response(
          jsonEncode({
            'message': 'Request ditolak',
            'errors': {
              'summary': ['Catatan wajib'],
            },
          }),
          status,
          headers: {'content-type': 'application/json'},
        ),
      );
      final api = InspectionApi(
        api: ApiClient(
          client: client,
          baseUrl: 'https://field.test/api/v1/mobile',
        ),
        token: token,
      );
      await expectLater(
        api.submit(
          fields: const {'client_request_id': visitId},
          files: const [],
        ),
        throwsA(
          isA<ApiHttpException>().having((e) => e.kind, 'kind', expected),
        ),
      );
      client.close();
    });
  }
}
