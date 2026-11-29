import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:mobile/features/reports/screens/work_report_screen.dart';
import 'package:mobile/models/work_order.dart';
import 'package:mobile/screens/detail_wo_screen.dart';
import 'package:mobile/services/work_order_read_api.dart';
import 'package:mobile/theme/app_theme.dart';
import 'package:mobile/widgets/wo_status_chip.dart';

import 'support/fake_work_orders.dart';

final activeWo = sampleActive.firstWhere((wo) => wo.targetLabel == 'JP-045');
final finishedWo = sampleHistory.firstWhere((wo) => wo.targetLabel == 'JP-041');

Future<void> pumpDetail(
  WidgetTester tester,
  WorkOrderItem item, {
  FakeWorkOrderSource? source,
  Future<bool> Function(Uri uri)? openUrl,
  Size size = const Size(360, 1600),
}) async {
  tester.view.devicePixelRatio = 1;
  tester.view.physicalSize = size;
  addTearDown(tester.view.reset);
  await tester.pumpWidget(
    MaterialApp(
      theme: AppTheme.light(),
      home: DetailWoScreen(
        item: item,
        source: source ?? FakeWorkOrderSource(),
        openUrl: openUrl ?? (_) async => true,
      ),
    ),
  );
  await tester.pumpAndSettle();
}

void main() {
  testWidgets('menampilkan data WO dan riwayat dari server', (tester) async {
    await pumpDetail(tester, activeWo);

    expect(find.text('WO-APKUK-20261024-0003'), findsOneWidget);
    expect(find.text('Tiang JP-045'), findsOneWidget);
    expect(find.text('Shift A · Urutan 1'), findsOneWidget);
    expect(find.text('JAIPONG'), findsOneWidget);
    expect(find.text('REC JABO'), findsOneWidget);
    expect(find.text('Sabtu, 24 Okt'), findsOneWidget);
    expect(find.text('16:00 WIB'), findsOneWidget);
    expect(find.text('Laporan terakhir: terpasang 2 bh'), findsOneWidget);
    expect(find.text('-5.21099, 105.46007'), findsOneWidget);
    expect(find.text('Laporan selesai'), findsOneWidget);
    expect(find.text('Ditugaskan'), findsOneWidget);
  });

  testWidgets('galat riwayat tidak menyembunyikan ringkasan WO', (
    tester,
  ) async {
    await pumpDetail(
      tester,
      activeWo,
      source: FakeWorkOrderSource(
        error: 'Data tidak tersedia untuk akun POSKO ini.',
      ),
    );

    expect(find.text('Tiang JP-045'), findsOneWidget);
    expect(
      find.text('Data tidak tersedia untuk akun POSKO ini.'),
      findsOneWidget,
    );
  });

  testWidgets('WO terlambat tampil dengan status Terlambat', (tester) async {
    const late = WorkOrderItem(
      id: '00000000-0000-4000-8000-000000000009',
      code: 'WO-APKUK-20261023-0009',
      status: WoStatus.ditugaskan,
      workType: 'PEMASANGAN_APKUK',
      targetLabel: 'JP-099',
      feeder: 'JAIPONG',
      section: 'REC JABO',
      isOverdue: true,
    );
    await pumpDetail(tester, late);

    expect(find.text('Terlambat'), findsOneWidget);
    expect(find.text('Belum ada koordinat'), findsOneWidget);
  });

  testWidgets('buka Google Maps memakai koordinat tiang', (tester) async {
    Uri? opened;
    await pumpDetail(
      tester,
      activeWo,
      openUrl: (uri) async {
        opened = uri;
        return true;
      },
    );

    await tester.tap(find.text('Buka Google Maps'));
    await tester.pump();

    expect(opened?.host, 'www.google.com');
    expect(opened?.path, '/maps/search/');
    expect(opened?.queryParameters['api'], '1');
    expect(opened?.queryParameters['query'], '-5.21099,105.46007');
  });

  testWidgets('memberi tahu bila Google Maps gagal dibuka', (tester) async {
    await pumpDetail(tester, activeWo, openUrl: (_) async => false);

    await tester.tap(find.text('Buka Google Maps'));
    await tester.pump();
    await tester.pump();

    expect(find.text('Google Maps tidak dapat dibuka'), findsOneWidget);
  });

  testWidgets('tetap aman bila Android menolak membuka tautan', (tester) async {
    await pumpDetail(
      tester,
      activeWo,
      openUrl: (_) async => throw PlatformException(code: 'ACTIVITY_NOT_FOUND'),
    );

    await tester.tap(find.text('Buka Google Maps'));
    await tester.pump();
    await tester.pump();

    expect(find.text('Google Maps tidak dapat dibuka'), findsOneWidget);
  });

  testWidgets('salin koordinat ke clipboard', (tester) async {
    String? copied;
    tester.binding.defaultBinaryMessenger.setMockMethodCallHandler(
      SystemChannels.platform,
      (call) async {
        if (call.method == 'Clipboard.setData') {
          copied = (call.arguments as Map)['text'] as String;
        }
        return null;
      },
    );
    addTearDown(
      () => tester.binding.defaultBinaryMessenger.setMockMethodCallHandler(
        SystemChannels.platform,
        null,
      ),
    );
    await pumpDetail(tester, activeWo);

    await tester.tap(find.byTooltip('Salin koordinat'));
    await tester.pump();
    await tester.pump();

    expect(copied, '-5.21099, 105.46007');
    expect(find.text('Koordinat disalin'), findsOneWidget);
  });

  testWidgets('WO aktif punya tiga tindakan', (tester) async {
    await pumpDetail(tester, activeWo);

    expect(find.text('Laporkan selesai'), findsOneWidget);
    expect(find.text('Reschedule'), findsOneWidget);
    expect(find.text('Sudah lengkap'), findsOneWidget);

    await tester.tap(find.text('Laporkan selesai'));
    await tester.pump();
    await tester.pump(const Duration(milliseconds: 500));
    final form = tester.widget<WorkReportScreen>(find.byType(WorkReportScreen));
    expect(form.reportType, 'PEMASANGAN_SELESAI');
  });

  testWidgets('Sudah lengkap membuka form foto bukti', (tester) async {
    await pumpDetail(tester, activeWo);

    await tester.tap(find.text('Sudah lengkap'));
    await tester.pump();
    await tester.pump(const Duration(milliseconds: 500));
    final form = tester.widget<WorkReportScreen>(find.byType(WorkReportScreen));
    expect(form.reportType, 'TEMUAN_SUDAH_LENGKAP');
  });

  testWidgets('WO selesai tidak punya tindakan', (tester) async {
    await pumpDetail(tester, finishedWo);

    expect(find.text('Laporkan selesai'), findsNothing);
    expect(find.text('Reschedule'), findsNothing);
    expect(find.text('Sudah lengkap'), findsNothing);
  });

  testWidgets('tidak overflow pada HP kecil', (tester) async {
    await pumpDetail(tester, activeWo, size: const Size(320, 568));

    expect(tester.takeException(), isNull);
  });

  test('status dan riwayat dibaca dari respons API', () {
    final detail = LiveWorkOrderDetail.fromJson({
      'id': '00000000-0000-4000-8000-000000000001',
      'code': 'WO-APKUK-20261029-0001',
      'team_type': 'POSKO',
      'work_type': 'PEMASANGAN_APKUK',
      'status': 'SELESAI',
      'status_label': 'Selesai',
      'is_overdue': false,
      'work_date': '2026-10-29',
      'shift_code': 'A',
      'due_at': '2026-10-29T09:00:00+00:00',
      'penyulang': {'name': 'REOG'},
      'section_name': 'LBSM GUNUNG MAS',
      'target': {
        'label': 'F.REOG.700001',
        'latitude': -5.2,
        'longitude': 105.7,
        'apkuk_target_quantity': 3,
      },
      'report_types': ['PEMASANGAN_SELESAI'],
      'reports': [
        {
          'report_type': 'PEMASANGAN_SELESAI',
          'verification_status': 'TIDAK_PERLU',
          'installed_quantity': 3,
          'occurred_at': '2026-10-29T02:48:00+00:00',
          'personnel': ['Budi Posko'],
        },
      ],
      'reschedules': [],
      'escalations': [],
      'issues': [],
    });

    final item = WorkOrderItem.fromDetail(detail);

    expect(item.status, WoStatus.selesai);
    expect(item.isClosed, isTrue);
    expect(item.canAct, isFalse);
    expect(item.title, 'Tiang F.REOG.700001');
    expect(item.targetQuantity, 3);
    expect(item.lastInstalled, 3);
    // 09:00 UTC = 16:00 WIB.
    expect(item.dueAt, DateTime.utc(2026, 10, 29, 16));
    expect(item.history.first.title, 'Laporan selesai');
    expect(
      item.history.first.detail,
      '29 Okt · 09:48 · Terpasang 3 bh · Budi Posko',
    );
    expect(item.history.last.title, 'Ditugaskan');
  });
}
