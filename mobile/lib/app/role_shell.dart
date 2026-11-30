import 'package:flutter/material.dart';

import 'package:mobile/app/app_scope.dart';
import 'package:mobile/app/role_menu.dart';
import 'package:mobile/features/auth/data/field_auth.dart';
import 'package:mobile/features/auth/screens/posko_session_screen.dart';
import 'package:mobile/features/posko/home/beranda_data.dart';
import 'package:mobile/features/posko/home/beranda_screen.dart';
import 'package:mobile/features/role_home/team_home_screen.dart';
import 'package:mobile/features/work_orders/data/work_order_source.dart';
import 'package:mobile/features/work_orders/screens/daftar_wo_screen.dart';
import 'package:mobile/shared/widgets/app_bottom_nav.dart';
import 'package:mobile/shared/widgets/feature_pending.dart';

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

class RoleShellState extends State<RoleShell> {
  late final FieldRole _role = widget.session.role!;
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
  }

  @override
  void dispose() {
    _sync.stop();
    super.dispose();
  }

  WorkOrderSource get _workOrders {
    // Pengaman kedua selain menu: role tanpa tab WO tidak mendapat repository.
    if (!_tabs.any((tab) => tab.usesWorkOrders)) {
      throw StateError('Role ${_role.apiValue} tidak boleh mengakses WO.');
    }
    return _source ??=
        widget.source ??
        AppScope.of(context).workOrdersFor(widget.session.token);
  }

  /// Pindah ke [tab] bila ada di menu role ini.
  void select(RoleTab tab) {
    final index = _tabs.indexOf(tab);
    if (index < 0) return;
    setState(() {
      _index = index;
      _built.add(index);
    });
  }

  String get _shiftSubtitle {
    final shift = CurrentShift.fromBootstrap(widget.session.bootstrap);
    return shift == null
        ? widget.session.teamName
        : 'Shift ${shift.code} · ${shift.dateLabel}';
  }

  Widget _page(RoleTab tab) => switch (tab) {
    RoleTab.beranda when _role == FieldRole.posko => BerandaScreen(
      session: widget.session,
      auth: widget.auth,
      source: _workOrders,
      onOpenWorkOrders: () => select(RoleTab.workOrder),
      onOpenPasila: () => select(RoleTab.pasila),
      onOpenP0: () => select(RoleTab.p0),
    ),
    RoleTab.beranda => TeamHomeScreen(
      session: widget.session,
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
      title: 'Pekerjaan',
      subtitle: widget.session.teamName,
      scope: WoListScope.active,
      showBack: false,
    ),
    RoleTab.histori => DaftarWoScreen(
      source: _workOrders,
      title: 'Histori',
      subtitle: widget.session.teamName,
      scope: WoListScope.history,
      showBack: false,
    ),
    RoleTab.pasila => FeaturePendingTab(
      title: 'PASILA',
      subtitle: _shiftSubtitle,
      icon: RoleTab.pasila.icon,
      description:
          'Sesi PASILA dibuat server di awal shift. Pencatatan temuan per '
          'titik, laporan nihil, dan penutupan sesi sedang disiapkan.',
    ),
    RoleTab.p0 => FeaturePendingTab(
      title: 'P0',
      subtitle: _shiftSubtitle,
      icon: RoleTab.p0.icon,
      description:
          'P0 yang sudah disetujui Admin akan tampil di sini dan dikerjakan '
          'seperti WO. Halaman ini sedang disiapkan.',
    ),
    RoleTab.inspeksi => FeaturePendingTab(
      title: 'Inspeksi',
      subtitle: widget.session.teamName,
      icon: RoleTab.inspeksi.icon,
      description:
          'Form kunjungan (dengan temuan atau Tidak Ada Temuan) sedang '
          'disiapkan.',
    ),
    RoleTab.historiTemuan => FeaturePendingTab(
      title: 'Histori temuan',
      subtitle: widget.session.teamName,
      icon: RoleTab.historiTemuan.icon,
      description:
          'Riwayat kunjungan dan status validasi temuan oleh Admin sedang '
          'disiapkan.',
    ),
    RoleTab.profil => PoskoSessionScreen(
      session: widget.session,
      auth: widget.auth,
    ),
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
