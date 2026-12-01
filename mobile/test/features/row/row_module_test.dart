import 'dart:convert';
import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:mobile/core/storage/cache_repositories.dart';
import 'package:mobile/core/storage/local_database.dart';
import 'package:mobile/features/reports/data/row_condition.dart';
import 'package:mobile/features/role_home/team_day_summary.dart';
import 'package:mobile/features/work_orders/data/work_order_read_api.dart';
import 'package:mobile/features/work_orders/data/work_order_source.dart';
import 'package:mobile/features/work_orders/models/work_order.dart';
import 'package:mobile/shared/widgets/wo_status_chip.dart';
import 'package:sqflite_common_ffi/sqflite_ffi.dart';

import '../../support/fake_wo_server.dart' show fakeBaseUrl;
import '../../support/work_feed_json.dart';

const _token = 'fake-token-never-used-on-network';

Map<String, dynamic> _row(
  int n, {
  String workType = 'PANGKAS',
  String status = 'DITUGASKAN',
  String date = '2026-10-24',
}) => {
  ...woJson(
    n,
    teamType: 'ROW',
    workType: workType,
    status: status,
    workDate: date,
    quantity: null,
  ),
  'posko': null,
};

WorkOrderItem _item(String workType, WoStatus status) => WorkOrderItem(
  id: '00000000-0000-4000-8000-00000000000${workType.length}',
  code: 'WO-ROW-$workType',
  status: status,
  workType: workType,
  teamType: 'ROW',
  targetLabel: '100201 · Bambu',
  feeder: 'REOG',
  section: '-',
);

void main() {
  group('work-feed filter server (MOBILE_WORK_FEED_FILTERS)', () {
    final requests = <Uri>[];
    var body = <String, dynamic>{};

    WorkOrderReadApi api() => WorkOrderReadApi(
      baseUrl: fakeBaseUrl,
      client: MockClient((request) async {
        requests.add(request.url);
        return http.Response(
          jsonEncode(body),
          200,
          headers: {'content-type': 'application/json'},
        );
      }),
    );

    setUp(() {
      requests.clear();
      body = feedJson([_row(1)], scope: 'all');
    });

    test(
      'scope all + work_date + status dikirim; kosong tidak dikirim',
      () async {
        await api().feed(
          _token,
          scope: 'all',
          workDate: '2026-10-24',
          statuses: const ['DITUGASKAN', 'SELESAI'],
        );
        expect(requests.single.queryParameters, {
          'scope': 'all',
          'page': '1',
          'work_date': '2026-10-24',
          'status': 'DITUGASKAN,SELESAI',
        });

        await api().feed(_token, scope: 'active');
        expect(requests.last.queryParameters, {'scope': 'active', 'page': '1'});
      },
    );

    test('nilai filter salah ditolak di HP sebelum dikirim', () async {
      await expectLater(
        api().feed(_token, scope: 'semua'),
        throwsA(isA<WorkOrderReadError>()),
      );
      await expectLater(
        api().feed(_token, scope: 'all', workDate: '24-10-2026'),
        throwsA(isA<WorkOrderReadError>()),
      );
      expect(requests, isEmpty);
    });
  });

  group('ApiWorkOrderSource.day', () {
    late Directory dir;
    late LocalDatabase local;
    var online = true;
    final requests = <Uri>[];
    var active = <Map<String, dynamic>>[];
    var all = <Map<String, dynamic>>[];

    setUpAll(sqfliteFfiInit);
    setUp(() {
      dir = Directory.systemTemp.createTempSync('ulp_row_day_');
      local = LocalDatabase(
        dbFactory: databaseFactoryFfi,
        dbPath: '${dir.path}${Platform.pathSeparator}day.db',
      );
      online = true;
      requests.clear();
    });
    tearDown(() async {
      await local.close();
      dir.deleteSync(recursive: true);
    });

    ApiWorkOrderSource source() => ApiWorkOrderSource(
      _token,
      scope: const WorkOrderTeamScope(teamType: 'ROW'),
      cache: WorkOrderCacheRepository(local, 'account:7'),
      clock: () => DateTime.utc(2026, 10, 24, 1),
      api: WorkOrderReadApi(
        baseUrl: fakeBaseUrl,
        client: MockClient((request) async {
          if (!online) throw http.ClientException('jaringan putus');
          requests.add(request.url);
          final scope = request.url.queryParameters['scope'];
          return http.Response(
            jsonEncode(
              feedJson(scope == 'all' ? all : active, scope: '$scope'),
            ),
            200,
            headers: {'content-type': 'application/json'},
          );
        }),
      ),
    );

    test('online: filter server, WO di luar cakupan tim dibuang', () async {
      all = [
        _row(1),
        _row(2, workType: 'RABAS', status: 'SELESAI'),
        {...woJson(3, teamType: 'HARSUS', workType: 'PEKERJAAN_KHUSUS')},
      ];
      final page = await source().day('2026-10-24');
      expect(requests.single.queryParameters['scope'], 'all');
      expect(requests.single.queryParameters['work_date'], '2026-10-24');
      expect(page.items.map((wo) => wo.workType), ['PANGKAS', 'RABAS']);
      expect(page.skipped, 1);
      expect(page.cachedAt, isNull);
    });

    test(
      'offline: dari cache WO aktif bertanggal sama, dengan cachedAt',
      () async {
        active = [_row(1), _row(4, date: '2026-10-25')];
        await source().feed(WoFeedScope.active); // isi cache
        online = false;
        final page = await source().day('2026-10-24');
        expect(page.items.map((wo) => wo.id), [woId(1)]);
        expect(page.cachedAt, DateTime.utc(2026, 10, 24, 1));
      },
    );

    test(
      'offline tanpa cache: galat offline, bukan daftar kosong karangan',
      () async {
        online = false;
        await expectLater(
          source().day('2026-10-24'),
          throwsA(
            isA<WorkOrderReadError>().having((e) => e.offline, 'offline', true),
          ),
        );
      },
    );
  });

  group('RowCondition', () {
    test('sebelum/sesudah wajib 5–950 karakter', () {
      expect(RowCondition.validate('  abc ', 'Kondisi sebelum'), isNotNull);
      expect(RowCondition.validate('Dahan menyentuh JTM', 'X'), isNull);
      expect(RowCondition.validate('a' * 951, 'X'), contains('maksimal'));
    });

    test('dikirim berlabel di satu kolom notes (≤2000 karakter)', () {
      final notes = RowCondition.compose(
        before: ' Dahan menyentuh JTM ',
        after: 'Dahan dipangkas',
      );
      expect(
        notes,
        'Kondisi sebelum: Dahan menyentuh JTM\nKondisi sesudah: Dahan dipangkas',
      );
      final longest = RowCondition.compose(
        before: 'a' * RowCondition.maxLength,
        after: 'b' * RowCondition.maxLength,
      );
      expect(longest.length, lessThanOrEqualTo(2000));
    });
  });

  test('TeamDaySummary: per jenis tindakan (urutan ROW) dan per status', () {
    final day = TeamDaySummary.of([
      _item('TEBANG', WoStatus.ditugaskan),
      _item('PANGKAS', WoStatus.dikerjakan),
      _item('RABAS', WoStatus.menungguVerifikasi),
      _item('RABAS', WoStatus.selesai),
      _item('PANGKAS', WoStatus.rescheduleDiajukan),
    ]);
    expect(day.total, 5);
    expect(day.workTypes.map((e) => '${e.key}:${e.value}'), [
      'RABAS:2',
      'PANGKAS:2',
      'TEBANG:1',
    ]);
    expect(day.notStarted, 1);
    expect(day.inProgress, 1);
    expect(day.awaitingVerification, 1);
    expect(day.done, 1);
    expect(day.other, 1);
  });

  test('WorkOrderItem ROW: identitas pohon, label tindakan, asal WO', () {
    final wo = WorkOrderItem.fromLive(
      LiveWorkOrder.fromJson({
        ..._row(1, workType: 'TEBANG'),
        'source': 'SYSTEM',
      }),
    );
    expect(wo.isRow, isTrue);
    expect(wo.workTypeLabel, 'Tebang');
    expect(wo.sourceLabel, 'Diterbitkan sistem (generator backend)');
    expect(wo.reportTypes, ['PEKERJAAN_SELESAI']);
    expect(wo.vegetationIdentity, wo.targetLabel);
  });
}
