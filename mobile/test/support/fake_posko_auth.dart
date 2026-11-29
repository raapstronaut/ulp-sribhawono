import 'dart:async';

import 'package:mobile/features/auth/data/field_auth.dart';

import 'fake_work_orders.dart';

const _teamNames = {
  'POSKO': 'POSKO JABUNG',
  'HARSUS': 'Tim HARSUS ULP',
  'INSPEKSI': 'Tim INSPEKSI ULP',
  'ROW': 'Tim ROW ULP',
};

/// Sesi palsu seperti hasil login server untuk [role] (nilai API).
FieldSession fakeSession({
  String username = 'posko_jabung',
  String role = 'POSKO',
}) {
  final isPosko = role == 'POSKO';
  final team = {
    'id': 'team-$role',
    'name': _teamNames[role] ?? 'Tim $role',
    'role': role,
    'posko_id': isPosko ? 'test-posko' : null,
  };
  return FieldSession(
    token: 'fake-token-never-used-on-network',
    account: {'id': 1, 'username': username, 'role': role, 'team': team},
    bootstrap: {
      'team': team,
      'current_shift': testShift,
      'personnel': List.generate(8, (i) => {'id': '$i'}),
      'posko_crews': isPosko
          ? {
              'roster_complete': true,
              'rotation': {'configured': false},
              'crews': [
                {
                  'number': 1,
                  'label': 'Tim 1 - Petugas A & Petugas B',
                  'is_complete': true,
                },
              ],
            }
          : null,
    },
  );
}

/// Auth palsu. [role] meniru role yang dikirim server untuk akun tersebut.
/// [pending] membuat login menunggu sampai di-complete (untuk tes loading).
class FakePoskoAuth implements FieldAuth {
  FakePoskoAuth({this.shouldFail = false, this.role = 'POSKO', this.pending});

  final bool shouldFail;
  final String role;
  final Completer<void>? pending;
  int loginCalls = 0;
  int logoutCalls = 0;

  @override
  Future<FieldSession> login(String username, String password) async {
    loginCalls++;
    await pending?.future;
    if (shouldFail) {
      throw const FieldAuthError('Username atau kata sandi salah.');
    }
    return fakeSession(username: username, role: role);
  }

  @override
  Future<void> logout(FieldSession session) async => logoutCalls++;
}
