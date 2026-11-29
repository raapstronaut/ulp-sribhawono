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

WorkOrderItem _wo(
  int n,
  String pole,
  WoStatus status, {
  int? order,
  String feeder = 'JAIPONG',
  String section = 'REC JABO',
  int quantity = 3,
  double lat = -5.21,
  double lng = 105.46,
}) => WorkOrderItem(
  id: '00000000-0000-4000-8000-00000000000$n',
  code: 'WO-APKUK-20261024-000$n',
  status: status,
  workType: 'PEMASANGAN_APKUK',
  targetLabel: pole,
  feeder: feeder,
  section: section,
  latitude: lat,
  longitude: lng,
  targetQuantity: quantity,
  workDate: '2026-10-24',
  shiftCode: 'A',
  dueAt: DateTime.utc(2026, 10, 24, 16),
  routeOrder: order,
  reportTypes: const ['PEMASANGAN_SELESAI', 'TEMUAN_SUDAH_LENGKAP'],
);

final sampleActive = [
  _wo(
    3,
    'JP-045',
    WoStatus.dikerjakan,
    order: 1,
    lat: -5.21099,
    lng: 105.46007,
  ),
  _wo(4, 'JP-052', WoStatus.ditugaskan, order: 2),
  _wo(5, 'JP-058', WoStatus.ditugaskan, order: 3, section: 'LBSM KARYA TANI'),
  _wo(6, 'JT-012', WoStatus.ditugaskan, order: 4, feeder: 'JATILAN'),
];

final sampleHistory = [
  _wo(1, 'JP-041', WoStatus.selesai),
  _wo(2, 'JP-043', WoStatus.selesai),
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
  }) : activeItems = active ?? sampleActive,
       historyItems = history ?? sampleHistory;

  final List<WorkOrderItem> activeItems;
  final List<WorkOrderItem> historyItems;

  /// Bila diisi, semua permintaan gagal dengan pesan ini.
  final String? error;

  /// Galat [error] dianggap 401/akun nonaktif (sesi harus diakhiri).
  final bool sessionInvalid;
  int activeCalls = 0;
  int historyCalls = 0;
  int detailCalls = 0;

  /// Total panggilan ke API WO palsu ini.
  int get totalCalls => activeCalls + historyCalls + detailCalls;

  void _maybeFail() {
    if (error != null) {
      throw WorkOrderReadError(error!, sessionInvalid: sessionInvalid);
    }
  }

  @override
  Future<List<WorkOrderItem>> active() async {
    activeCalls++;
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
    return item.copyWith(lastInstalled: 2, history: sampleHistoryEntries);
  }
}
