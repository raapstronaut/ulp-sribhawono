// Regression review C1/C2: ringkasan harian ROW/HARSUS tidak boleh
// menganggap halaman 1 sebagai total, dan status SELESAI_DITERUSKAN /
// DIBATALKAN tidak dihitung sebagai pekerjaan selesai.
import 'package:flutter_test/flutter_test.dart';
import 'package:mobile/features/posko/data/p0_source.dart';
import 'package:mobile/features/posko/data/posko_ops_source.dart';
import 'package:mobile/features/role_home/team_day_summary.dart';
import 'package:mobile/features/work_orders/data/work_order_read_api.dart';
import 'package:mobile/features/work_orders/data/work_order_source.dart';
import 'package:mobile/features/work_orders/models/work_order.dart';
import 'package:mobile/shared/widgets/wo_status_chip.dart';

WorkOrderItem _wo(int n, {WoStatus status = WoStatus.ditugaskan}) =>
    WorkOrderItem(
      id: '01a1960d-ed3d-7000-8000-${n.toString().padLeft(12, '0')}',
      code: 'WO-ROW-20261024-${n.toString().padLeft(4, '0')}',
      status: status,
      workType: n.isEven ? 'PANGKAS' : 'RABAS',
      teamType: 'ROW',
      targetLabel: 'Pohon $n',
      feeder: 'REOG',
      section: '-',
      workDate: '2026-10-24',
    );

/// Source berhalaman dengan skrip per halaman (respons server tiruan).
class _PagedSource implements WorkOrderSource {
  _PagedSource(this.pages, {this.failPage, this.cachedAt});

  /// Halaman → (WO, total server saat halaman itu diminta).
  final Map<int, (List<WorkOrderItem>, int)> pages;
  final int? failPage;
  final DateTime? cachedAt;
  final requested = <int>[];

  @override
  Future<WorkOrderPage> day(String workDate, {int page = 1}) async {
    requested.add(page);
    if (page == failPage) {
      throw const WorkOrderReadError('Server sibuk.', offline: true);
    }
    final (items, total) = pages[page]!;
    return WorkOrderPage(
      items: items,
      page: page,
      lastPage: cachedAt == null ? pages.length : 1,
      total: total,
      cachedAt: cachedAt,
    );
  }

  @override
  Future<List<WorkOrderItem>> active() => throw UnimplementedError();
  @override
  Future<WorkOrderItem> detail(WorkOrderItem item) =>
      throw UnimplementedError();
  @override
  Future<WorkOrderPage> feed(WoFeedScope scope, {int page = 1}) =>
      throw UnimplementedError();
  @override
  Future<List<WorkOrderItem>> history() => throw UnimplementedError();
}

List<WorkOrderItem> _range(int from, int to) => [
  for (var n = from; n <= to; n++) _wo(n),
];

void main() {
  group('loadTeamDay (pagination 50 WO)', () {
    test('semua halaman dimuat: total sesuai server, lengkap', () async {
      final source = _PagedSource({
        1: (_range(1, 50), 120),
        2: (_range(51, 100), 120),
        3: (_range(101, 120), 120),
      });
      final load = await loadTeamDay(source, '2026-10-24');
      expect(source.requested, [1, 2, 3]);
      expect(load.items, hasLength(120));
      expect(load.serverTotal, 120);
      expect(load.complete, isTrue);
      expect(load.incompleteReason, isNull);
    });

    test('WO bergeser antar halaman: tidak dihitung dua kali, ditandai '
        'berubah', () async {
      final source = _PagedSource({
        1: (_range(1, 50), 60),
        // WO 50 muncul lagi karena data bergeser; WO 51 hilang.
        2: (_range(50, 50) + _range(52, 60), 60),
      });
      final load = await loadTeamDay(source, '2026-10-24');
      expect(load.items, hasLength(59));
      expect(load.items.map((wo) => wo.id).toSet(), hasLength(59));
      expect(load.complete, isFalse);
      expect(load.incompleteReason, contains('Data berubah saat dimuat'));
    });

    test('total berubah di tengah pemuatan: tidak diklaim lengkap', () async {
      final source = _PagedSource({
        1: (_range(1, 50), 60),
        2: (_range(51, 60), 61),
      });
      final load = await loadTeamDay(source, '2026-10-24');
      expect(load.complete, isFalse);
    });

    test('halaman lanjutan gagal: halaman yang termuat tetap, belum '
        'lengkap', () async {
      final source = _PagedSource({
        1: (_range(1, 50), 120),
        2: (_range(51, 100), 120),
        3: (_range(101, 120), 120),
      }, failPage: 2);
      final load = await loadTeamDay(source, '2026-10-24');
      expect(source.requested, [1, 2]);
      expect(load.items, hasLength(50));
      expect(load.complete, isFalse);
      expect(load.incompleteReason, contains('Halaman 2 gagal dimuat'));
      expect(load.incompleteReason, contains('50 dari 120'));
    });

    test('halaman 1 gagal: galat diteruskan, bukan ringkasan kosong', () {
      final source = _PagedSource({1: (const [], 0)}, failPage: 1);
      expect(
        loadTeamDay(source, '2026-10-24'),
        throwsA(isA<WorkOrderReadError>()),
      );
    });

    test('batas halaman mencegah request berlebihan', () async {
      final source = _PagedSource({
        for (var p = 1; p <= 5; p++) p: (_range((p - 1) * 50 + 1, p * 50), 250),
      });
      final load = await loadTeamDay(source, '2026-10-24', maxPages: 2);
      expect(source.requested, [1, 2]);
      expect(load.items, hasLength(100));
      expect(load.complete, isFalse);
      expect(load.incompleteReason, contains('100 dari 250'));
    });

    test('offline (cache HP): tidak pernah diklaim lengkap', () async {
      final source = _PagedSource({
        1: (_range(1, 3), 3),
      }, cachedAt: DateTime.utc(2026, 10, 24, 1));
      final load = await loadTeamDay(source, '2026-10-24');
      expect(source.requested, [1]);
      expect(load.complete, isFalse);
      expect(load.cachedAt, DateTime.utc(2026, 10, 24, 1));
      expect(load.incompleteReason, contains('bukan total terbaru server'));
    });
  });

  test('TeamDaySummary: selesai, diteruskan, dibatalkan dipisah', () {
    final day = TeamDaySummary.of([
      _wo(1, status: WoStatus.selesai),
      _wo(2, status: WoStatus.selesaiDiteruskan),
      _wo(3, status: WoStatus.dibatalkan),
      _wo(4, status: WoStatus.menungguVerifikasi),
      _wo(5, status: WoStatus.rescheduleDiajukan),
    ]);
    expect(day.done, 1);
    expect(day.forwarded, 1);
    expect(day.cancelled, 1);
    expect(day.awaitingVerification, 1);
    expect(day.other, 1);
    expect(day.total, 5);
  });

  test('P0ShiftCount: dibatalkan/diteruskan dipisah dari total', () {
    P0Summary p0(int n, String stage, String status) => P0Summary.fromJson({
      'id': 'p0-$n',
      'code': 'P0-$n',
      'stage': stage,
      'work_order': {
        'id': '01a1960d-ed3d-7000-8000-00000000000$n',
        'status': status,
        'work_date': '2026-10-24',
        'shift_code': 'A',
      },
    });
    final count = P0ShiftCount.of(
      [
        p0(1, 'SELESAI', 'SELESAI'),
        p0(2, 'TIDAK_DILANJUTKAN', 'SELESAI_DITERUSKAN'),
        p0(3, 'TIDAK_DILANJUTKAN', 'DIBATALKAN'),
      ],
      operationalDate: '2026-10-24',
      shiftCode: 'A',
    );
    expect(count.total, 1);
    expect(count.done, 1);
    expect(count.notContinued, 2);
  });
}
