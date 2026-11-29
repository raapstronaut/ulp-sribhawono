import 'package:mobile/features/work_orders/models/work_order.dart';
import 'package:mobile/features/work_orders/data/work_order_read_api.dart';

/// Sumber data WO untuk layar Beranda, Daftar WO, dan Detail WO.
/// Tes memakai implementasi palsu; aplikasi memakai [ApiWorkOrderSource].
abstract class WorkOrderSource {
  /// WO berjalan, urut batas waktu. `routeOrder` = posisi di daftar ini.
  Future<List<WorkOrderItem>> active();

  /// WO yang sudah ditutup (selesai, diteruskan, dibatalkan), terbaru dulu.
  Future<List<WorkOrderItem>> history();

  /// Detail lengkap dengan riwayat laporan.
  Future<WorkOrderItem> detail(WorkOrderItem item);
}

class ApiWorkOrderSource implements WorkOrderSource {
  ApiWorkOrderSource(this._token, {WorkOrderReadApi? api})
    : _api = api ?? WorkOrderReadApi();

  final String _token;
  final WorkOrderReadApi _api;

  // Pilot: halaman pertama (50 WO) cukup untuk satu Posko per hari.
  @override
  Future<List<WorkOrderItem>> active() async {
    final page = await _api.feed(_token, scope: 'active');
    return [
      for (final (i, wo) in page.items.indexed)
        WorkOrderItem.fromLive(wo, routeOrder: i + 1),
    ];
  }

  @override
  Future<List<WorkOrderItem>> history() async {
    final page = await _api.feed(_token, scope: 'history');
    return [for (final wo in page.items) WorkOrderItem.fromLive(wo)];
  }

  @override
  Future<WorkOrderItem> detail(WorkOrderItem item) async {
    final detail = await _api.detail(_token, item.id);
    return WorkOrderItem.fromDetail(detail, routeOrder: item.routeOrder);
  }
}
