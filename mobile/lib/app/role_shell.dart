import 'dart:async';

import 'package:flutter/material.dart';

import 'package:mobile/app/app_scope.dart';
import 'package:mobile/app/role_menu.dart';
import 'package:mobile/features/auth/data/field_auth.dart';
import 'package:mobile/features/auth/data/session_manager.dart';
import 'package:mobile/features/auth/screens/login_screen.dart';
import 'package:mobile/features/auth/screens/posko_session_screen.dart';
import 'package:mobile/features/incidents/screens/incident_list_screen.dart';
import 'package:mobile/features/inspection/inspection_history_screen.dart';
import 'package:mobile/features/inspection/inspection_screen.dart';
import 'package:mobile/features/pasila/screens/pasila_screens.dart';
import 'package:mobile/features/posko/home/beranda_data.dart';
import 'package:mobile/features/posko/home/beranda_screen.dart';
import 'package:mobile/features/posko/home/p0_screen.dart';
import 'package:mobile/features/role_home/team_home_screen.dart';
import 'package:mobile/features/work_orders/data/work_order_source.dart';
import 'package:mobile/features/work_orders/screens/daftar_wo_screen.dart';
import 'package:mobile/shared/widgets/app_bottom_nav.dart';

/// Kerangka aplikasi setelah login: navigasi bawah sesuai role dari server
/// ([menuFor]) dan isi tiap tab.
///
/// - Tab hanya dibangun saat pertama dibuka; tab yang sudah dibuka
///   mempertahankan keadaannya (filter, posisi gulir).
/// - Repository WO hanya dibuat bila menu role memuat tab WO, jadi INSPEKSI
///   tidak pernah memanggil `work-feed`.
class RoleShell extends StatefulWidget {
  const RoleShell({
    super.key,
    required this.session,
    required this.auth,
    this.source,
  });

  final FieldSession session;
  final FieldAuth auth;

  /// Repository WO palsu untuk tes; bawaan dari [AppScope].
  final WorkOrderSource? source;

  @override
  State<RoleShell> createState() => RoleShellState();
}

class RoleShellState extends State<RoleShell> with WidgetsBindingObserver {
  late final FieldRole _role = widget.session.role!;

  /// Sesi terbaru. `bootstrap.current_shift` diperbarui dari server saat
  /// aplikasi kembali aktif dan berkala selama terbuka, karena shift dan
  /// tanggal operasional bisa berganti saat aplikasi tetap dibuka.
  late FieldSession _session = widget.session;
  Timer? _shiftTimer;
  DateTime? _lastRefresh;
  bool _refreshing = false;

  /// Jeda minimum antar-pembaruan sesi agar tidak membanjiri server.
  static const refreshMinInterval = Duration(minutes: 1);

  /// Pembaruan berkala selama aplikasi terbuka di depan.
  static const refreshPeriod = Duration(minutes: 15);

  /// Sesi yang sedang dipakai layar (tes).
  FieldSession get session => _session;
  late final List<RoleTab> _tabs = menuFor(_role);
  final Set<int> _built = {0};
  int _index = 0;
  WorkOrderSource? _source;

  /// Tab yang sedang terbuka.
  RoleTab get currentTab => _tabs[_index];

  late final _sync = AppScope.of(context).sync;

  @override
  void initState() {
    super.initState();
    // Setelah login: kirim antrean tertunda akun ini (laporan offline).
    _sync.start();
    WidgetsBinding.instance.addObserver(this);
    _lastRefresh = DateTime.now();
    _shiftTimer = Timer.periodic(refreshPeriod, (_) {
      final state = WidgetsBinding.instance.lifecycleState;
      if (state == null || state == AppLifecycleState.resumed) {
        refreshSession();
      }
    });
  }

  @override
  void dispose() {
    _shiftTimer?.cancel();
    WidgetsBinding.instance.removeObserver(this);
    _sync.stop();
    super.dispose();
  }

  @override
  void didChangeAppLifecycleState(AppLifecycleState state) {
    if (state == AppLifecycleState.resumed) refreshSession();
  }

  /// Memperbarui sesi dari server ([SessionManager.refresh]). Layar yang
  /// bergantung pada shift memuat ulang sendiri bila `current_shift`
  /// berubah. Offline: sesi lama tetap dipakai (layar menampilkan kapan
  /// data shift diunduh).
  Future<void> refreshSession({bool force = false}) async {
    final last = _lastRefresh;
    if (_refreshing ||
        (!force &&
            last != null &&
            DateTime.now().difference(last) < refreshMinInterval)) {
      return;
    }
    _refreshing = true;
    _lastRefresh = DateTime.now();
    try {
      final result = await AppScope.of(context)
          .sessionManager(widget.auth)
          .refresh(_session);
      if (!mounted) return;
      switch (result) {
        case SessionRestored(:final session, offline: false):
          setState(() => _session = session);
        case SessionRestored():
          break; // offline: tetap memakai sesi tersimpan
        case SessionEnded(:final message):
          // Tidak ditunggu: future rute baru selesai saat Login ditutup.
          unawaited(
            Navigator.of(context).pushAndRemoveUntil(
              MaterialPageRoute<void>(
                builder: (_) => LoginScreen(initialMessage: message),
              ),
              (_) => false,
            ),
          );
        case NoSession():
          break;
      }
    } on Object {
      // Penyimpanan sesi gagal dibaca/ditulis: coba lagi pada pemicu berikut.
    } finally {
      _refreshing = false;
    }
  }

  WorkOrderSource get _workOrders {
    // Pengaman kedua selain menu: role tanpa tab WO tidak mendapat repository.
    if (!_tabs.any((tab) => tab.usesWorkOrders)) {
      throw StateError('Role ${_role.apiValue} tidak boleh mengakses WO.');
    }
    return _source ??=
        widget.source ?? AppScope.of(context).workOrdersFor(_session);
  }

  /// Pindah ke [tab] bila ada di menu role ini.
  void select(RoleTab tab) {
    final index = _tabs.indexOf(tab);
    if (index < 0) return;
    setState(() {
      _index = index;
      _built.add(index);
    });
    // Flag server dapat berubah (WP-09A B4): bootstrap diperbarui saat
    // petugas berpindah tab, dibatasi oleh jeda minimum agar tidak membanjiri.
    unawaited(refreshSession());
  }

  String get _shiftSubtitle {
    final shift = CurrentShift.fromBootstrap(_session.bootstrap);
    return shift == null
        ? _session.teamName
        : 'Shift ${shift.code} · ${shift.dateLabel}';
  }

  Widget _page(RoleTab tab) => switch (tab) {
    RoleTab.beranda when _role == FieldRole.posko => BerandaScreen(
      session: _session,
      auth: widget.auth,
      source: _workOrders,
      onOpenWorkOrders: () => select(RoleTab.workOrder),
      onOpenPasila: () => select(RoleTab.pasila),
      onOpenP0: () => select(RoleTab.p0),
    ),
    RoleTab.beranda => TeamHomeScreen(
      session: _session,
      role: _role,
      source: _role == FieldRole.inspeksi ? null : _workOrders,
      onOpenWork: () => select(
        _role == FieldRole.inspeksi ? RoleTab.inspeksi : RoleTab.pekerjaan,
      ),
    ),
    RoleTab.workOrder => DaftarWoScreen(
      source: _workOrders,
      title: 'Work Order',
      subtitle: _shiftSubtitle,
      showBack: false,
    ),
    RoleTab.pekerjaan => DaftarWoScreen(
      source: _workOrders,
      title: _role == FieldRole.row ? 'Pekerjaan ROW' : 'Pekerjaan',
      subtitle: _role == FieldRole.row
          ? '${_session.teamName} · Vegetasi'
          : _session.teamName,
      scope: WoListScope.active,
      showBack: false,
    ),
    RoleTab.histori => DaftarWoScreen(
      source: _workOrders,
      title: _role == FieldRole.row ? 'Histori ROW' : 'Histori',
      subtitle: _session.teamName,
      scope: WoListScope.history,
      showBack: false,
    ),
    RoleTab.pasila => PasilaScreen(session: _session),
    RoleTab.p0 => P0Screen(session: _session, workOrders: _workOrders),
    RoleTab.gangguan => IncidentListScreen(session: _session),
    RoleTab.inspeksi => InspectionScreen(session: _session),
    RoleTab.historiTemuan => InspectionHistoryScreen(session: _session),
    RoleTab.profil => PoskoSessionScreen(session: _session, auth: widget.auth),
  };

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      body: IndexedStack(
        index: _index,
        children: [
          for (final (i, tab) in _tabs.indexed)
            _built.contains(i) ? _page(tab) : const SizedBox.shrink(),
        ],
      ),
      bottomNavigationBar: AppBottomNav(
        items: [
          for (final tab in _tabs) NavItem(label: tab.label, icon: tab.icon),
        ],
        currentIndex: _index,
        onSelected: (i) => select(_tabs[i]),
      ),
    );
  }
}
