import 'dart:convert';

import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:mobile/features/work_orders/data/work_order_read_api.dart';
import 'package:mobile/features/work_orders/models/wo_request.dart';
import 'package:mobile/features/work_orders/models/work_order.dart';
import 'package:mobile/shared/widgets/wo_status_chip.dart';

import '../../support/work_feed_json.dart';

const _base = 'http://127.0.0.1:8000/api/v1/mobile';

WorkOrderReadApi _api(Object body, {void Function(http.Request)? onRequest}) =>
    WorkOrderReadApi(
      baseUrl: _base,
      client: MockClient((request) async {
        onRequest?.call(request);
        return http.Response(
          jsonEncode(body),
          200,
          headers: {'content-type': 'application/json'},
        );
      }),
    );

void main() {
  group('parsing work-feed', () {
    test('semua field ringkasan dibaca dari respons aktual', () async {
      final page = await _api(feedJson([woJson(1)])).feed('t', scope: 'active');
      final wo = page.items.single;

      expect(wo.id, woId(1));
      expect(wo.teamType, 'POSKO');
      expect(wo.source, 'ADMIN_MANUAL');
      expect(wo.feeder, 'REOG');
      expect(wo.section, 'LBSM GUNUNG MAS');
      expect(wo.targetLabel, 'F.REOG.700001');
      expect(wo.targetQuantity, 3);
      expect(wo.latitude, -5.2);
      expect(wo.longitude, 105.7);
      expect(wo.googleMapsUrl, contains('query=-5.2,105.7'));
      expect(wo.poskoId, testPoskoId);
      expect(wo.poskoName, 'PUGUNG');
      expect(wo.scheduledStartAt, '2026-10-29T01:00:00+00:00');
      expect(wo.raw['code'], wo.code);

      final item = WorkOrderItem.fromLive(wo);
      expect(item.title, 'Tiang F.REOG.700001');
      expect(item.hasCoordinates, isTrue);
      // 01:00 UTC = 08:00 WIB.
      expect(item.scheduledStartAt!.hour, 8);
    });

    test('WO tanpa koordinat dan tanpa target APKUK', () async {
      final page = await _api(
        feedJson([woJson(2, coordinates: false, quantity: null)]),
      ).feed('t', scope: 'active');
      final item = WorkOrderItem.fromLive(page.items.single);
      expect(item.hasCoordinates, isFalse);
      expect(item.targetLocation, isNull);
      expect(item.coordinates, 'Belum ada koordinat');
      expect(item.targetQuantity, isNull);
    });

    test('WO P0 membawa kode P0 dan sesi PASILA', () async {
      final page = await _api(
        feedJson([
          woJson(
            3,
            workType: 'P0',
            quantity: null,
            p0: {
              'code': 'P0-20261029-A-PUGUNG-01',
              'pasila_session_code': 'PSL-20261029-A-PUGUNG',
              'source_type': 'PASILA_FINDING',
            },
          ),
        ]),
      ).feed('t', scope: 'active');
      final item = WorkOrderItem.fromLive(page.items.single);
      expect(item.p0Code, 'P0-20261029-A-PUGUNG-01');
      expect(item.p0SessionCode, 'PSL-20261029-A-PUGUNG');
      expect(item.completionReportType, 'PEKERJAAN_SELESAI');
    });

    test('baris tanpa id UUID atau code dibuang dan dihitung', () async {
      final page = await _api(
        feedJson([
          woJson(1),
          {...woJson(2), 'id': 'bukan-uuid'},
          {...woJson(3), 'code': ''},
          'bukan objek',
        ], total: 4),
      ).feed('t', scope: 'active');
      expect(page.items.map((e) => e.id), [woId(1)]);
      expect(page.skipped, 3);
    });
  });

  group('paginasi', () {
    test('mengirim scope dan page; hasMore dari meta', () async {
      late Uri url;
      final page = await _api(
        feedJson([woJson(51)], page: 2, lastPage: 3, total: 120),
        onRequest: (r) => url = r.url,
      ).feed('t', scope: 'history', page: 2);
      expect(url.queryParameters, {'scope': 'history', 'page': '2'});
      expect(page.page, 2);
      expect(page.total, 120);
      expect(page.hasMore, isTrue);
    });

    test('last_page lebih kecil dari halaman ini dikoreksi', () async {
      final page = await _api(feedJson([], page: 3, lastPage: 2, total: 100))
          .feed('t', scope: 'active', page: 3);
      expect(page.lastPage, 3);
      expect(page.hasMore, isFalse);
    });

    test('halaman < 1 ditolak tanpa memanggil server', () async {
      var called = false;
      await expectLater(
        _api(
          feedJson([]),
          onRequest: (_) => called = true,
        ).feed('t', scope: 'active', page: 0),
        throwsA(isA<WorkOrderReadError>()),
      );
      expect(called, isFalse);
    });
  });

  group('detail', () {
    test('riwayat laporan, verifikasi, catatan Admin, reschedule', () async {
      final detail = await _api({'data': woDetailJson(1), 'meta': {}})
          .detail('t', woId(1));
      final item = WorkOrderItem.fromDetail(detail);

      expect(item.lastInstalled, 3);
      final titles = item.history.map((e) => e.title).toList();
      // Riwayat = pelaksanaan; reschedule pindah ke kartu Pengajuan.
      expect(titles, ['Laporan selesai', 'Laporan selesai', 'Ditugaskan']);
      // Laporan terbaru di atas.
      expect(item.history[0].status, WoStatus.menungguVerifikasi);
      expect(item.history[0].detail, contains('Terpasang 3 bh'));
      expect(item.history[0].detail, contains('Menunggu verifikasi Admin'));
      expect(item.history[1].detail, contains('Ditolak Admin'));
      expect(
        item.history[1].detail,
        contains('Catatan Admin: Foto AFTER buram'),
      );
      final requests = WoRequest.fromDetail(
        item.requestRows,
        labels: const WoLabels(rescheduleReasons: {'CUACA': 'Cuaca buruk'}),
      );
      expect(requests.single.title, 'Reschedule: Cuaca buruk');
      expect(requests.single.decisionLabel, 'Ditolak');
      expect(requests.single.detail, contains('Shift B'));
    });

    test('respons untuk WO lain ditolak', () async {
      await expectLater(
        _api({'data': woDetailJson(2), 'meta': {}}).detail('t', woId(1)),
        throwsA(
          isA<WorkOrderReadError>().having(
            (e) => e.message,
            'message',
            'Format respons dari server tidak sesuai.',
          ),
        ),
      );
    });
  });
}
