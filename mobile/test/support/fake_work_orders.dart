import 'dart:async';

import 'package:mobile/models/work_order.dart';
import 'package:mobile/services/work_order_read_api.dart';
import 'package:mobile/services/work_order_source.dart';
import 'package:mobile/widgets/wo_status_chip.dart';

/// DATA CONTOH khusus tes, bukan data operasional.
const testShift = {
  'code': 'A',
  'name': 'Pagi',
  'time': '08:00–16:00 WIB',
  'index': '1/3',
  'operational_date': '2026-10-24',
};

/// Satu WO contoh untuk tes (APKUK, shift A 24 Okt kecuali diubah).
WorkOrderItem testWorkOrder(
  int n,
  String pole,
  WoStatus status, {
  int? order,
  String workType = 'PEMASANGAN_APKUK',
  String shiftCode = 'A',
  String workDate = '2026-10-24',
  String feeder = 'JAIPONG',
  String section = 'REC JABO',
  int quantity = 3,
  double lat = -5.21,
  double lng = 105.46,
}) => WorkOrderItem(
  id: '00000000-0000-4000-8000-00000000000$n',
  code: 'WO-APKUK-20261024-000$n',
  status: status,
  workType: workType,
  targetLabel: pole,
  feeder: feeder,
  section: section,
  latitude: lat,
  longitude: lng,
  targetQuantity: quantity,
  workDate: workDate,
  shiftCode: shiftCode,
  dueAt: DateTime.utc(2026, 10, 24, 16),
  routeOrder: order,
  reportTypes: const ['PEMASANGAN_SELESAI', 'TEMUAN_SUDAH_LENGKAP'],
);

final sampleActive = [
  testWorkOrder(
    3,
    'JP-045',
    WoStatus.dikerjakan,
    order: 1,
    lat: -5.21099,
    lng: 105.46007,
  ),
  testWorkOrder(4, 'JP-052', WoStatus.ditugaskan, order: 2),
  testWorkOrder(
    5,
    'JP-058',
    WoStatus.ditugaskan,
    order: 3,
    section: 'LBSM KARYA TANI',
  ),
  testWorkOrder(6, 'JT-012', WoStatus.ditugaskan, order: 4, feeder: 'JATILAN'),
];

final sampleHistory = [
  testWorkOrder(1, 'JP-041', WoStatus.selesai),
  testWorkOrder(2, 'JP-043', WoStatus.selesai),
];

const sampleHistoryEntries = [
  WoHistoryEntry(
    status: WoStatus.selesai,
    title: 'Laporan selesai',
    detail: '24 Okt · 09:48 · Petugas A',
  ),
  WoHistoryEntry(
    status: WoStatus.ditugaskan,
    title: 'Ditugaskan',
    detail: 'Sabtu, 24 Okt · Shift A',
  ),
];

class FakeWorkOrderSource implements WorkOrderSource {
  FakeWorkOrderSource({
    List<WorkOrderItem>? active,
    List<WorkOrderItem>? history,
    this.error,
    this.sessionInvalid = false,
    this.offline = false,
    this.pageSize = 50,
    this.cachedAt,
    this.failMorePages,
  }) : activeItems = active ?? sampleActive,
       historyItems = history ?? sampleHistory;

  final List<WorkOrderItem> activeItems;
  final List<WorkOrderItem> historyItems;

  /// Bila diisi, semua permintaan gagal dengan pesan ini.
  final String? error;

  /// Galat [error] dianggap 401/akun nonaktif (sesi harus diakhiri).
  final bool sessionInvalid;

  /// Galat [error] dianggap timeout/koneksi putus.
  final bool offline;

  /// Ukuran halaman [feed] (server: 50).
  final int pageSize;

  /// Bila diisi, [feed] mengembalikan data seolah dari cache HP.
  final DateTime? cachedAt;

  /// Bila diisi, halaman ≥ 2 gagal dengan galat ini.
  WorkOrderReadError? failMorePages;

  /// Halaman yang diminta lewat [feed], mis. `['active:1', 'active:2']`.
  final List<String> pagesRequested = [];

  /// Bila diisi, [active] menunggu sampai di-complete (tes loading).
  Completer<void>? hold;
  int activeCalls = 0;
  int historyCalls = 0;
  int detailCalls = 0;

  /// Total panggilan ke API WO palsu ini.
  int get totalCalls => activeCalls + historyCalls + detailCalls;

  void _maybeFail() {
    if (error != null) {
      throw WorkOrderReadError(
        error!,
        sessionInvalid: sessionInvalid,
        offline: offline,
      );
    }
  }

  /// Tanggal yang diminta lewat [day].
  final List<String> daysRequested = [];

  @override
  Future<WorkOrderPage> day(String workDate, {int page = 1}) async {
    daysRequested.add('$workDate:$page');
    _maybeFail();
    if (page > 1 && failMorePages != null) throw failMorePages!;
    final all = [
      ...activeItems,
      ...historyItems,
    ].where((wo) => wo.workDate == workDate).toList();
    final lastPage = all.isEmpty ? 1 : (all.length / pageSize).ceil();
    return WorkOrderPage(
      items: all.skip((page - 1) * pageSize).take(pageSize).toList(),
      page: page,
      lastPage: cachedAt == null ? lastPage : 1,
      total: all.length,
      cachedAt: cachedAt,
    );
  }

  @override
  Future<WorkOrderPage> feed(WoFeedScope scope, {int page = 1}) async {
    pagesRequested.add('${scope.api}:$page');
    if (scope == WoFeedScope.active) {
      activeCalls++;
      await hold?.future;
    } else {
      historyCalls++;
    }
    _maybeFail();
    if (page > 1 && failMorePages != null) throw failMorePages!;
    final all = scope == WoFeedScope.active ? activeItems : historyItems;
    final lastPage = all.isEmpty ? 1 : (all.length / pageSize).ceil();
    return WorkOrderPage(
      items: all.skip((page - 1) * pageSize).take(pageSize).toList(),
      page: page,
      lastPage: cachedAt == null ? lastPage : 1,
      total: all.length,
      cachedAt: cachedAt,
    );
  }

  @override
  Future<List<WorkOrderItem>> active() async {
    activeCalls++;
    await hold?.future;
    _maybeFail();
    return activeItems;
  }

  @override
  Future<List<WorkOrderItem>> history() async {
    historyCalls++;
    _maybeFail();
    return historyItems;
  }

  @override
  Future<WorkOrderItem> detail(WorkOrderItem item) async {
    detailCalls++;
    _maybeFail();
    return item.copyWith(
      lastInstalled: 2,
      history: sampleHistoryEntries,
      cachedAt: cachedAt,
    );
  }
}
