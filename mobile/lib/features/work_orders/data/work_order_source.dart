import 'package:mobile/core/storage/cache_repositories.dart';
import 'package:mobile/features/auth/data/field_auth.dart';
import 'package:mobile/features/work_orders/data/work_order_read_api.dart';
import 'package:mobile/features/work_orders/models/work_order.dart';

/// Cakupan `work-feed` yang didukung server: `active` (berjalan, urut batas
/// waktu) dan `history` (selesai/diteruskan/dibatalkan, terbaru dulu).
/// Server tidak menerima filter status maupun tanggal.
enum WoFeedScope {
  active('active'),
  history('history');

  const WoFeedScope(this.api);

  final String api;
}

/// Satu halaman `work-feed` (50 WO per halaman di server).
class WorkOrderPage {
  const WorkOrderPage({
    required this.items,
    required this.page,
    required this.lastPage,
    required this.total,
    this.skipped = 0,
    this.cachedAt,
  });

  final List<WorkOrderItem> items;
  final int page;
  final int lastPage;

  /// Jumlah WO di server untuk cakupan ini (`meta.total`). Saat offline:
  /// jumlah yang tersimpan di HP.
  final int total;

  /// WO yang tidak ditampilkan: data rusak atau di luar cakupan tim akun.
  final int skipped;

  /// Terisi bila halaman ini dari cache HP (server tidak terjangkau):
  /// waktu terakhir daftar diunduh.
  final DateTime? cachedAt;

  bool get hasMore => cachedAt == null && page < lastPage;
  bool get fromCache => cachedAt != null;
}

/// Sumber data WO untuk layar Beranda, Daftar WO, dan Detail WO.
/// Tes memakai implementasi palsu; aplikasi memakai [ApiWorkOrderSource].
abstract class WorkOrderSource {
  /// Halaman [page] dari [scope]. Halaman 1 jatuh ke cache HP bila offline.
  Future<WorkOrderPage> feed(WoFeedScope scope, {int page = 1});

  /// WO berjalan halaman pertama, langsung dari server (tanpa cache).
  /// `routeOrder` = posisi di daftar ini.
  Future<List<WorkOrderItem>> active();

  /// WO yang sudah ditutup halaman pertama, langsung dari server.
  Future<List<WorkOrderItem>> history();

  /// Semua WO tim (aktif dan selesai) berjadwal [workDate] (`YYYY-MM-DD`),
  /// disaring server (`scope=all&work_date=`). Offline: WO tersimpan di HP
  /// dengan tanggal itu, dengan `cachedAt` terisi.
  Future<WorkOrderPage> day(String workDate, {int page = 1});

  /// Detail lengkap dengan riwayat laporan. Offline: detail tersimpan,
  /// dengan `cachedAt` terisi.
  Future<WorkOrderItem> detail(WorkOrderItem item);
}

/// WO yang boleh tampil untuk akun ini. Server sudah membatasi; HP memeriksa
/// lagi agar data tim/Posko lain (mis. cache lama, respons salah) tidak
/// pernah ditampilkan.
class WorkOrderTeamScope {
  const WorkOrderTeamScope({required this.teamType, this.poskoId});

  factory WorkOrderTeamScope.of(FieldSession session) {
    final team = session.account['team'];
    final posko = team is Map ? team['posko_id'] : null;
    return WorkOrderTeamScope(
      teamType: session.role?.apiValue ?? '',
      poskoId: posko?.toString(),
    );
  }

  final String teamType;

  /// Khusus POSKO: WO harus milik Posko ini.
  final String? poskoId;

  bool allows(LiveWorkOrder wo) {
    if (teamType.isEmpty || wo.teamType != teamType) return false;
    final posko = poskoId;
    if (teamType == 'POSKO' && posko != null) return wo.poskoId == posko;
    return true;
  }
}

class ApiWorkOrderSource implements WorkOrderSource {
  ApiWorkOrderSource(
    this._token, {
    required this.scope,
    WorkOrderReadApi? api,
    this.cache,
    DateTime Function()? clock,
  }) : _api = api ?? WorkOrderReadApi(),
       _clock = clock ?? DateTime.now;

  /// Sumber untuk sesi login: token, cakupan tim, dan cache milik akun.
  factory ApiWorkOrderSource.forSession(
    FieldSession session, {
    WorkOrderCacheRepository? cache,
    WorkOrderReadApi? api,
  }) => ApiWorkOrderSource(
    session.token,
    scope: WorkOrderTeamScope.of(session),
    cache: cache,
    api: api,
  );

  final String _token;
  final WorkOrderTeamScope scope;
  final WorkOrderReadApi _api;

  /// Null = tanpa cache offline.
  final WorkOrderCacheRepository? cache;
  final DateTime Function() _clock;

  static const pageSize = 50;

  List<WorkOrderItem> _items(
    List<LiveWorkOrder> live,
    WoFeedScope feed, {
    required int startIndex,
  }) => [
    for (final (i, wo) in live.indexed)
      WorkOrderItem.fromLive(
        wo,
        routeOrder: feed == WoFeedScope.active ? startIndex + i + 1 : null,
      ),
  ];

  Future<WorkOrderPage> _fromServer(WoFeedScope feed, int page) async {
    final result = await _api.feed(_token, scope: feed.api, page: page);
    final allowed = result.items.where(scope.allows).toList();
    final startIndex = (result.page - 1) * pageSize;
    await _store(feed, allowed, page: result.page, startIndex: startIndex);
    return WorkOrderPage(
      items: _items(allowed, feed, startIndex: startIndex),
      page: result.page,
      lastPage: result.lastPage,
      total: result.total,
      skipped: result.skipped + result.items.length - allowed.length,
    );
  }

  Future<void> _store(
    WoFeedScope feed,
    List<LiveWorkOrder> items, {
    required int page,
    required int startIndex,
  }) async {
    final repo = cache;
    if (repo == null) return;
    try {
      final raw = [for (final wo in items) wo.raw];
      if (page == 1) {
        await repo.replaceFeed(feed.api, raw, fetchedAt: _clock());
      } else {
        await repo.appendFeedPage(
          feed.api,
          raw,
          startIndex: startIndex,
          fetchedAt: _clock(),
        );
      }
    } on Object {
      // Cache hanya pelengkap; data server tetap ditampilkan.
    }
  }

  Future<WorkOrderPage?> _fromCache(WoFeedScope feed) async {
    final repo = cache;
    if (repo == null) return null;
    try {
      final fetchedAt = await repo.lastFetchedAt(feed.api);
      if (fetchedAt == null) return null;
      final live = [
        for (final raw in await repo.feed(feed.api))
          ?LiveWorkOrder.tryParse(raw),
      ].where(scope.allows).toList();
      return WorkOrderPage(
        items: _items(live, feed, startIndex: 0),
        page: 1,
        lastPage: 1,
        total: live.length,
        cachedAt: fetchedAt,
      );
    } on Object {
      return null;
    }
  }

  @override
  Future<WorkOrderPage> feed(WoFeedScope feed, {int page = 1}) async {
    try {
      return await _fromServer(feed, page);
    } on WorkOrderReadError catch (e) {
      if (!e.offline || page != 1) rethrow;
      return await _fromCache(feed) ?? (throw e);
    }
  }

  @override
  Future<WorkOrderPage> day(String workDate, {int page = 1}) async {
    try {
      final result = await _api.feed(
        _token,
        scope: 'all',
        page: page,
        workDate: workDate,
      );
      final allowed = result.items.where(scope.allows).toList();
      return WorkOrderPage(
        items: _items(allowed, WoFeedScope.history, startIndex: 0),
        page: result.page,
        lastPage: result.lastPage,
        total: result.total,
        skipped: result.skipped + result.items.length - allowed.length,
      );
    } on WorkOrderReadError catch (e) {
      if (!e.offline || page != 1) rethrow;
      final active = await _fromCache(WoFeedScope.active);
      final history = await _fromCache(WoFeedScope.history);
      if (active == null && history == null) rethrow;
      final byId = <String, WorkOrderItem>{
        for (final wo in [...?active?.items, ...?history?.items])
          if (wo.workDate == workDate) wo.id: wo,
      };
      final times = [?active?.cachedAt, ?history?.cachedAt]..sort();
      return WorkOrderPage(
        items: byId.values.toList(),
        page: 1,
        lastPage: 1,
        total: byId.length,
        cachedAt: times.first,
      );
    }
  }

  @override
  Future<List<WorkOrderItem>> active() async =>
      (await _fromServer(WoFeedScope.active, 1)).items;

  @override
  Future<List<WorkOrderItem>> history() async =>
      (await _fromServer(WoFeedScope.history, 1)).items;

  @override
  Future<WorkOrderItem> detail(WorkOrderItem item) async {
    try {
      final detail = await _api.detail(_token, item.id);
      if (!scope.allows(detail.item)) {
        throw const WorkOrderReadError(
          'Data tidak tersedia untuk akun POSKO ini.',
        );
      }
      try {
        await cache?.saveDetail(
          item.id,
          detail.raw,
          fetchedAt: _clock(),
          scope: item.isClosed ? 'history' : 'active',
        );
      } on Object {
        // Cache hanya pelengkap.
      }
      return WorkOrderItem.fromDetail(detail, routeOrder: item.routeOrder);
    } on WorkOrderReadError catch (e) {
      if (!e.offline) rethrow;
      return await _detailFromCache(item) ?? (throw e);
    }
  }

  Future<WorkOrderItem?> _detailFromCache(WorkOrderItem item) async {
    final repo = cache;
    if (repo == null) return null;
    try {
      final raw = await repo.detail(item.id);
      final fetchedAt = await repo.detailFetchedAt(item.id);
      if (raw == null || fetchedAt == null) return null;
      final detail = LiveWorkOrderDetail.fromJson(raw);
      if (detail.item.id != item.id || !scope.allows(detail.item)) return null;
      return WorkOrderItem.fromDetail(
        detail,
        routeOrder: item.routeOrder,
      ).copyWith(cachedAt: fetchedAt);
    } on Object {
      return null;
    }
  }
}
