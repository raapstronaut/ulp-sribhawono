import 'dart:convert';

import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:mobile/core/api/api_client.dart';
import 'package:mobile/core/storage/outbox_repository.dart';
import 'package:mobile/core/sync/submission_reconciliation.dart';

const _key = '65b2f00a-2a6e-4f40-8b13-5d5c0df16ab2';
const _wo = 'wo-123';
const _session = 'session-123';

OutboxEntry _entry({
  required String kind,
  required String path,
  String key = _key,
}) => OutboxEntry(
  id: 1,
  clientRequestId: key,
  kind: kind,
  path: path,
  payload: {},
  formVersion: 1,
  state: OutboxState.actionRequired,
  attempts: 1,
  createdAt: DateTime.utc(2026),
  media: const [],
  uncertain: true,
);

http.Response _response(Map<String, dynamic> data) => http.Response(
  jsonEncode({
    'data': data,
    'meta': {'server_time': '2026-12-11T00:00:00Z'},
  }),
  200,
  headers: {'content-type': 'application/json'},
);

void main() {
  test(
    'WO reconciliation uses encoded key and validates target identity',
    () async {
      late http.Request request;
      final api = ApiClient(
        baseUrl: 'https://field.test/api/v1/mobile',
        client: MockClient((r) async {
          request = r;
          return _response({
            'client_request_id': _key,
            'submission_status': 'DITERIMA',
            'report_id': 'report-1',
            'report_type': 'P0',
            'verification_status': 'MENUNGGU_VERIFIKASI',
            'received_at': '2026-12-11T00:00:00Z',
            'photo_counts': {'before': 0, 'after': 0, 'total': 0},
            'work_order': {
              'id': _wo,
              'code': 'P0-1',
              'status': 'MENUNGGU_VERIFIKASI',
              'status_label': 'Menunggu verifikasi',
            },
          });
        }),
      );
      final result = await SubmissionReconciliation(api).lookup(
        _entry(kind: 'WO_REPORT', path: 'work-orders/$_wo/reports'),
        'token',
      );
      expect(result?['report_id'], 'report-1');
      expect(request.method, 'GET');
      expect(request.body, isEmpty);
      expect(
        request.url.toString(),
        contains('/work-orders/$_wo/reports/by-client-request-id/$_key'),
      );
      expect(request.headers['authorization'], 'Bearer token');
      api.close();
    },
  );

  test(
    'PASILA accepts empty and multiple follow_ups; wrong session is rejected',
    () async {
      var payload = <String, dynamic>{
        'client_request_id': _key,
        'submission_status': 'DITERIMA',
        'finding_id': 'finding-1',
        'sequence': 3,
        'finding_code': 'KODE',
        'occurred_at': '2026-12-11T00:00:00Z',
        'received_at': '2026-12-11T00:00:01Z',
        'photo_count': 0,
        'status': 'TERCATAT',
        'status_label': 'Tercatat',
        'pasila_session': {'id': _session, 'code': 'PSL-1', 'status': 'DIBUKA'},
        'follow_ups': <Object?>[],
      };
      final client = MockClient((_) async => _response(payload));
      final api = ApiClient(
        baseUrl: 'https://field.test/api/v1/mobile',
        client: client,
      );
      final entry = _entry(
        kind: 'PASILA_FINDING',
        path: 'pasila/$_session/findings',
      );
      expect(await SubmissionReconciliation(api).lookup(entry, 't'), isNotNull);
      payload = {
        ...payload,
        'follow_ups': [
          {'p0_id': 'p0-a'},
          {'p0_id': 'p0-b'},
        ],
      };
      expect(await SubmissionReconciliation(api).lookup(entry, 't'), isNotNull);
      payload = {
        ...payload,
        'pasila_session': {'id': 'other', 'code': 'PSL-X'},
      };
      expect(await SubmissionReconciliation(api).lookup(entry, 't'), isNull);
      api.close();
    },
  );

  test(
    'INSPEKSI mismatched key cannot acknowledge the local request',
    () async {
      final api = ApiClient(
        baseUrl: 'https://field.test/api/v1/mobile',
        client: MockClient(
          (_) async => _response({
            'client_request_id': 'another-key',
            'submission_status': 'DITERIMA',
            'id': 'visit-1',
            'code': 'INS-1',
            'visited_at': '2026-12-11T00:00:00Z',
            'findings': [],
          }),
        ),
      );
      final result = await SubmissionReconciliation(api)
          .lookup(_entry(kind: 'INSPECTION', path: 'inspections'), 'token');
      expect(result, isNull);
      api.close();
    },
  );

  test('encoded key path segment escapes slash characters', () async {
    late http.Request request;
    final api = ApiClient(
      baseUrl: 'https://field.test/api/v1/mobile',
      client: MockClient((r) async {
        request = r;
        return _response({});
      }),
    );
    final oddKey = 'abc/def';
    await SubmissionReconciliation(
      api,
    ).lookup(_entry(kind: 'INSPECTION', path: 'inspections', key: oddKey), 't');
    expect(request.url.toString(), contains('abc%2Fdef'));
    api.close();
  });
}
