import 'dart:convert';
import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:mobile/core/storage/cache_repositories.dart';
import 'package:mobile/core/storage/local_database.dart';
import 'package:mobile/features/work_orders/data/work_order_read_api.dart';
import 'package:mobile/features/work_orders/data/work_order_source.dart';
import 'package:mobile/features/work_orders/models/work_order.dart';
import 'package:sqflite_common_ffi/sqflite_ffi.dart';

import '../../support/fake_posko_auth.dart';
import '../../support/work_feed_json.dart';

/// Server palsu `work-feed` / `work-orders/{id}`. [online] = false meniru
/// koneksi putus.
class _Server {
  bool online = true;
  final Map<String, List<Map<String, dynamic>>> pages = {};
  final Map<String, int> lastPage = {};
  final Map<String, Map<String, dynamic>> details = {};
  final List<String> requests = [];

  http.Client get client => MockClient((request) async {
    if (!online) throw http.ClientException('jaringan putus');
    final url = request.url;
    requests.add('${url.path.split('/').last}?${url.query}');
    if (url.path.endsWith('/work-feed')) {
      final scope = url.queryParameters['scope']!;
      final page = int.parse(url.queryParameters['page']!);
      return _json(
        feedJson(
          pages['$scope:$page'] ?? const [],
          page: page,
          lastPage: lastPage[scope] ?? 1,
          total: 120,
          scope: scope,
        ),
      );
    }
    final id = url.pathSegments.last;
    final detail = details[id];
    return detail == null
        ? _json({'message': 'WO tidak ditemukan.'}, 404)
        : _json({'data': detail, 'meta': {}});
  });

  http.Response _json(Object body, [int status = 200]) => http.Response(
    jsonEncode(body),
    status,
    headers: {'content-type': 'application/json'},
  );
}

void main() {
  late Directory dir;
  late LocalDatabase local;
  late _Server server;
  final session = fakeSession(id: 7);
  const scope = WorkOrderTeamScope(teamType: 'POSKO', poskoId: testPoskoId);
  final t1 = DateTime.utc(2026, 10, 29, 2);

  setUpAll(sqfliteFfiInit);
  setUp(() {
    dir = Directory.systemTemp.createTempSync('ulp_wo_src_');
    local = LocalDatabase(
      dbFactory: databaseFactoryFfi,
      dbPath: '${dir.path}${Platform.pathSeparator}wo.db',
    );
    server = _Server();
  });
  tearDown(() async {
    await local.close();
    try {
      dir.deleteSync(recursive: true);
    } on FileSystemException {
      // Windows bisa masih memegang file sesaat.
    }
  });

  ApiWorkOrderSource source({String owner = 'account:7'}) => ApiWorkOrderSource(
    session.token,
    scope: scope,
    cache: WorkOrderCacheRepository(local, owner),
    api: WorkOrderReadApi(
      baseUrl: 'http://127.0.0.1:8000/api/v1/mobile',
      client: server.client,
    ),
    clock: () => t1,
  );

  group('cakupan tim', () {
    test('WO tim lain atau Posko lain tidak ditampilkan', () async {
      server.pages['active:1'] = [
        woJson(1),
        woJson(2, poskoId: otherPoskoId),
        woJson(3, teamType: 'HARSUS'),
      ];
      final page = await source().feed(WoFeedScope.active);
      expect(page.items.map((e) => e.id), [woId(1)]);
      expect(page.skipped, 2);
      // Yang ditolak juga tidak masuk cache.
      final cached = await WorkOrderCacheRepository(
        local,
        'account:7',
      ).feed('active');
      expect(cached.map((e) => e['id']), [woId(1)]);
    });

    test('detail di luar cakupan ditolak', () async {
      server.details[woId(2)] = {
        ...woDetailJson(2),
        'posko': {'id': otherPoskoId, 'name': 'LAIN'},
      };
      final item = WorkOrderItem.fromLive(LiveWorkOrder.fromJson(woJson(2)));
      await expectLater(
        source().detail(item),
        throwsA(isA<WorkOrderReadError>()),
      );
    });

    test('cakupan diambil dari sesi', () {
      final s = WorkOrderTeamScope.of(fakeSession(role: 'HARSUS'));
      expect(s.teamType, 'HARSUS');
      expect(
        s.allows(LiveWorkOrder.fromJson(woJson(1, teamType: 'HARSUS'))),
        isTrue,
      );
      expect(s.allows(LiveWorkOrder.fromJson(woJson(1))), isFalse);
    });
  });

  group('paginasi', () {
    test('halaman 2 melanjutkan urutan rute dan menambah cache', () async {
      server.lastPage['active'] = 2;
      server.pages['active:1'] = [woJson(1), woJson(2)];
      server.pages['active:2'] = [woJson(3)];
      final src = source();

      final first = await src.feed(WoFeedScope.active);
      expect(first.hasMore, isTrue);
      expect(first.total, 120);
      final second = await src.feed(WoFeedScope.active, page: 2);
      expect(second.hasMore, isFalse);
      // 50 per halaman di server: item pertama halaman 2 = urutan 51.
      expect(second.items.single.routeOrder, 51);
      expect(server.requests, [
        'work-feed?scope=active&page=1',
        'work-feed?scope=active&page=2',
      ]);

      final cached = await WorkOrderCacheRepository(
        local,
        'account:7',
      ).feed('active');
      expect(cached.map((e) => e['id']), [woId(1), woId(2), woId(3)]);
    });

    test('muat ulang halaman 1 mengganti cache cakupan itu', () async {
      server.pages['active:1'] = [woJson(1), woJson(2)];
      await source().feed(WoFeedScope.active);
      server.pages['active:1'] = [woJson(2)];
      await source().feed(WoFeedScope.active);
      final cached = await WorkOrderCacheRepository(
        local,
        'account:7',
      ).feed('active');
      expect(cached.map((e) => e['id']), [woId(2)]);
    });
  });

  group('offline', () {
    test('halaman 1 dari cache dengan waktu unduh', () async {
      server.pages['history:1'] = [woJson(5, status: 'SELESAI')];
      await source().feed(WoFeedScope.history);

      server.online = false;
      final page = await source().feed(WoFeedScope.history);
      expect(page.fromCache, isTrue);
      expect(page.cachedAt, t1);
      expect(page.hasMore, isFalse);
      expect(page.items.single.status.name, 'selesai');
    });

    test('halaman berikutnya saat offline tetap galat', () async {
      server.pages['active:1'] = [woJson(1)];
      await source().feed(WoFeedScope.active);
      server.online = false;
      await expectLater(
        source().feed(WoFeedScope.active, page: 2),
        throwsA(
          isA<WorkOrderReadError>().having((e) => e.offline, 'offline', true),
        ),
      );
    });

    test('belum pernah diunduh: galat offline, bukan daftar kosong', () async {
      server.online = false;
      await expectLater(
        source().feed(WoFeedScope.active),
        throwsA(
          isA<WorkOrderReadError>().having((e) => e.offline, 'offline', true),
        ),
      );
    });

    test('active() untuk Beranda tidak memakai cache', () async {
      server.pages['active:1'] = [woJson(1)];
      await source().active();
      server.online = false;
      await expectLater(source().active(), throwsA(isA<WorkOrderReadError>()));
    });

    test('detail tersimpan tampil offline dengan riwayatnya', () async {
      server.pages['active:1'] = [woJson(1)];
      server.details[woId(1)] = woDetailJson(1);
      final src = source();
      final item = (await src.feed(WoFeedScope.active)).items.single;
      final online = await src.detail(item);
      expect(online.cachedAt, isNull);

      server.online = false;
      final offline = await source().detail(item);
      expect(offline.cachedAt, t1);
      expect(offline.history, hasLength(online.history.length));
      expect(offline.lastInstalled, 3);
    });

    test('detail belum pernah dibuka: galat offline', () async {
      server.pages['active:1'] = [woJson(1)];
      final item = (await source().feed(WoFeedScope.active)).items.single;
      server.online = false;
      await expectLater(
        source().detail(item),
        throwsA(isA<WorkOrderReadError>()),
      );
    });

    test('cache akun lain tidak terbaca', () async {
      server.pages['active:1'] = [woJson(1)];
      await source(owner: 'account:7').feed(WoFeedScope.active);
      server.online = false;
      await expectLater(
        source(owner: 'account:8').feed(WoFeedScope.active),
        throwsA(isA<WorkOrderReadError>()),
      );
    });
  });

  test('galat server non-offline tidak jatuh ke cache', () async {
    server.pages['active:1'] = [woJson(1)];
    await source().feed(WoFeedScope.active);
    final failing = ApiWorkOrderSource(
      session.token,
      scope: scope,
      cache: WorkOrderCacheRepository(local, 'account:7'),
      api: WorkOrderReadApi(
        baseUrl: 'http://127.0.0.1:8000/api/v1/mobile',
        client: MockClient((_) async => http.Response('', 500)),
      ),
    );
    await expectLater(
      failing.feed(WoFeedScope.active),
      throwsA(
        isA<WorkOrderReadError>().having(
          (e) => e.message,
          'message',
          'Server Laravel sedang mengalami masalah.',
        ),
      ),
    );
  });
}
