import 'package:flutter/widgets.dart';

import 'package:mobile/app/role_shell.dart';
import 'package:mobile/features/auth/data/field_auth.dart';

/// Layar utama setelah login atau pemulihan sesi: [RoleShell] dengan menu
/// sesuai role dari server (`FieldSession.role`, lihat `role_menu.dart`).
Widget homeForSession(FieldSession session, FieldAuth auth) {
  if (session.role == null) {
    // HttpFieldAuth tidak pernah menghasilkan sesi tanpa role sah.
    throw StateError('Sesi tanpa role lapangan yang sah.');
  }
  return RoleShell(session: session, auth: auth);
}
