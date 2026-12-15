import 'dart:convert';

import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:mobile/core/api/api_client.dart';
import 'package:mobile/features/reports/data/vegetation_report.dart';
import 'package:mobile/features/vegetation/vegetation_observations.dart';

VegetationReport _report({
  String note = 'Dahan dipangkas',
  String value = '2,5',
  String? unit = 'M',
  String id = '',
}) => VegetationReport(
  conditionNote: note,
  distanceValue: value,
  distanceUnit: unit,
  idPohon: id,
);

void main() {
  group('kontrak vegetasi laporan ROW (WP-05)', () {
    test('payload memuat kontrak 1, nilai mentah, tanpa ID POHON kosong', () {
      final payload = _report().toPayload();
      expect(payload, {
        'vegetation_contract': 1,
        'vegetation_condition_note': 'Dahan dipangkas',
        'vegetation_distance_value': '2,5',
        'vegetation_distance_unit': 'M',
      });
    });

    test('ID POHON dikirim hanya bila diisi', () {
      expect(
        _report(id: ' PH-001 ').toPayload()['vegetation_id_pohon'],
        'PH-001',
      );
    });

    test('jarak: koma atau titik, maksimal 3 desimal, positif', () {
      for (final ok in ['2', '2,5', '2.5', '0,001', '120.250']) {
        expect(_report(value: ok).validate(), isEmpty, reason: ok);
      }
      for (final bad in ['', '0', '0,0', '-1', '2,5555', 'abc', '2,', ',5']) {
        expect(
          _report(value: bad).validate().keys,
          contains('vegetation_distance_value'),
          reason: bad,
        );
      }
    });

    test('satuan wajib M atau CM; jarak mentah tidak diubah', () {
      expect(
        _report(unit: null).validate().keys,
        contains('vegetation_distance_unit'),
      );
      expect(
        _report(unit: 'KM').validate().keys,
        contains('vegetation_distance_unit'),
      );
      expect(_report(unit: 'CM').validate(), isEmpty);
      expect(
        _report(
          value: ' 30 ',
          unit: 'CM',
        ).toPayload()['vegetation_distance_value'],
        '30',
      );
    });

    test('kondisi wajib dan dibatasi 2000 karakter', () {
      expect(
        _report(note: '  ').validate().keys,
        contains('vegetation_condition_note'),
      );
      expect(
        _report(note: 'x' * 2001).validate().keys,
        contains('vegetation_condition_note'),
      );
    });

    test('503 skema vegetasi punya pesan yang tidak membuang kiriman', () {
      expect(
        VegetationReport.serverMessage('VEGETATION_SCHEMA_UNAVAILABLE'),
        contains('tetap tersimpan'),
      );
    });
  });

  group('riwayat observasi vegetasi', () {
    Map<String, dynamic> row(String state) => {
      'id': 'o-$state',
      'id_pohon': 'PH-001',
      'source': 'ROW_LAPORAN',
      'observed_at': '2026-12-10T02:00:00+07:00',
      'action_type': 'PANGKAS',
      'condition_note': 'Dahan dipangkas',
      'distance_value': '2.500',
      'distance_unit': 'M',
      'work_order_code': 'WO-ROW-1',
      'validation_state': state,
      'validation_label': state,
    };

    test('hanya TERVALIDASI yang menjadi kondisi acuan', () {
      final valid = VegetationObservation.tryParse(row('TERVALIDASI'))!;
      final waiting = VegetationObservation.tryParse(row('BELUM_TERVALIDASI'))!;
      final bad = VegetationObservation.tryParse(row('TIDAK_SAH'))!;
      final replaced = VegetationObservation.tryParse(row('DIGANTI'))!;
      expect(valid.isReference, isTrue);
      expect(waiting.isReference, isFalse);
      expect(bad.isReference, isFalse);
      expect(replaced.isReference, isFalse);
      expect(valid.distanceText, '2.500 M');
      expect(valid.sourceLabel, 'Laporan ROW');
    });

    test(
      'status baru yang belum dikenal bukan acuan dan tetap ditampilkan',
      () {
        final o = VegetationObservation.tryParse(row('STATUS_BARU'))!;
        expect(o.isReference, isFalse);
        expect(o.validationText, 'STATUS_BARU');
      },
    );

    test('API: path ber-encode, meta.available dan catatan dibaca', () async {
      late Uri url;
      final api = VegetationApi(
        api: ApiClient(
          baseUrl: 'https://x.test/api/v1/mobile',
          client: MockClient((r) async {
            url = r.url;
            return http.Response(
              jsonEncode({
                'data': [
                  row('TERVALIDASI'),
                  {'bukan': 'baris sah'},
                ],
                'meta': {
                  'available': true,
                  'note':
                      'Kondisi aktual tercatat, bukan penilaian risiko PLN.',
                },
              }),
              200,
              headers: {'content-type': 'application/json'},
            );
          }),
        ),
        token: 't',
      );
      final page = await api.observations('PH 001');
      expect(url.path, endsWith('/vegetation/PH%20001/observations'));
      expect(page.items, hasLength(1));
      expect(page.available, isTrue);
      expect(page.note, contains('bukan penilaian risiko'));
    });

    test('server belum bermigrasi: available=false', () async {
      final api = VegetationApi(
        api: ApiClient(
          baseUrl: 'https://x.test/api/v1/mobile',
          client: MockClient(
            (_) async => http.Response(
              jsonEncode({
                'data': [],
                'meta': {'available': false},
              }),
              200,
              headers: {'content-type': 'application/json'},
            ),
          ),
        ),
        token: 't',
      );
      expect((await api.observations('X')).available, isFalse);
    });
  });
}
