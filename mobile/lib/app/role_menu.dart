import 'package:flutter/material.dart';

import 'package:mobile/features/auth/data/field_auth.dart';

/// Semua tab yang mungkin ada di aplikasi lapangan.
enum RoleTab {
  beranda('Beranda', Icons.home_rounded),
  workOrder('Work Order', Icons.format_list_bulleted_rounded),
  pasila('PASILA', Icons.travel_explore_rounded),
  p0('P0', Icons.priority_high_rounded),
  gangguan('Gangguan', Icons.bolt_rounded),
  pekerjaan('Pekerjaan', Icons.format_list_bulleted_rounded),
  histori('Histori', Icons.history_rounded),
  inspeksi('Inspeksi', Icons.fact_check_outlined),
  historiTemuan('Histori temuan', Icons.history_rounded),
  profil('Profil', Icons.person_outline_rounded);

  const RoleTab(this.label, this.icon);

  final String label;
  final IconData icon;

  /// Tab yang membaca Work Order (`work-feed`, `work-orders/{id}`).
  bool get usesWorkOrders =>
      this == workOrder || this == pekerjaan || this == histori;
}

/// Menu per role. **Satu-satunya** sumber hak menu di aplikasi; role berasal
/// dari server (`FieldSession.role`), tidak pernah dari pilihan pengguna.
///
/// Sesuai kontrak API:
/// - PASILA, P0, dan Laporan Gangguan hanya POSKO (endpoint `pasila`/`p0` menolak role lain 403).
/// - INSPEKSI tidak menerima WO (`FieldWorkScope`), jadi tanpa tab WO.
/// - HARSUS dan ROW memakai `work-feed` untuk Pekerjaan dan Histori.
List<RoleTab> menuFor(FieldRole role) => switch (role) {
  FieldRole.posko => const [
    RoleTab.beranda,
    RoleTab.workOrder,
    RoleTab.pasila,
    RoleTab.p0,
    RoleTab.gangguan,
    RoleTab.profil,
  ],
  FieldRole.row || FieldRole.harsus => const [
    RoleTab.beranda,
    RoleTab.pekerjaan,
    RoleTab.histori,
    RoleTab.profil,
  ],
  FieldRole.inspeksi => const [
    RoleTab.beranda,
    RoleTab.inspeksi,
    RoleTab.historiTemuan,
    RoleTab.profil,
  ],
};
