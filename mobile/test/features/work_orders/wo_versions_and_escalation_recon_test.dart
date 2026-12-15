import 'dart:convert';

import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:mobile/core/api/api_client.dart';
import 'package:mobile/core/storage/outbox_repository.dart';
import 'package:mobile/core/sync/submission_reconciliation.dart';
import 'package:mobile/features/work_orders/data/work_order_read_api.dart';
import 'package:mobile/features/work_orders/models/work_order.dart';

import '../../support/fake_work_orders.dart';

OutboxEntry _escalation(String key) => OutboxEntry(
  id: 1,
  clientRequestId: key,
  kind: 'WO_ESCALATION',
  path: 'work-orders/wo-1/escalations',
  payload: const {},
  formVersion: 1,
  state: OutboxState.actionRequired,
  attempts: 1,
  createdAt: DateTime.utc(2026, 12, 15),
  media: const [],
  uncertain: true,
);

http.Response _ok(Map<String, dynamic> data) => http.Response(
  jsonEncode({
    'data': data,
    'meta': {'server_time': '2026-12-15T02:00:00+00:00'},
  }),
  200,
  headers: {'content-type': 'application/json'},
);

void main() {
  group('versi laporan WO (WP-04)', () {
    test('koreksi TL: versi berlaku dan versi lama ditandai', () {
      final detail = LiveWorkOrderDetail.fromJson({
        'id': '00000000-0000-4000-8000-000000000003',
        'code': 'WO-APKUK-1',
        'status': 'SELESAI',
        'work_type': 'PEMASANGAN_APKUK',
        'team_type': 'POSKO',
        'target': {'label': 'JP-045'},
        'reports': [
          {
            'id': 'r1',
            'report_type': 'PEMASANGAN_SELESAI',
            'installed_quantity': 5,
            'occurred_at': '2026-12-15T01:00:00+00:00',
            'verification_status': 'TIDAK_PERLU',
            'report_revision': 1,
            'is_current': false,
            'is_correction': false,
          },
          {
            'id': 'r2',
            'report_type': 'PEMASANGAN_SELESAI',
            'installed_quantity': 3,
            'occurred_at': '2026-12-15T01:00:00+00:00',
            'verification_status': 'TIDAK_PERLU',
            'report_revision': 2,
            'is_current': true,
            'is_correction': true,
            'supersedes_report_id': 'r1',
            'correction_reason': 'Salah input jumlah',
          },
        ],
      });
      final item = WorkOrderItem.fromDetail(detail);
      final details = item.history.map((e) => e.detail).join('\n');
      expect(details, contains('Koreksi TL (versi 2): Salah input jumlah'));
      expect(details, contains('Versi berlaku'));
      expect(details, contains('Digantikan versi koreksi'));
    });

    test('server lama tanpa versi: tidak ada label versi', () {
      final detail = LiveWorkOrderDetail.fromJson({
        'id': '00000000-0000-4000-8000-000000000003',
        'code': 'WO-APKUK-1',
        'status': 'SELESAI',
        'work_type': 'PEMASANGAN_APKUK',
        'team_type': 'POSKO',
        'target': {'label': 'JP-045'},
        'reports': [
          {
            'id': 'r1',
            'report_type': 'PEMASANGAN_SELESAI',
            'occurred_at': '2026-12-15T01:00:00+00:00',
            'verification_status': 'TIDAK_PERLU',
          },
        ],
      });
      final details = WorkOrderItem.fromDetail(detail).history
          .map((e) => e.detail)
          .join('\n');
      expect(details, isNot(contains('Versi berlaku')));
      expect(details, isNot(contains('Digantikan')));
    });
  });

  group('rekonsiliasi limpahan', () {
    SubmissionReconciliation recon(http.Response Function(http.Request) h) =>
        SubmissionReconciliation(
          ApiClient(
            baseUrl: 'https://x.test/api/v1/mobile',
            client: MockClient((r) async => h(r)),
          ),
        );

    test(
      '200 DITERIMA: kunci pada path, kategori dan WO anak dibaca',
      () async {
        late Uri url;
        final result = await recon((r) {
          url = r.url;
          return _ok({
            'client_request_id': 'k-1',
            'submission_status': 'DITERIMA',
            'escalation_id': 'e1',
            'status': 'DISETUJUI',
            'escalation_kind': 'UTAMA',
            'target_team_type': 'ROW',
            'target_work_type': 'RABAS',
            'child_work_order_id': 'wo-child',
          });
        }).lookup(_escalation('k-1'), 'tok');
        expect(
          url.path,
          endsWith('/work-orders/wo-1/escalations/by-client-request-id/k-1'),
        );
        expect(result?['escalation_kind'], 'UTAMA');
        expect(result?['child_work_order_id'], 'wo-child');
      },
    );

    test('kunci berbeda atau bentuk tidak lengkap tidak diakui', () async {
      expect(
        await recon(
          (_) => _ok({
            'client_request_id': 'lain',
            'submission_status': 'DITERIMA',
            'escalation_id': 'e1',
            'status': 'MENUNGGU_ACC',
            'target_team_type': 'ROW',
          }),
        ).lookup(_escalation('k-1'), 'tok'),
        isNull,
      );
      expect(
        await recon(
          (_) => _ok({
            'client_request_id': 'k-1',
            'submission_status': 'DITERIMA',
          }),
        ).lookup(_escalation('k-1'), 'tok'),
        isNull,
      );
    });

    test('404 dilempar sebagai galat HTTP, bukan dianggap gagal', () async {
      await expectLater(
        recon(
          (_) => http.Response(
            '{"message":"x"}',
            404,
            headers: {'content-type': 'application/json'},
          ),
        ).lookup(_escalation('k-1'), 'tok'),
        throwsA(isA<ApiHttpException>()),
      );
    });
  });

  test('fixture dasar tersedia', () => expect(sampleActive, isNotEmpty));
}
