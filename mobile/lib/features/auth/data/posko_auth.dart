import 'package:http/http.dart' as http;

import 'package:mobile/core/api/api_client.dart';

class PoskoAuthError implements Exception {
  const PoskoAuthError(this.message);
  final String message;
  @override
  String toString() => message;
}

class PoskoSession {
  const PoskoSession({
    required this.token,
    required this.account,
    required this.bootstrap,
  });

  /// Kebalikan dari [toJson], untuk memulihkan sesi dari `SessionStore`.
  static PoskoSession? fromJson(Map<String, dynamic>? json) {
    if (json == null) return null;
    final token = json['token'];
    final account = json['account'];
    final bootstrap = json['bootstrap'];
    if (token is! String || account is! Map || bootstrap is! Map) return null;
    return PoskoSession(
      token: token,
      account: Map<String, dynamic>.from(account),
      bootstrap: Map<String, dynamic>.from(bootstrap),
    );
  }

  // Token never printed. Persist only through SessionStore (encrypted in Tahap 2).
  final String token;
  final Map<String, dynamic> account;
  final Map<String, dynamic> bootstrap;

  Map<String, dynamic> toJson() => {
    'token': token,
    'account': account,
    'bootstrap': bootstrap,
  };

  String get username => (account['username'] ?? '-').toString();
  String get teamName {
    final team = bootstrap['team'];
    if (team is Map) return (team['name'] ?? '-').toString();
    return '-';
  }

  int get personnelCount {
    final members = bootstrap['personnel'];
    return members is List ? members.length : 0;
  }

  bool get rosterComplete {
    final roster = bootstrap['posko_crews'];
    return roster is Map && roster['roster_complete'] == true;
  }

  bool get rotationConfigured {
    final roster = bootstrap['posko_crews'];
    if (roster is! Map) return false;
    final rotation = roster['rotation'];
    return rotation is Map && rotation['configured'] == true;
  }

  List<Map<String, dynamic>> get crews {
    final roster = bootstrap['posko_crews'];
    if (roster is! Map || roster['crews'] is! List) return [];
    return (roster['crews'] as List).whereType<Map<String, dynamic>>().toList(
      growable: false,
    );
  }
}

abstract class PoskoAuth {
  Future<PoskoSession> login(String username, String password);
  Future<void> logout(PoskoSession session);
}

/// Login nyata ke Laravel: `auth/login` → `me` → `bootstrap`, lewat [ApiClient].
/// Token hanya dipegang [PoskoSession]; tidak pernah dicetak ke log.
class HttpPoskoAuth implements PoskoAuth {
  HttpPoskoAuth({http.Client? client, String? baseUrl, ApiClient? api})
    : _api = api ?? ApiClient(client: client, baseUrl: baseUrl);

  final ApiClient _api;

  /// Satu panggilan API, galatnya diterjemahkan menjadi [PoskoAuthError].
  Future<Map<String, dynamic>> _call(
    Future<ApiEnvelope<Map<String, dynamic>>> Function() request, {
    bool isLogin = false,
  }) async {
    try {
      return (await request()).data;
    } on ApiHttpException catch (e) {
      throw PoskoAuthError(switch (e.kind) {
        // Kontrak: kredensial salah = 422 errors.username; 401 dijaga juga.
        ApiErrorKind.unauthorized when isLogin =>
          'Username atau kata sandi salah.',
        ApiErrorKind.unauthorized => 'Sesi tidak valid. Silakan login ulang.',
        _ => e.firstError,
      });
    } on ApiConnectionException {
      throw const PoskoAuthError(
        'Koneksi Laravel gagal. Periksa server, jaringan, dan jika lewat browser, pengaturan CORS.',
      );
    } on ApiFormatException {
      throw const PoskoAuthError('Respons API tidak memiliki data yang valid.');
    } on ApiException catch (e) {
      // Konfigurasi alamat dan timeout: pesan bawaan client.
      throw PoskoAuthError(e.message);
    } on PoskoAuthError {
      rethrow;
    } on Exception {
      throw const PoskoAuthError(
        'Koneksi API gagal. Periksa konfigurasi server.',
      );
    }
  }

  Future<void> _revoke(String token) async {
    try {
      await _call(
        () => _api.post('auth/logout', token: token, parse: asJsonObject),
      );
    } on Exception {
      // Best effort: server may be unavailable. Never log or display the token.
    }
  }

  @override
  Future<PoskoSession> login(String username, String password) async {
    final login = await _call(
      () => _api.post(
        'auth/login',
        json: {
          'username': username.trim(),
          'password': password,
          'device_name': 'ULP-Sribhawono-Flutter',
        },
        parse: asJsonObject,
      ),
      isLogin: true,
    );
    final token = login['token'];
    if (token is! String || token.isEmpty) {
      throw const PoskoAuthError('Token login tidak ditemukan.');
    }

    try {
      final account = login['account'];
      if (account is! Map<String, dynamic> || account['role'] != 'POSKO') {
        throw const PoskoAuthError('Aplikasi uji ini khusus akun POSKO.');
      }
      final team = account['team'];
      if (team is! Map || team['posko_id'] == null) {
        throw const PoskoAuthError('Akun belum terhubung ke POSKO yang valid.');
      }

      final me = await _call(
        () => _api.get('me', token: token, parse: asJsonObject),
      );
      if (me['role'] != 'POSKO' || me['id'] != account['id']) {
        throw const PoskoAuthError('Identitas akun tidak cocok dengan server.');
      }
      final bootstrap = await _call(
        () => _api.get('bootstrap', token: token, parse: asJsonObject),
      );
      final bootstrapTeam = bootstrap['team'];
      if (bootstrapTeam is! Map || bootstrapTeam['id'] != team['id']) {
        throw const PoskoAuthError(
          'Data tim awal tidak cocok dengan akun login.',
        );
      }
      return PoskoSession(token: token, account: me, bootstrap: bootstrap);
    } on Exception {
      await _revoke(token);
      rethrow;
    }
  }

  @override
  Future<void> logout(PoskoSession session) async {
    await _call(
      () => _api.post('auth/logout', token: session.token, parse: asJsonObject),
    );
  }
}
