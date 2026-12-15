import 'package:mobile/core/api/api_client.dart';
import 'package:mobile/core/storage/local_database.dart';
import 'package:mobile/core/storage/outbox_repository.dart';
import 'package:mobile/core/sync/outbox_media_store.dart';
import 'package:mobile/core/sync/submission_reconciliation.dart';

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
       _reconciliation = SubmissionReconciliation(api),
       _clock = clock ?? DateTime.now;

  final LocalDatabase local;
  final ApiClient api;

  /// Akun yang login saat ini (dibaca setiap putaran, jadi token baru
  /// setelah login ulang langsung terpakai).
  final Future<SyncCredentials?> Function() credentials;
  final OutboxMediaStore _media;
  final SubmissionReconciliation _reconciliation;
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
      for (final uncertain in await outbox.dueReconciliation(now: _clock())) {
        final result = await _reconcile(outbox, uncertain, creds.token);
        if (result == _Outcome.synced) synced++;
        if (result == _Outcome.failed) failed++;
        if (result == _Outcome.stop) {
          stop = _lastStop;
          break;
        }
      }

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
    // Foto harus utuh. Bila pernah ada POST, hanya lookup read-only;
    // foto yang hilang tidak mengubah payload atau request ID.
    for (final ref in entry.media) {
      final problem = await OutboxMediaStore.verify(ref);
      if (problem != null) {
        if (entry.attempts > 0) {
          await outbox.markUncertain(entry.id, error: problem, now: _clock());
        } else {
          await outbox.markActionRequired(
            entry.id,
            statusCode: 0,
            error: problem,
            now: _clock(),
          );
        }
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
      if (!_validPostResponse(entry, result)) {
        await outbox.markUncertain(
          entry.id,
          statusCode: result.statusCode,
          error: 'Respons POST tidak memenuhi kontrak; menunggu rekonsiliasi.',
          now: _clock(),
        );
        return _Outcome.failed;
      }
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
      await outbox.markRetryable(entry.id, error: e.message, now: _clock());
      return _stop(SyncStop.offline);
    } on ApiConnectionException catch (e) {
      await outbox.markRetryable(entry.id, error: e.message, now: _clock());
      return _stop(SyncStop.offline);
    } on ApiFormatException catch (e) {
      await outbox.markUncertain(entry.id, error: e.message, now: _clock());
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
    if (e.kind == ApiErrorKind.payloadTooLarge) {
      if (entry.uncertain) {
        await outbox.markUncertain(
          entry.id,
          statusCode: e.statusCode,
          error: 'HTTP 413 setelah percobaan yang belum pasti; rekonsiliasi sebelum mengubah foto.',
          now: now,
        );
      } else {
        await outbox.markActionRequired(
          entry.id,
          statusCode: e.statusCode,
          error:
              'Unggahan terlalu besar. Perbaiki foto sebelum mengirim ulang.',
          now: now,
        );
      }
      return _Outcome.failed;
    }
    if (e.kind == ApiErrorKind.validation && entry.uncertain) {
      await outbox.markUncertain(
        entry.id,
        statusCode: e.statusCode,
        error:
            'HTTP 422 setelah percobaan yang belum pasti; perlu rekonsiliasi.',
        now: now,
      );
      return _Outcome.failed;
    }
    // 409 WP-04: pekerjaan di HP tidak berlaku untuk target/siklus WO sekarang.
    // Payload, foto, dan kunci dipertahankan untuk ditinjau petugas; tidak
    // dikirim ulang dan tidak dipindahkan ke target/siklus baru secara otomatis.
    if (e.isStaleWorkOrder) {
      await outbox.markActionRequired(
        entry.id,
        statusCode: e.statusCode,
        error: staleWorkOrderGuidance(e.code) ?? e.firstError,
        fieldErrors: {
          ...e.fieldErrors,
          if (e.current != null) 'current': e.current,
        },
        now: now,
      );
      return _Outcome.failed;
    }
    // 403 fitur belum aktif di server: simpan, jangan retry otomatis.
    if (e.isFeatureDisabled) {
      await outbox.markActionRequired(
        entry.id,
        statusCode: e.statusCode,
        error:
            'Fitur ini belum diaktifkan di server (${e.code}). Kiriman tetap '
            'tersimpan di HP; ketuk Kirim ulang setelah fitur diaktifkan.',
        fieldErrors: e.fieldErrors,
        now: now,
      );
      return _Outcome.failed;
    }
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
        await outbox.markRetryable(
          entry.id,
          statusCode: e.statusCode,
          error: e.isSchemaUnavailable
              ? 'Server belum siap menerima jenis kiriman ini; dicoba lagi nanti.'
              : e.message,
          retryAfter: e.retryAfter ?? OutboxRepository.backoff(entry.attempts),
          now: now,
        );
        return _stop(SyncStop.offline);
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
      case ApiErrorKind.unexpected:
      case ApiErrorKind.payloadTooLarge:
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

  Future<_Outcome> _reconcile(
    OutboxRepository outbox,
    OutboxEntry entry,
    String token,
  ) async {
    const waits = [
      Duration.zero,
      Duration(seconds: 5),
      Duration(seconds: 15),
      Duration(seconds: 45),
      Duration(minutes: 2),
      Duration(minutes: 5),
    ];
    final nextAttempt = entry.reconcileAttempts + 1;
    Future<void> later(String reason, {Duration? delay}) async {
      if (nextAttempt >= 6) {
        await outbox.markNeedsAdmin(
          entry.id,
          error: 'Perlu Pemeriksaan Admin: $reason',
          now: _clock(),
        );
      } else {
        await outbox.scheduleReconciliation(
          entry.id,
          attempts: nextAttempt,
          delay: delay ?? waits[nextAttempt],
          error: reason,
          now: _clock(),
        );
      }
    }

    try {
      final data = await _reconciliation.lookup(entry, token);
      if (data != null) {
        await outbox.markAcknowledged(
          entry.id,
          serverId: _serverId(data),
          responseMeta: {
            'reconciled': true,
            'submission_status': data['submission_status'],
          },
          now: _clock(),
        );
        return _Outcome.synced;
      }
      await later(
        'Respons rekonsiliasi tidak valid atau transaksi belum ditemukan.',
      );
      return _Outcome.failed;
    } on ApiHttpException catch (e) {
      if (e.statusCode == 401) {
        await later(
          'Sesi berakhir; login ulang dengan akun yang sama.',
          delay: const Duration(minutes: 5),
        );
        return _stop(SyncStop.sessionInvalid);
      }
      if (e.statusCode == 403) {
        await outbox.markNeedsAdmin(
          entry.id,
          error: 'Perlu Pemeriksaan Admin: akses rekonsiliasi ditolak.',
          now: _clock(),
        );
        return _Outcome.failed;
      }
      if (e.statusCode == 429) {
        await later(
          'Rekonsiliasi dibatasi server.',
          delay: e.retryAfter ?? waits[nextAttempt.clamp(0, 5)],
        );
        return _Outcome.failed;
      }
      if (e.statusCode == 404 || e.statusCode >= 500) {
        await later(
          e.statusCode == 404
              ? 'HTTP 404 bukan bukti kiriman gagal.'
              : 'Server belum dapat memastikan kiriman.',
        );
        return _Outcome.failed;
      }
      await outbox.markNeedsAdmin(
        entry.id,
        error: 'Perlu Pemeriksaan Admin: HTTP ${e.statusCode}.',
        now: _clock(),
      );
      return _Outcome.failed;
    } on ApiException catch (e) {
      await later('Rekonsiliasi belum berhasil: ${e.message}');
      return _Outcome.failed;
    }
  }

  bool _validPostResponse(
    OutboxEntry entry,
    ApiEnvelope<Map<String, dynamic>> response,
  ) {
    if (!response.contentType.toLowerCase().startsWith('application/json') ||
        !response.hasEnvelope) {
      return false;
    }
    final expectedStatus = switch (entry.kind) {
      'WO_START' || 'INCIDENT_RECOVERY' || 'INCIDENT_CORRECTION' => 200,
      _ => 201,
    };
    if (response.statusCode != expectedStatus) return false;
    final data = response.data;
    final returnedKey = data['client_request_id'];
    if (returnedKey != null && returnedKey != entry.clientRequestId) {
      return false;
    }
    switch (entry.kind) {
      case 'WO_START':
        return data['id']?.toString() == entry.path.split('/')[1] &&
            data['status'] == 'DIKERJAKAN';
      case 'WO_REPORT':
        final wo = data['work_order'];
        return data['report_id'] != null &&
            wo is Map &&
            wo['id']?.toString() == entry.path.split('/')[1] &&
            wo['status'] != null;
      case 'PASILA_FINDING':
        return data['id'] != null &&
            data['finding_code'] == entry.payload['finding_code'] &&
            data['sequence'] != null &&
            data['status'] != null;
      case 'PASILA_NIL':
        return data['id'] != null &&
            data['status'] != null &&
            data['received_at'] != null;
      case 'PASILA_CLOSE':
        return data['id']?.toString() == entry.path.split('/')[1] &&
            data['status'] == 'DITUTUP';
      case 'WO_RESCHEDULE':
        return data['reschedule_id'] != null && data['status'] != null;
      case 'WO_ESCALATION':
        return data['escalation_id'] != null && data['status'] != null;
      case 'WO_ISSUE':
        return data['issue_id'] != null && data['status'] != null;
      case 'INCIDENT_CREATE':
        return data['id'] != null &&
            data['code'] != null &&
            data['validation_status'] != null;
      case 'INCIDENT_RECOVERY':
      case 'INCIDENT_CORRECTION':
        return data['id']?.toString() == entry.path.split('/')[1] &&
            data['validation_status'] != null;
      case 'P0_CREATE':
        return data['id'] != null &&
            data['code'] != null &&
            data['work_order'] is Map;
      case 'P0_TO_FINDING':
        return data['id'] != null &&
            data['p0_item_id']?.toString() == entry.path.split('/')[1] &&
            data['validation_status'] != null;
      default:
        return _serverId(data) != null;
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
