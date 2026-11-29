import 'dart:convert';

import 'package:flutter/services.dart';
import 'package:flutter_secure_storage/flutter_secure_storage.dart';

/// Tempat menyimpan sesi login di perangkat, sebagai data JSON.
///
/// `core/` tidak mengenal model fitur; pemanggil (fitur auth) yang
/// mengubah sesi ke/dari JSON. Isi yang disimpan hanya token Sanctum dan
/// data akun/tim dari server, **tidak pernah password**.
abstract class SessionStore {
  Future<Map<String, dynamic>?> read();
  Future<void> save(Map<String, dynamic> session);
  Future<void> clear();
}

/// Penyimpanan terenkripsi: Android Keystore lewat `flutter_secure_storage`.
/// Bertahan saat aplikasi ditutup atau HP restart.
class SecureSessionStore implements SessionStore {
  SecureSessionStore({FlutterSecureStorage? storage})
    : _storage = storage ?? const FlutterSecureStorage();

  static const key = 'ulp.session.v1';

  final FlutterSecureStorage _storage;

  @override
  Future<Map<String, dynamic>?> read() async {
    final String? raw;
    try {
      raw = await _storage.read(key: key);
    } on PlatformException {
      // Kunci Keystore rusak/berubah (mis. setelah restore backup): anggap
      // tidak ada sesi; pengguna cukup login ulang.
      await clear();
      return null;
    }
    if (raw == null) return null;
    try {
      final decoded = jsonDecode(raw);
      if (decoded is Map<String, dynamic>) return decoded;
    } on FormatException {
      // Jatuh ke bawah: data rusak dibuang.
    }
    await clear();
    return null;
  }

  @override
  Future<void> save(Map<String, dynamic> session) =>
      _storage.write(key: key, value: jsonEncode(session));

  @override
  Future<void> clear() async {
    try {
      await _storage.delete(key: key);
    } on PlatformException {
      // Tidak ada yang bisa dihapus.
    }
  }
}

/// Penyimpanan di memori, untuk tes.
class MemorySessionStore implements SessionStore {
  Map<String, dynamic>? _session;

  @override
  Future<Map<String, dynamic>?> read() async => _session;

  @override
  Future<void> save(Map<String, dynamic> session) async => _session = session;

  @override
  Future<void> clear() async => _session = null;
}
