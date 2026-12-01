// Regression review C7 dan progres parsial:
// - Shift/tanggal operasional berganti saat aplikasi tetap terbuka atau
//   kembali dari background: bootstrap diperbarui lewat kontrak auth yang
//   sama (`me` + `bootstrap`), dashboard memuat tanggal baru dari server.
//   HP tidak menghitung shift sendiri.
// - Offline: sesi lama tetap dipakai, waktu unduh data shift ditampilkan.
// - Token tidak berlaku saat pembaruan: kembali ke Login.
// - Dashboard harian dan progres P0 tidak mengklaim data parsial sebagai
//   total.
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:mobile/app/app_scope.dart';
import 'package:mobile/app/role_shell.dart';
import 'package:mobile/core/storage/session_store.dart';
import 'package:mobile/core/theme/app_theme.dart';
import 'package:mobile/features/auth/data/field_auth.dart';
import 'package:mobile/features/auth/screens/login_screen.dart';
import 'package:mobile/features/posko/data/p0_source.dart';
import 'package:mobile/features/posko/data/posko_ops_source.dart';
import 'package:mobile/features/posko/home/p0_screen.dart';
import 'package:mobile/features/role_home/team_home_screen.dart';
import 'package:mobile/features/work_orders/data/work_order_read_api.dart';
import 'package:mobile/features/work_orders/models/work_order.dart';
import 'package:mobile/shared/widgets/wo_status_chip.dart';

import '../support/fake_posko_auth.dart';
import '../support/fake_work_orders.dart';

WorkOrderItem _rowWo(int n, String date, {WoStatus? status}) => WorkOrderItem(
  id: '01a1960d-ed3d-7000-8000-${n.toString().padLeft(12, '0')}',
  code: 'WO-ROW-${date.replaceAll('-', '')}-000$n',
  status: status ?? WoStatus.ditugaskan,
  workType: 'PANGKAS',
  teamType: 'ROW',
  targetLabel: 'Pohon $n',
  feeder: 'REOG',
  section: '-',
  workDate: date,
);

class _P0Pages implements P0Source {
  _P0Pages(this.items, {this.lastPage = 1});

  final List<P0Summary> items;
  final int lastPage;

  @override
  Future<P0Page> page({int page = 1}) async =>
      P0Page(items: items, page: page, lastPage: lastPage);
}

P0Summary _p0(int n, String stage, String status) => P0Summary.fromJson({
  'id': 'p0-$n',
  'code': 'P0-20261024-A-JABUNG-0$n',
  'stage': stage,
  'pasila_session': {'id': 'x', 'code': 'PSL-20261024-A-JABUNG'},
  'work_order': {
    'id': '01a1960e-5397-4000-8000-00000000000$n',
    'status': status,
    'work_date': '2026-10-24',
    'shift_code': 'A',
  },
});

void main() {
  Future<(FakeWorkOrderSource, MemorySessionStore)> pumpRowShell(
    WidgetTester tester, {
    required FakePoskoAuth auth,
    FakeWorkOrderSource? source,
  }) async {
    tester.view.devicePixelRatio = 1;
    tester.view.physicalSize = const Size(420, 1600);
    addTearDown(tester.view.reset);
    final work =
        source ??
        FakeWorkOrderSource(
          active: [_rowWo(1, '2026-10-24'), _rowWo(2, '2026-10-25')],
          history: const [],
        );
    final session = fakeSession(role: 'ROW');
    final sessions = MemorySessionStore();
    await tester.runAsync(() => sessions.save(session.toJson()));
    await tester.pumpWidget(
      AppScope(
        services: AppServices(
          auth: auth,
          sessions: sessions,
          workOrdersFor: (_) => work,
        ),
        child: MaterialApp(
          theme: AppTheme.light(),
          home: RoleShell(session: session, auth: auth, source: work),
        ),
      ),
    );
    await tester.pumpAndSettle();
    return (work, sessions);
  }

  Future<void> refresh(WidgetTester tester) async {
    final shell = tester.state<RoleShellState>(find.byType(RoleShell));
    await tester.runAsync(() => shell.refreshSession(force: true));
    await tester.pumpAndSettle();
  }

  testWidgets('shift berganti: bootstrap baru dari server, dashboard memuat '
      'tanggal operasional baru', (tester) async {
    final auth = FakePoskoAuth(role: 'ROW');
    final (work, sessions) = await pumpRowShell(tester, auth: auth);
    expect(work.daysRequested, ['2026-10-24:1']);
    expect(find.text('Pohon 1'), findsWidgets);

    // Server: shift C sudah lewat 08.00 → tanggal operasional 25 Okt.
    auth.refreshedBootstrap = {
      ...fakeSession(role: 'ROW').bootstrap,
      'current_shift': {...testShift, 'operational_date': '2026-10-25'},
    };
    await refresh(tester);

    expect(auth.refreshCalls, 1);
    expect(work.daysRequested.last, '2026-10-25:1');
    expect(find.textContaining('25 OKT'), findsWidgets);
    // Sesi tersimpan ikut diperbarui (dipakai saat aplikasi dibuka lagi).
    final stored = await tester.runAsync(sessions.read);
    expect(
      (stored!['bootstrap'] as Map)['current_shift']['operational_date'],
      '2026-10-25',
    );
    expect(find.textContaining('Data shift dari server'), findsOneWidget);
  });

  testWidgets('pembaruan dibatasi: tanpa paksa, tidak memanggil server '
      'berulang dalam 1 menit', (tester) async {
    final auth = FakePoskoAuth(role: 'ROW');
    await pumpRowShell(tester, auth: auth);
    final shell = tester.state<RoleShellState>(find.byType(RoleShell));
    await tester.runAsync(() => shell.refreshSession());
    shell.didChangeAppLifecycleState(AppLifecycleState.resumed);
    await tester.pumpAndSettle();
    expect(auth.refreshCalls, 0);
  });

  testWidgets('offline saat shift berganti: sesi lama tetap dipakai', (
    tester,
  ) async {
    final auth = FakePoskoAuth(
      role: 'ROW',
      refreshFailure: FieldAuthFailure.network,
    );
    final (work, _) = await pumpRowShell(tester, auth: auth);
    await refresh(tester);

    expect(auth.refreshCalls, 1);
    expect(find.byType(LoginScreen), findsNothing);
    expect(work.daysRequested, ['2026-10-24:1']);
    final shell = tester.state<RoleShellState>(find.byType(RoleShell));
    expect(shell.session.bootstrap['current_shift'], testShift);
  });

  testWidgets('token tidak berlaku saat pembaruan: kembali ke Login', (
    tester,
  ) async {
    final auth = FakePoskoAuth(
      role: 'ROW',
      refreshFailure: FieldAuthFailure.invalidToken,
    );
    final (_, sessions) = await pumpRowShell(tester, auth: auth);
    await refresh(tester);

    expect(find.byType(LoginScreen), findsOneWidget);
    expect(find.text('Sesi berakhir. Silakan login ulang.'), findsOneWidget);
    expect(await tester.runAsync(sessions.read), isNull);
  });

  testWidgets('dashboard harian: halaman lanjutan gagal → ditandai belum '
      'lengkap, bukan total', (tester) async {
    final source = FakeWorkOrderSource(
      active: [for (var n = 1; n <= 3; n++) _rowWo(n, '2026-10-24')],
      history: const [],
      pageSize: 2,
      failMorePages: const WorkOrderReadError('Server sibuk.'),
    );
    await tester.pumpWidget(
      MaterialApp(
        theme: AppTheme.light(),
        home: TeamHomeScreen(
          session: fakeSession(role: 'ROW'),
          role: FieldRole.row,
          source: source,
          onOpenWork: () {},
        ),
      ),
    );
    await tester.pumpAndSettle();
    expect(find.textContaining('Data belum lengkap'), findsOneWidget);
    expect(find.textContaining('Baru 2 dari 3 WO'), findsOneWidget);
    expect(
      find.textContaining('Sebagian data: 2 WO yang termuat'),
      findsOneWidget,
    );
    expect(find.textContaining('Total 2 WO hari ini'), findsNothing);
  });

  testWidgets('dashboard harian: diteruskan dan dibatalkan tidak dihitung '
      'selesai', (tester) async {
    final source = FakeWorkOrderSource(
      active: const [],
      history: [
        _rowWo(1, '2026-10-24', status: WoStatus.selesai),
        _rowWo(2, '2026-10-24', status: WoStatus.selesaiDiteruskan),
        _rowWo(3, '2026-10-24', status: WoStatus.dibatalkan),
      ],
    );
    await tester.pumpWidget(
      MaterialApp(
        theme: AppTheme.light(),
        home: TeamHomeScreen(
          session: fakeSession(role: 'ROW'),
          role: FieldRole.row,
          source: source,
          onOpenWork: () {},
        ),
      ),
    );
    await tester.pumpAndSettle();
    expect(
      find.text('1 diteruskan ke tim lain · 1 dibatalkan'),
      findsOneWidget,
    );
    expect(find.textContaining('Total 3 WO hari ini'), findsOneWidget);
  });

  group('progres P0', () {
    Future<void> pumpP0(WidgetTester tester, P0Source source) async {
      tester.view.devicePixelRatio = 1;
      tester.view.physicalSize = const Size(420, 1600);
      addTearDown(tester.view.reset);
      await tester.pumpWidget(
        MaterialApp(
          theme: AppTheme.light(),
          home: P0Screen(
            session: fakeSession(),
            source: source,
            workOrders: FakeWorkOrderSource(),
          ),
        ),
      );
      await tester.pumpAndSettle();
    }

    testWidgets('halaman /p0 belum habis: angka ditandai data termuat', (
      tester,
    ) async {
      await pumpP0(
        tester,
        _P0Pages([
          _p0(1, 'SELESAI', 'SELESAI'),
          _p0(2, 'AKTIF', 'DIKERJAKAN'),
        ], lastPage: 3),
      );
      expect(find.text('1/2 selesai (data termuat)'), findsOneWidget);
      expect(find.textContaining('halaman 1 dari 3'), findsOneWidget);
      expect(
        find.text('Jumlah per kelompok dari P0 yang sudah dimuat di HP.'),
        findsOneWidget,
      );
    });

    testWidgets('semua halaman termuat: tanpa penanda parsial; batal/'
        'diteruskan dipisah', (tester) async {
      await pumpP0(
        tester,
        _P0Pages([
          _p0(1, 'SELESAI', 'SELESAI'),
          _p0(2, 'TIDAK_DILANJUTKAN', 'SELESAI_DITERUSKAN'),
        ]),
      );
      expect(find.text('1/1 selesai'), findsOneWidget);
      expect(find.textContaining('data termuat'), findsNothing);
      expect(
        find.text('1 WO P0 dibatalkan/diteruskan (tidak dihitung).'),
        findsOneWidget,
      );
    });
  });
}
