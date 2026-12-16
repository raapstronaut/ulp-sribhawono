import 'dart:convert';

import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:mobile/core/api/api_client.dart';
import 'package:mobile/core/storage/outbox_repository.dart';
import 'package:mobile/core/sync/submission_reconciliation.dart';
import 'package:mobile/features/reports/data/vegetation_report.dart';

const _id = '01a27ac1-813d-7010-af48-6489192501ae';
const _createKey = 'gg-1';
const _recoveryKey = 'gg-1-pulih';
const _correctionKey = 'gg-1-koreksi';

OutboxEntry _entry(String kind, String key, String path) => OutboxEntry(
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

Map<String, dynamic> _incident({
  String? clientKey = _createKey,
  Map<String, dynamic> extra = const {},
}) => {
  'id': _id,
  'code': 'GGI-20261028-0001',
  'recovery_status': 'PULIH',
  'validation_status': 'MENUNGGU',
  'client_request_id': clientKey,
  ...extra,
};

Future<Map<String, dynamic>?> _lookup(
  OutboxEntry entry,
  Map<String, dynamic> data,
) {
  final api = ApiClient(
    baseUrl: 'https://x.test/api/v1/mobile',
    client: MockClient(
      (_) async => http.Response(
        jsonEncode({
          'data': data,
          'meta': {'server_time': '2026-12-16T00:00:00Z'},
        }),
        200,
        headers: {'content-type': 'application/json'},
      ),
    ),
  );
  return SubmissionReconciliation(api).lookup(entry, 'tok');
}

void main() {
  group('B5 rekonsiliasi gangguan', () {
    final create = _entry('INCIDENT_CREATE', _createKey, 'incidents');
    final recovery = _entry(
      'INCIDENT_RECOVERY',
      _recoveryKey,
      'incidents/$_id/recovery',
    );
    final correction = _entry(
      'INCIDENT_CORRECTION',
      _correctionKey,
      'incidents/$_id/corrections',
    );

    test('CREATED: kunci laporan asal cocok', () async {
      final data = _incident(
        extra: {
          'submission_status': 'DITERIMA',
          'reconciled_client_request_id': _createKey,
          'matched_event_type': 'CREATED',
        },
      );
      expect(await _lookup(create, data), isNotNull);
    });

    test(
      'RECOVERY_UPDATED: kunci pemulihan, laporan asal tetap kunci lama',
      () async {
        final data = _incident(
          extra: {
            'submission_status': 'DITERIMA',
            'reconciled_client_request_id': _recoveryKey,
            'matched_event_type': 'RECOVERY_UPDATED',
            'matched_event': {
              'id': 'e1',
              'event_type': 'RECOVERY_UPDATED',
              'created_at': '2026-10-28T02:00:00+00:00',
            },
          },
        );
        expect(await _lookup(recovery, data), isNotNull);
      },
    );

    test('CORRECTED diterima untuk kiriman koreksi', () async {
      final data = _incident(
        extra: {
          'submission_status': 'DITERIMA',
          'reconciled_client_request_id': _correctionKey,
          'matched_event_type': 'CORRECTED',
        },
      );
      expect(await _lookup(correction, data), isNotNull);
    });

    test('jenis peristiwa tidak cocok ditolak (pemulihan ≠ koreksi)', () async {
      final data = _incident(
        extra: {
          'submission_status': 'DITERIMA',
          'reconciled_client_request_id': _recoveryKey,
          'matched_event_type': 'CORRECTED',
        },
      );
      expect(await _lookup(recovery, data), isNull);
    });

    test('kunci yang direkonsiliasi berbeda ditolak', () async {
      final data = _incident(
        extra: {
          'submission_status': 'DITERIMA',
          'reconciled_client_request_id': 'kunci-lain',
          'matched_event_type': 'RECOVERY_UPDATED',
        },
      );
      expect(await _lookup(recovery, data), isNull);
    });

    test('submission_status selain DITERIMA ditolak', () async {
      final data = _incident(
        extra: {
          'submission_status': 'DISETUJUI',
          'reconciled_client_request_id': _createKey,
          'matched_event_type': 'CREATED',
        },
      );
      expect(await _lookup(create, data), isNull);
    });

    test('identitas laporan lain ditolak untuk pemulihan', () async {
      final data = _incident(
        extra: {
          'submission_status': 'DITERIMA',
          'reconciled_client_request_id': _recoveryKey,
          'matched_event_type': 'RECOVERY_UPDATED',
          'id': '01a27ac1-0000-7000-8000-00000000ffff',
        },
      );
      expect(await _lookup(recovery, data), isNull);
    });

    test('CREATE dengan kunci laporan berbeda ditolak', () async {
      final data = _incident(
        clientKey: 'bukan-ini',
        extra: {
          'submission_status': 'DITERIMA',
          'reconciled_client_request_id': _createKey,
          'matched_event_type': 'CREATED',
        },
      );
      expect(await _lookup(create, data), isNull);
    });

    test(
      'server lama: matched_event tanpa field baru tetap diterima',
      () async {
        final data = _incident(
          extra: {
            'matched_event': {'id': 'e1', 'event_type': 'PEMULIHAN'},
          },
        );
        expect(await _lookup(recovery, data), isNotNull);
      },
    );

    test('server lama: kunci pemulihan tanpa matched_event ditolak', () async {
      expect(await _lookup(recovery, _incident()), isNull);
    });

    test('kunci pemulihan tidak boleh dipakai sebagai kunci CREATE', () async {
      final data = _incident(
        extra: {
          'submission_status': 'DITERIMA',
          'reconciled_client_request_id': _recoveryKey,
          'matched_event_type': 'RECOVERY_UPDATED',
        },
      );
      expect(await _lookup(create, data), isNull);
    });
  });

  group('B2 validasi ID POHON', () {
    VegetationReport report({String id = '', bool required = false}) =>
        VegetationReport(
          conditionNote: 'Dahan dipangkas',
          distanceValue: '2,5',
          distanceUnit: 'M',
          idPohon: id,
          idPohonRequired: required,
        );

    test('target lokasi: kosong ditolak sebelum dibekukan di outbox', () {
      final errors = report(required: true).validate();
      expect(errors['vegetation_id_pohon'], contains('wajib'));
    });

    test('target lokasi: terisi sah dan dikirim', () {
      final r = report(id: ' PH-9 ', required: true);
      expect(r.validate(), isEmpty);
      expect(r.toPayload()['vegetation_id_pohon'], 'PH-9');
    });

    test('perilaku lama: opsional bila tidak diwajibkan', () {
      final r = report();
      expect(r.validate(), isEmpty);
      expect(r.toPayload().containsKey('vegetation_id_pohon'), isFalse);
    });
  });
}
