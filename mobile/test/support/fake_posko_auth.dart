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
  String token = 'fake-token-never-used-on-network',
  int id = 1,
}) {
  final isPosko = role == 'POSKO';
  final team = {
    'id': 'team-$role',
    'name': _teamNames[role] ?? 'Tim $role',
    'role': role,
    'posko_id': isPosko ? 'test-posko' : null,
  };
  return FieldSession(
    token: token,
    account: {'id': id, 'username': username, 'role': role, 'team': team},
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
  FakePoskoAuth({
    this.shouldFail = false,
    this.role = 'POSKO',
    this.pending,
    this.refreshFailure,
    this.logoutFailure,
    this.perUserToken = false,
    this.refreshedBootstrap,
  });

  /// Bila diisi, [refresh] mengembalikan bootstrap ini (mis. shift baru).
  Map<String, dynamic>? refreshedBootstrap;

  /// Token dan ID akun berbeda per username (untuk tes ganti akun).
  final bool perUserToken;

  final bool shouldFail;
  final String role;
  final Completer<void>? pending;

  /// Bila diisi, [refresh] (pemulihan sesi) gagal dengan penyebab ini.
  final FieldAuthFailure? refreshFailure;

  /// Bila diisi, [logout] gagal dengan penyebab ini.
  final FieldAuthFailure? logoutFailure;
  int loginCalls = 0;
  int logoutCalls = 0;
  int refreshCalls = 0;

  @override
  Future<FieldSession> refresh(FieldSession stored) async {
    refreshCalls++;
    final failure = refreshFailure;
    if (failure != null) {
      throw FieldAuthError(switch (failure) {
        FieldAuthFailure.accountDisabled => 'Akun tidak berhak memakai aplikasi lapangan atau sudah dinonaktifkan.',
        FieldAuthFailure.identityChanged => HttpFieldAuth.identityChanged,
        FieldAuthFailure.network => 'Koneksi Laravel gagal.',
        _ => 'Sesi tidak valid. Silakan login ulang.',
      }, failure: failure);
    }
    // Server mengirim data terbaru (mis. shift baru) dengan token yang sama.
    return FieldSession(
      token: stored.token,
      account: stored.account,
      bootstrap: refreshedBootstrap ?? {...stored.bootstrap, 'refreshed': true},
      bootstrapFetchedAt: DateTime.utc(2026, 10, 24, 9),
    );
  }

  @override
  Future<FieldSession> login(String username, String password) async {
    loginCalls++;
    await pending?.future;
    if (shouldFail) {
      throw const FieldAuthError('Username atau kata sandi salah.');
    }
    if (perUserToken) {
      return fakeSession(
        username: username,
        role: role,
        token: 'token-$username',
        id: username.hashCode,
      );
    }
    return fakeSession(username: username, role: role);
  }

  @override
  Future<void> logout(FieldSession session) async {
    logoutCalls++;
    final failure = logoutFailure;
    if (failure != null) {
      throw FieldAuthError('Logout gagal ($failure).', failure: failure);
    }
  }
}
