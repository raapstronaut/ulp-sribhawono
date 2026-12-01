import 'package:mobile/core/storage/outbox_store.dart';
import 'package:mobile/core/storage/session_store.dart';
import 'package:mobile/features/auth/data/field_auth.dart';

/// Hasil memulihkan sesi saat aplikasi dibuka.
sealed class RestoreResult {
  const RestoreResult();
}

/// Tidak ada sesi tersimpan: tampilkan Login.
class NoSession extends RestoreResult {
  const NoSession();
}

/// Sesi dipulihkan. [offline] = server belum bisa dihubungi, jadi dipakai
/// data akun tersimpan; pemeriksaan ke server diulang saat ada jaringan.
class SessionRestored extends RestoreResult {
  const SessionRestored(this.session, {this.offline = false});
  final FieldSession session;
  final bool offline;
}

/// Sesi tersimpan tidak berlaku lagi (token ditolak, akun nonaktif, atau
/// akun berubah). Sesi sudah dihapus dari perangkat; laporan offline tidak.
class SessionEnded extends RestoreResult {
  const SessionEnded(this.message, {this.pendingReports = 0});
  final String message;

  /// Laporan offline akun itu yang masih menunggu (tetap disimpan).
  final int pendingReports;
}

/// Hasil logout.
sealed class LogoutResult {
  const LogoutResult();
}

class LoggedOut extends LogoutResult {
  const LoggedOut({this.pendingReports = 0});

  /// Laporan offline yang tetap tersimpan untuk akun ini.
  final int pendingReports;
}

/// Logout dibatalkan karena server tidak bisa dihubungi; sesi tetap aktif
/// agar token bisa dicabut di server saat ada jaringan.
class LogoutFailed extends LogoutResult {
  const LogoutFailed(this.message);
  final String message;
}

/// Siklus hidup sesi: simpan setelah login, pulihkan saat aplikasi dibuka,
/// akhiri saat token tidak berlaku, dan logout.
///
/// Aturan keamanan:
/// - Yang disimpan hanya token Sanctum dan data akun/tim dari server
///   ([FieldSession.toJson]); password tidak pernah melewati kelas ini.
/// - Hanya satu sesi tersimpan. Login akun lain menimpa sesi sebelumnya,
///   dan data lokal (outbox) dibedakan per [FieldSession.accountKey].
/// - Tidak ada jalur yang menghapus laporan offline.
class SessionManager {
  SessionManager({
    required this.auth,
    required this.store,
    this.outbox = const EmptyOutboxStore(),
  });

  final FieldAuth auth;
  final SessionStore store;
  final OutboxStore outbox;

  Future<void> saveAfterLogin(FieldSession session) =>
      store.save(session.toJson());

  /// Jumlah laporan tertunda akun ini; `null` bila antrean tidak bisa
  /// dibaca (mis. database lokal gagal dibuka). Hanya informasi: kegagalan
  /// membaca tidak boleh menghentikan logout atau akhir sesi, dan tidak
  /// pernah menghapus apa pun.
  Future<int?> pendingReports(FieldSession session) async {
    try {
      return await outbox.pendingCount(session.accountKey);
    } on Object {
      return null;
    }
  }

  /// Dipanggil sekali saat aplikasi dibuka.
  Future<RestoreResult> restore() async {
    final stored = FieldSession.fromJson(await store.read());
    if (stored == null || stored.role == null) {
      await store.clear();
      return const NoSession();
    }

    return refresh(stored);
  }

  /// Memperbarui `me` + `bootstrap` (mis. `current_shift` setelah shift
  /// berganti) dengan kontrak auth yang sama seperti saat aplikasi dibuka.
  /// Offline: sesi tersimpan tetap dipakai. Token tidak berlaku, akun
  /// nonaktif, atau identitas berubah: sesi diakhiri (laporan offline tetap).
  Future<RestoreResult> refresh(FieldSession stored) async {
    try {
      final fresh = await auth.refresh(stored);
      await store.save(fresh.toJson());
      return SessionRestored(fresh);
    } on FieldAuthError catch (e) {
      switch (e.failure) {
        case FieldAuthFailure.network:
          // Offline: tetap bekerja dengan akun tersimpan. Token tidak dihapus.
          return SessionRestored(stored, offline: true);
        case FieldAuthFailure.invalidToken:
          return end(stored, 'Sesi berakhir. Silakan login ulang.');
        case FieldAuthFailure.accountDisabled:
        case FieldAuthFailure.identityChanged:
          return end(stored, e.message);
        case FieldAuthFailure.other:
          return end(
            stored,
            'Sesi tidak dapat dipulihkan. Silakan login ulang.',
          );
      }
    }
  }

  /// Mengakhiri sesi yang tidak berlaku (401/403 saat dipakai atau saat
  /// dibuka). Token dihapus dari perangkat; laporan offline tetap ada.
  Future<SessionEnded> end(FieldSession session, String message) async {
    await store.clear();
    final pending = await pendingReports(session) ?? 0;
    return SessionEnded(
      pending > 0
          ? '$message $pending laporan tertunda tetap tersimpan dan akan '
                'dikirim setelah akun yang sama login kembali.'
          : message,
      pendingReports: pending,
    );
  }

  /// Seperti [end] untuk sesi yang sedang tersimpan; dipakai layar yang
  /// mendapat 401/403 akun nonaktif saat memuat data.
  Future<SessionEnded> endCurrent(String message) async {
    final current = FieldSession.fromJson(await store.read());
    if (current == null) {
      await store.clear();
      return SessionEnded(message);
    }
    return end(current, message);
  }

  /// Logout: cabut token di server, lalu hapus sesi dari perangkat.
  ///
  /// - Token sudah tidak berlaku atau akun nonaktif → tetap dianggap keluar.
  /// - Server tidak bisa dihubungi → dibatalkan ([LogoutFailed]); sesi tetap,
  ///   supaya token tidak tertinggal aktif di server tanpa bisa dicabut.
  /// - Laporan offline akun ini tidak dihapus.
  Future<LogoutResult> logout(FieldSession session) async {
    try {
      await auth.logout(session);
    } on FieldAuthError catch (e) {
      final alreadyInvalid =
          e.failure == FieldAuthFailure.invalidToken ||
          e.failure == FieldAuthFailure.accountDisabled;
      if (!alreadyInvalid) {
        return LogoutFailed(
          e.failure == FieldAuthFailure.network
              ? 'Logout butuh koneksi internet agar akses akun dicabut di server. '
                    'Sambungkan internet lalu coba lagi.'
              : e.message,
        );
      }
    }
    await store.clear();
    return LoggedOut(pendingReports: await pendingReports(session) ?? 0);
  }
}
