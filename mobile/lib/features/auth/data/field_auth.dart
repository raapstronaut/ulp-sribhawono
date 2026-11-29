import 'package:http/http.dart' as http;

import 'package:mobile/core/api/api_client.dart';
import 'package:mobile/features/auth/data/field_role.dart';

export 'package:mobile/features/auth/data/field_role.dart';

/// Galat login/logout dengan pesan yang layak ditampilkan ke petugas.
class FieldAuthError implements Exception {
  const FieldAuthError(this.message);
  final String message;
  @override
  String toString() => message;
}

/// Sesi akun tim lapangan setelah login.
///
/// Role dan identitas tim diambil dari respons server (`me`, `bootstrap`),
/// bukan dari pilihan pengguna.
class FieldSession {
  const FieldSession({
    required this.token,
    required this.account,
    required this.bootstrap,
  });

  /// Kebalikan dari [toJson], untuk memulihkan sesi dari `SessionStore`.
  static FieldSession? fromJson(Map<String, dynamic>? json) {
    if (json == null) return null;
    final token = json['token'];
    final account = json['account'];
    final bootstrap = json['bootstrap'];
    if (token is! String || account is! Map || bootstrap is! Map) return null;
    return FieldSession(
      token: token,
      account: Map<String, dynamic>.from(account),
      bootstrap: Map<String, dynamic>.from(bootstrap),
    );
  }

  // Token never printed. Persist only through SessionStore (encrypted in Tahap 2).
  final String token;

  /// Data `GET /me` (sumber role yang dipercaya).
  final Map<String, dynamic> account;
  final Map<String, dynamic> bootstrap;

  Map<String, dynamic> toJson() => {
    'token': token,
    'account': account,
    'bootstrap': bootstrap,
  };

  /// Role dari server. `null` hanya bila data sesi rusak; [HttpFieldAuth]
  /// tidak pernah mengembalikan sesi dengan role tidak dikenal.
  FieldRole? get role => FieldRole.fromApi(account['role']);

  String get username => (account['username'] ?? '-').toString();
  String get teamName {
    final team = bootstrap['team'];
    if (team is Map) return (team['name'] ?? '-').toString();
    return '-';
  }

  /// Nama Posko (khusus POSKO), mis. `SRIBHAWONO`.
  String? get poskoName {
    final team = bootstrap['team'];
    final posko = team is Map ? team['posko'] : null;
    return posko is Map ? posko['name']?.toString() : null;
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

abstract class FieldAuth {
  Future<FieldSession> login(String username, String password);
  Future<void> logout(FieldSession session);
}

/// Login nyata ke Laravel untuk POSKO, HARSUS, INSPEKSI, dan ROW:
/// `auth/login` → `me` → `bootstrap`, lewat [ApiClient].
///
/// - Body login hanya username, password, dan nama perangkat; tidak ada role.
/// - Role dan tim dicek ulang dari `me` dan `bootstrap`; bila tidak cocok,
///   token dicabut dan login dibatalkan.
/// - ADMIN dan role tak dikenal ditolak (server juga menolak ADMIN).
/// - Token hanya dipegang [FieldSession]; tidak pernah dicetak ke log.
class HttpFieldAuth implements FieldAuth {
  HttpFieldAuth({http.Client? client, String? baseUrl, ApiClient? api})
    : _api = api ?? ApiClient(client: client, baseUrl: baseUrl);

  final ApiClient _api;

  static const adminRejected =
      'Akun ADMIN hanya dapat dipakai di Web Admin, bukan aplikasi lapangan.';
  static const unknownRole =
      'Role akun tidak dikenali aplikasi lapangan. Hubungi Admin.';

  /// Satu panggilan API, galatnya diterjemahkan menjadi [FieldAuthError].
  Future<Map<String, dynamic>> _call(
    Future<ApiEnvelope<Map<String, dynamic>>> Function() request, {
    bool isLogin = false,
  }) async {
    try {
      return (await request()).data;
    } on ApiHttpException catch (e) {
      throw FieldAuthError(switch (e.kind) {
        // Kontrak: kredensial salah = 422 errors.username; 401 dijaga juga.
        ApiErrorKind.unauthorized when isLogin =>
          'Username atau kata sandi salah.',
        ApiErrorKind.unauthorized => 'Sesi tidak valid. Silakan login ulang.',
        // 403 errors.auth: akun/tim dinonaktifkan Admin (pesan server).
        _ => e.firstError,
      });
    } on ApiConnectionException {
      throw const FieldAuthError(
        'Koneksi Laravel gagal. Periksa server, jaringan, dan jika lewat browser, pengaturan CORS.',
      );
    } on ApiFormatException {
      throw const FieldAuthError('Respons API tidak memiliki data yang valid.');
    } on ApiException catch (e) {
      // Konfigurasi alamat dan timeout: pesan bawaan client.
      throw FieldAuthError(e.message);
    } on FieldAuthError {
      rethrow;
    } on Exception {
      throw const FieldAuthError(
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

  /// Role lapangan yang sah dari data akun server, atau galat yang jelas.
  static FieldRole _roleOf(Map<String, dynamic> account) {
    final raw = account['role'];
    if (raw == 'ADMIN') throw const FieldAuthError(adminRejected);
    final role = FieldRole.fromApi(raw);
    if (role == null) throw const FieldAuthError(unknownRole);

    final team = account['team'];
    if (team is! Map || team['id'] == null) {
      throw const FieldAuthError(
        'Akun belum terhubung ke tim lapangan. Hubungi Admin.',
      );
    }
    if (role == FieldRole.posko && team['posko_id'] == null) {
      throw const FieldAuthError('Akun belum terhubung ke POSKO yang valid.');
    }
    return role;
  }

  @override
  Future<FieldSession> login(String username, String password) async {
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
      throw const FieldAuthError('Token login tidak ditemukan.');
    }

    try {
      final account = login['account'];
      if (account is! Map<String, dynamic>) {
        throw const FieldAuthError(
          'Respons API tidak memiliki data yang valid.',
        );
      }
      final role = _roleOf(account);

      // `me` adalah sumber role yang dipercaya; harus sama dengan login.
      final me = await _call(
        () => _api.get('me', token: token, parse: asJsonObject),
      );
      if (me['id'] != account['id'] || FieldRole.fromApi(me['role']) != role) {
        throw const FieldAuthError('Identitas akun tidak cocok dengan server.');
      }
      final team = me['team'] is Map ? me['team'] as Map : account['team'];

      final bootstrap = await _call(
        () => _api.get('bootstrap', token: token, parse: asJsonObject),
      );
      final bootstrapTeam = bootstrap['team'];
      if (bootstrapTeam is! Map ||
          bootstrapTeam['id'] != (team as Map)['id'] ||
          (bootstrapTeam['role'] != null &&
              bootstrapTeam['role'] != role.apiValue)) {
        throw const FieldAuthError(
          'Data tim awal tidak cocok dengan akun login.',
        );
      }
      return FieldSession(token: token, account: me, bootstrap: bootstrap);
    } on Exception {
      await _revoke(token);
      rethrow;
    }
  }

  @override
  Future<void> logout(FieldSession session) async {
    await _call(
      () => _api.post('auth/logout', token: session.token, parse: asJsonObject),
    );
  }
}
