import 'package:flutter/widgets.dart';

import 'package:mobile/features/auth/data/field_auth.dart';
import 'package:mobile/features/posko/home/beranda_screen.dart';
import 'package:mobile/features/role_home/role_home_pending_screen.dart';

/// Beranda sesuai role dari server (`FieldSession.role`).
///
/// Satu-satunya tempat pemetaan role → layar, supaya menambah beranda role
/// baru cukup mengubah file ini.
Widget homeForSession(FieldSession session, FieldAuth auth) {
  final role = session.role;
  if (role == null) {
    // HttpFieldAuth tidak pernah menghasilkan sesi tanpa role sah.
    throw StateError('Sesi tanpa role lapangan yang sah.');
  }
  return switch (role) {
    FieldRole.posko => BerandaScreen(session: session, auth: auth),
    FieldRole.harsus || FieldRole.inspeksi || FieldRole.row =>
      RoleHomePendingScreen(session: session, auth: auth, role: role),
  };
}
