import 'package:mobile/core/api/api_client.dart';
import 'package:mobile/core/storage/local_database.dart';
import 'package:mobile/core/storage/outbox_repository.dart';
import 'package:mobile/core/sync/outbox_media_store.dart';

/// Akun yang sedang login: pemilik outbox yang boleh dikirim dan tokennya.
class SyncCredentials {
  const SyncCredentials({required this.ownerKey, required this.token});
  final String ownerKey;
  final String token;
}

/// Hasil satu putaran sinkronisasi.
enum SyncStop {
  /// Tidak ada lagi kiriman yang siap.
  idle,

  /// Jaringan putus/timeout/server bermasalah: tunggu kesempatan berikutnya.
  offline,

  /// Token ditolak atau akun nonaktif: antrean ditahan sampai login ulang.
  sessionInvalid,

  /// Tidak ada akun yang login.
  noSession,

  /// Putaran lain sedang berjalan di proses ini.
  busy,

  /// Alamat API belum diatur.
  misconfigured,
}

class SyncReport {
  const SyncReport(this.stop, {this.synced = 0, this.failed = 0});
  final SyncStop stop;

  /// Diterima server pada putaran ini (termasuk replay idempoten).
  final int synced;

  /// Berhenti karena perlu tindakan / perbaikan pada putaran ini.
  final int failed;
}

/// Mengirim outbox akun yang login ke Laravel (`MOBILE_API_GUIDE.md` §8).
///
/// - Kirim berurutan (`OutboxRepository.nextReady`), payload dan file
///   persis seperti saat SUBMIT, dengan `client_request_id` yang sama
///   pada setiap percobaan.
/// - Status hanya menjadi ACK setelah server membalas 2xx (termasuk
///   `idempotent_replay`).
/// - Tidak ada jalur yang menghapus kiriman yang belum diterima server.
class OutboxSyncEngine {
  OutboxSyncEngine({
    required this.local,
    required this.api,
    required this.credentials,
    OutboxMediaStore? media,
    DateTime Function()? clock,
    this.retention = const Duration(days: 7),
    this.staleSending = const Duration(minutes: 3),
  }) : _media = media ?? OutboxMediaStore(),
       _clock = clock ?? DateTime.now;

  final LocalDatabase local;
  final ApiClient api;

  /// Akun yang login saat ini (dibaca setiap putaran, jadi token baru
  /// setelah login ulang langsung terpakai).
  final Future<SyncCredentials?> Function() credentials;
  final OutboxMediaStore _media;
  final DateTime Function() _clock;

  /// Kiriman yang sudah diterima disimpan selama ini sebelum dibersihkan.
  final Duration retention;

  /// SENDING lebih lama dari ini dianggap terputus (aplikasi mati).
  final Duration staleSending;

  bool _running = false;

  Future<SyncReport> runOnce({int maxItems = 50}) async {
    if (_running) return const SyncReport(SyncStop.busy);
    _running = true;
    try {
      final creds = await credentials();
      if (creds == null) return const SyncReport(SyncStop.noSession);
      final outbox = OutboxRepository(local, creds.ownerKey);
      await outbox.recoverInterrupted(now: _clock(), staleAfter: staleSending);

      var synced = 0;
      var failed = 0;
      var stop = SyncStop.idle;
      for (var i = 0; i < maxItems; i++) {
        final entry = await outbox.nextReady(now: _clock());
        if (entry == null) break;
        final outcome = await _send(outbox, entry, creds.token);
        switch (outcome) {
          case _Outcome.synced:
            synced++;
          case _Outcome.failed:
            failed++;
          case _Outcome.stop:
            stop = _lastStop;
        }
        if (outcome == _Outcome.stop) break;
      }

      final purged = await outbox.purgeAcknowledged(
        before: _clock().subtract(retention),
      );
      await _media.deleteFiles(purged);
      return SyncReport(stop, synced: synced, failed: failed);
    } finally {
      _running = false;
    }
  }

  SyncStop _lastStop = SyncStop.idle;

  Future<_Outcome> _send(
    OutboxRepository outbox,
    OutboxEntry entry,
    String token,
  ) async {
    // Foto harus masih utuh sebelum dikirim; bila tidak, berhenti dan
    // minta tindakan (data tetap disimpan, tidak dikirim setengah).
    for (final ref in entry.media) {
      final problem = await OutboxMediaStore.verify(ref);
      if (problem != null) {
        await outbox.markActionRequired(
          entry.id,
          statusCode: 0,
          error: problem,
          now: _clock(),
        );
        return _Outcome.failed;
      }
    }

    await outbox.markSending(entry.id, now: _clock());
    try {
      final result = entry.media.isEmpty
          ? await api.post(
              entry.path,
              token: token,
              json: entry.payload,
              parse: asJsonObject,
            )
          : await api.upload(
              entry.path,
              token: token,
              fields: entry.payload,
              files: [
                for (final ref in entry.media)
                  ApiUploadFile.path(
                    ref.field,
                    ref.path,
                    filename: ref.path.split(RegExp(r'[\\/]')).last,
                  ),
              ],
              parse: asJsonObject,
            );
      final warnings = result.meta['warnings'];
      await outbox.markAcknowledged(
        entry.id,
        serverId: _serverId(result.data),
        // Peringatan server (mis. penutupan PASILA) disimpan untuk layar.
        responseMeta: warnings is Map && warnings.isNotEmpty
            ? {'warnings': Map<String, dynamic>.from(warnings)}
            : null,
        now: _clock(),
      );
      return _Outcome.synced;
    } on ApiHttpException catch (e) {
      return _handleHttp(outbox, entry, e);
    } on ApiTimeoutException catch (e) {
      // Server mungkin sudah menyimpan: kirim ulang dengan kunci sama aman.
      await outbox.markRetryable(entry.id, error: e.message, now: _clock());
      return _stop(SyncStop.offline);
    } on ApiConnectionException catch (e) {
      await outbox.markRetryable(entry.id, error: e.message, now: _clock());
      return _stop(SyncStop.offline);
    } on ApiFormatException catch (e) {
      // 2xx dengan isi tak terbaca: ulangi; server membalas replay.
      await outbox.markRetryable(entry.id, error: e.message, now: _clock());
      return _stop(SyncStop.offline);
    } on ApiConfigException catch (e) {
      await outbox.markRetryable(entry.id, error: e.message, now: _clock());
      return _stop(SyncStop.misconfigured);
    }
  }

  Future<_Outcome> _handleHttp(
    OutboxRepository outbox,
    OutboxEntry entry,
    ApiHttpException e,
  ) async {
    final now = _clock();
    switch (e.kind) {
      case ApiErrorKind.unauthorized:
      case ApiErrorKind.accountDisabled:
        // Tahan antrean (tidak dihapus); lanjut setelah login ulang akun
        // yang sama.
        await outbox.markRetryable(
          entry.id,
          statusCode: e.statusCode,
          error: 'Menunggu login ulang: ${e.message}',
          retryAfter: Duration.zero,
          now: now,
        );
        return _stop(SyncStop.sessionInvalid);
      case ApiErrorKind.server:
      case ApiErrorKind.tooManyRequests:
        await outbox.markRetryable(
          entry.id,
          statusCode: e.statusCode,
          error: e.message,
          retryAfter: e.retryAfter,
          now: now,
        );
        return _stop(SyncStop.offline);
      case ApiErrorKind.validation:
        await outbox.markRejected(
          entry.id,
          error: e.firstError,
          fieldErrors: e.fieldErrors,
          now: now,
        );
        return _Outcome.failed;
      case ApiErrorKind.conflict:
      case ApiErrorKind.forbidden:
      case ApiErrorKind.notFound:
      case ApiErrorKind.payloadTooLarge:
      case ApiErrorKind.unexpected:
        await outbox.markActionRequired(
          entry.id,
          statusCode: e.statusCode,
          error: e.firstError,
          fieldErrors: e.fieldErrors,
          now: now,
        );
        return _Outcome.failed;
    }
  }

  _Outcome _stop(SyncStop stop) {
    _lastStop = stop;
    return _Outcome.stop;
  }

  static String? _serverId(Map<String, dynamic> data) {
    for (final key in [
      'report_id',
      'reschedule_id',
      'issue_id',
      'escalation_id',
      'id',
    ]) {
      final value = data[key];
      if (value != null) return value.toString();
    }
    return null;
  }
}

enum _Outcome { synced, failed, stop }
