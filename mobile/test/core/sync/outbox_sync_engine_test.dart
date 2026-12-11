import 'dart:convert';
import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:mobile/core/api/api_client.dart';
import 'package:mobile/core/location/geo_point.dart';
import 'package:mobile/core/media/photo_group.dart';
import 'package:mobile/core/media/photo_store.dart';
import 'package:mobile/core/storage/local_database.dart';
import 'package:mobile/core/storage/outbox_repository.dart';
import 'package:mobile/core/sync/outbox_media_store.dart';
import 'package:mobile/core/sync/outbox_sync_engine.dart';
import 'package:mobile/core/sync/sync_controller.dart';
import 'package:mobile/features/reports/data/report_submitter.dart';
import 'package:sqflite_common_ffi/sqflite_ffi.dart';

import '../../support/fake_work_orders.dart';

const _owner = 'account:7';
const _base = 'https://example.test/api/v1/mobile';

/// Server Laravel palsu dengan aturan idempotensi kontrak:
/// kunci sama → record sama + `idempotent_replay: true`.
class _FakeServer {
  final records = <String, String>{}; // client_request_id → report_id
  final requests = <http.Request>[];

  /// Jawaban berikutnya; null = proses normal.
  final script = <Future<http.Response> Function(http.Request)?>[];

  static String? keyOf(http.Request r) {
    if ((r.headers['content-type'] ?? '').startsWith('application/json')) {
      return (jsonDecode(r.body) as Map)['client_request_id'] as String?;
    }
    final match = RegExp(r'name="client_request_id"\r\n\r\n([^\r]+)')
        .firstMatch(latin1.decode(r.bodyBytes));
    return match?.group(1);
  }

  Future<http.Response> handle(http.Request request) async {
    requests.add(request);
    final scripted = script.isEmpty ? null : script.removeAt(0);
    if (scripted != null) return scripted(request);
    return accept(request);
  }

  http.Response accept(http.Request request) {
    final key = keyOf(request)!;
    final replay = records.containsKey(key);
    final id = records.putIfAbsent(key, () => 'rep-${records.length + 1}');
    return http.Response(
      jsonEncode({
        'data': {
          'report_id': id,
          'report_type': 'PEMASANGAN_SELESAI',
          'work_order': {
            'id': request.url.path.split('/')[5],
            'code': 'WO-TEST',
            'status': 'SELESAI',
          },
        },
        'meta': {'idempotent_replay': replay},
      }),
      201,
      headers: {'content-type': 'application/json'},
    );
  }

  static http.Response json(
    Object body,
    int status, {
    Map<String, String>? headers,
  }) => http.Response(
    jsonEncode(body),
    status,
    headers: {'content-type': 'application/json', ...?headers},
  );
}

void main() {
  late Directory dir;
  late LocalDatabase local;
  late _FakeServer server;
  late OutboxMediaStore media;
  late DateTime now;
  String? token;

  final t0 = DateTime.utc(2026, 11, 30, 2);

  setUpAll(sqfliteFfiInit);
  setUp(() {
    dir = Directory.systemTemp.createTempSync('ulp_sync_');
    local = LocalDatabase(
      dbFactory: databaseFactoryFfi,
      dbPath: '${dir.path}${Platform.pathSeparator}sync.db',
    );
    server = _FakeServer();
    media = OutboxMediaStore(rootDir: () async => dir);
    now = t0;
    token = 'tok-1';
  });
  tearDown(() async {
    await local.close();
    try {
      dir.deleteSync(recursive: true);
    } on FileSystemException {
      // Windows bisa masih memegang file sesaat.
    }
  });

  OutboxSyncEngine engine({
    LocalDatabase? db,
    Duration timeout = const Duration(seconds: 5),
  }) => OutboxSyncEngine(
    local: db ?? local,
    api: ApiClient(
      baseUrl: _base,
      client: MockClient(server.handle),
      timeout: timeout,
      uploadTimeout: timeout,
    ),
    credentials: () async =>
        token == null ? null : SyncCredentials(ownerKey: _owner, token: token!),
    media: media,
    clock: () => now,
  );

  OutboxRepository outbox([String owner = _owner]) =>
      OutboxRepository(local, owner);

  /// Laporan WO lengkap lewat jalur SUBMIT sungguhan (foto disalin).
  Future<OutboxEntry> submitReport({
    String draftKey = 'wo-x-PEMASANGAN_SELESAI',
  }) async {
    final photos = PhotoStore(rootDir: () async => dir);
    Future<StoredPhoto> photo(PhotoGroup group, int seed) => photos.save(
      ownerKey: _owner,
      draftKey: draftKey,
      group: group,
      bytes: [1, 2, 3, seed],
      capturedAt: t0,
    );
    final before = await photo(PhotoGroup.before, 1);
    final after = await photo(PhotoGroup.after, 2);
    final id = await ReportSubmitter(local: local, media: media, photos: photos)
        .submitWorkReport(
          ownerKey: _owner,
          item: sampleActive.first,
          draftKey: draftKey,
          input: WorkReportInput(
            reportType: 'PEMASANGAN_SELESAI',
            personnelIds: const ['p1', 'p2'],
            location: ActualLocation(
              point: const GeoPoint(-5.2111, 105.4602),
              accuracyM: 8,
              capturedAt: t0,
            ),
            photos: [before, after],
            occurredAt: t0,
            installedQuantity: 3,
            notes: 'Terpasang lengkap',
          ),
        );
    return (await outbox().get(id))!;
  }

  group('SUBMIT dan kirim normal', () {
    test('payload + foto tersimpan sebelum request, lalu SYNCED', () async {
      final entry = await submitReport();
      expect(server.requests, isEmpty); // belum ada request saat SUBMIT
      expect(entry.state.submissionStatus, SubmissionStatus.queued);
      expect(entry.media.map((m) => m.field), [
        'photos_before[0]',
        'photos_after[0]',
      ]);

      final report = await engine().runOnce();

      expect(report.stop, SyncStop.idle);
      expect(report.synced, 1);
      final sent = server.requests.single;
      expect(
        sent.url.path,
        '/api/v1/mobile/work-orders/${sampleActive.first.id}/reports',
      );
      expect(sent.headers['Authorization'], 'Bearer tok-1');
      final body = latin1.decode(sent.bodyBytes);
      expect(body, contains('name="personnel_ids[1]"'));
      expect(body, contains('name="installed_quantity"\r\n\r\n3'));
      expect(body, contains('name="photos_before[0]"'));
      expect(_FakeServer.keyOf(sent), entry.clientRequestId);

      final done = (await outbox().get(entry.id))!;
      expect(done.state.submissionStatus, SubmissionStatus.synced);
      expect(done.serverId, 'rep-1');
    });

    test('kiriman tanpa foto dikirim sebagai JSON', () async {
      await outbox().enqueue(
        const NewSubmission(
          kind: 'WO_RESCHEDULE',
          path: 'work-orders/wo-1/reschedules',
          payload: {'reason_code': 'CUACA', 'note': 'Hujan deras'},
          formVersion: 1,
        ),
      );
      await engine().runOnce();
      expect(
        server.requests.single.headers['content-type'],
        startsWith('application/json'),
      );
      expect(jsonDecode(server.requests.single.body)['reason_code'], 'CUACA');
    });
  });

  group('retry ganda dan timeout', () {
    test('2xx tanpa identitas menjadi uncertain lalu rekonsiliasi GET mengakui tanpa upload', () async {
      final entry = await submitReport();
      server.script.add(
        (_) async => _FakeServer.json({'data': {}, 'meta': {}}, 201),
      );
      await engine().runOnce();
      final uncertain = (await outbox().get(entry.id))!;
      expect(uncertain.uncertain, isTrue);
      expect(uncertain.state, OutboxState.actionRequired);

      server.script.add((request) async {
        expect(request.method, 'GET');
        expect(
          request.url.path,
          contains('/by-client-request-id/${entry.clientRequestId}'),
        );
        return _FakeServer.json({
          'data': {
            'client_request_id': entry.clientRequestId,
            'submission_status': 'DITERIMA',
            'report_id': 'report-accepted',
            'report_type': 'PEMASANGAN_SELESAI',
            'verification_status': 'TIDAK_PERLU',
            'received_at': '2026-11-30T02:00:00Z',
            'photo_counts': {'before': 1, 'after': 1, 'total': 2},
            'work_order': {
              'id': sampleActive.first.id,
              'code': sampleActive.first.code,
              'status': 'SELESAI',
              'status_label': 'Selesai',
            },
          },
          'meta': {'server_time': '2026-11-30T02:00:00Z'},
        }, 200);
      });
      now = now.add(const Duration(seconds: 1));
      final result = await engine().runOnce();
      expect(result.synced, 1);
      expect(server.requests.where((r) => r.method == 'POST'), hasLength(1));
      expect((await outbox().get(entry.id))!.state, OutboxState.acknowledged);
      expect((await outbox().get(entry.id))!.uncertain, isFalse);
    });

    test('404 rekonsiliasi tidak ditafsirkan gagal dan enam lookup berakhir di Admin', () async {
      final entry = await submitReport();
      server.script.add(
        (_) async => _FakeServer.json({'data': {}, 'meta': {}}, 201),
      );
      await engine().runOnce();
      for (var i = 0; i < 6; i++) {
        server.script.add((request) async {
          expect(request.method, 'GET');
          return _FakeServer.json({'message': 'not found'}, 404);
        });
        now = now.add(const Duration(minutes: 10));
        await engine().runOnce();
      }
      final pending = (await outbox().get(entry.id))!;
      expect(pending.uncertain, isTrue);
      expect(pending.needsAdmin, isTrue);
      expect(pending.clientRequestId, entry.clientRequestId);
      expect(pending.state, OutboxState.actionRequired);
      expect(server.requests.where((r) => r.method == 'POST'), hasLength(1));
      expect(server.requests.where((r) => r.method == 'GET'), hasLength(6));
      expect((await outbox().dueReconciliation(now: now)), isEmpty);
    });

    test(
      'timeout setelah server menyimpan → retry kunci sama → tetap satu record',
      () async {
        final entry = await submitReport();
        // Percobaan 1: server memproses tapi balasan terlambat (HP timeout).
        server.script.add((request) async {
          server.accept(request);
          await Future<void>.delayed(const Duration(milliseconds: 300));
          return _FakeServer.json({}, 201);
        });

        final first = await engine(timeout: const Duration(milliseconds: 50))
            .runOnce();
        expect(first.stop, SyncStop.offline);
        final waiting = (await outbox().get(entry.id))!;
        expect(waiting.state, OutboxState.retryableError);
        expect(waiting.state.submissionStatus, SubmissionStatus.queued);
        expect(waiting.nextAttemptAt, t0.add(const Duration(seconds: 30)));

        // Belum waktunya: tidak dikirim lagi.
        await engine().runOnce();
        expect(server.requests, hasLength(1));

        now = t0.add(const Duration(seconds: 31));
        final second = await engine().runOnce();

        expect(second.synced, 1);
        expect(server.requests, hasLength(2));
        expect(server.requests.map(_FakeServer.keyOf).toSet(), {
          entry.clientRequestId,
        });
        expect(server.records, hasLength(1)); // tidak ada record ganda
        expect((await outbox().get(entry.id))!.state, OutboxState.acknowledged);
      },
    );

    test('replay idempoten dari server dihitung sukses', () async {
      final entry = await submitReport();
      server.records[entry.clientRequestId] = 'rep-lama';
      await engine().runOnce();
      final done = (await outbox().get(entry.id))!;
      expect(done.state, OutboxState.acknowledged);
      expect(done.serverId, 'rep-lama');
    });
  });

  group('koneksi putus', () {
    test(
      'tanpa jaringan: berhenti, laporan tetap, terkirim saat jaringan kembali',
      () async {
        final a = await submitReport(draftKey: 'd-a');
        final b = await submitReport(draftKey: 'd-b');
        server.script.add((_) async => throw http.ClientException('offline'));

        final offline = await engine().runOnce();
        expect(offline.stop, SyncStop.offline);
        // Berhenti di kiriman pertama; tidak membanjiri jaringan yang mati.
        expect(server.requests, hasLength(1));
        expect((await outbox().get(b.id))!.state, OutboxState.queued);
        expect(await outbox().pendingCount(), 2);

        now = t0.add(const Duration(minutes: 1));
        final online = await engine().runOnce();
        expect(online.synced, 2);
        expect(await outbox().pendingCount(), 0);
        expect(
          server.records.keys,
          containsAll([a.clientRequestId, b.clientRequestId]),
        );
      },
    );

    test('5xx dan 429 dijadwalkan ulang; Retry-After dihormati', () async {
      final entry = await submitReport();
      server.script.add(
        (_) async => _FakeServer.json(
          {'message': 'Too Many Attempts.'},
          429,
          headers: {'retry-after': '120'},
        ),
      );
      final report = await engine().runOnce();
      expect(report.stop, SyncStop.offline);
      final waiting = (await outbox().get(entry.id))!;
      expect(waiting.state, OutboxState.retryableError);
      expect(waiting.nextAttemptAt, t0.add(const Duration(seconds: 120)));
    });
  });

  group('restart aplikasi', () {
    test(
      'mati saat SENDING → setelah dibuka lagi dikirim ulang dengan kunci sama',
      () async {
        final entry = await submitReport();
        await outbox().markSending(entry.id, now: t0); // lalu aplikasi mati
        await local.close();

        // "Restart": database dan engine baru.
        local = LocalDatabase(
          dbFactory: databaseFactoryFfi,
          dbPath: '${dir.path}${Platform.pathSeparator}sync.db',
        );
        now = t0.add(const Duration(minutes: 5));
        final report = await engine().runOnce();

        expect(report.synced, 1);
        expect(
          _FakeServer.keyOf(server.requests.single),
          entry.clientRequestId,
        );
      },
    );

    test(
      'SENDING yang masih baru (proses lain sedang kirim) tidak diganggu',
      () async {
        final entry = await submitReport();
        await outbox().markSending(entry.id, now: t0);
        now = t0.add(const Duration(seconds: 30));
        await engine().runOnce();
        expect(server.requests, isEmpty);
        expect((await outbox().get(entry.id))!.state, OutboxState.sending);
      },
    );

    test('antrean dan foto beku bertahan setelah restart', () async {
      final entry = await submitReport();
      await local.close();
      local = LocalDatabase(
        dbFactory: databaseFactoryFfi,
        dbPath: '${dir.path}${Platform.pathSeparator}sync.db',
      );
      final restored = (await outbox().get(entry.id))!;
      expect(restored.clientRequestId, entry.clientRequestId);
      expect(restored.media.every((m) => File(m.path).existsSync()), isTrue);
    });
  });

  group('sesi, konflik, validasi: laporan tidak hilang', () {
    test(
      '401: antrean ditahan, lanjut setelah login ulang akun yang sama',
      () async {
        final entry = await submitReport();
        server.script.add(
          (_) async => _FakeServer.json({'message': 'Unauthenticated.'}, 401),
        );

        final held = await engine().runOnce();
        expect(held.stop, SyncStop.sessionInvalid);
        final waiting = (await outbox().get(entry.id))!;
        expect(waiting.state.isPending, isTrue);
        expect(waiting.lastError, startsWith('Menunggu login ulang'));

        token = null; // logout / sesi habis
        expect((await engine().runOnce()).stop, SyncStop.noSession);

        token = 'tok-baru'; // login ulang
        final resumed = await engine().runOnce();
        expect(resumed.synced, 1);
        expect(
          server.requests.last.headers['Authorization'],
          'Bearer tok-baru',
        );
        expect(_FakeServer.keyOf(server.requests.last), entry.clientRequestId);
      },
    );

    test('409 konflik → FAILED; Kirim ulang dengan kunci sama', () async {
      final entry = await submitReport();
      const msg = 'WO berstatus Selesai; tindakan ini tidak dapat dilakukan.';
      server.script.add(
        (_) async => _FakeServer.json({
          'message': msg,
          'errors': {
            'workflow': [msg],
          },
        }, 409),
      );

      final report = await engine().runOnce();
      expect(report.failed, 1);
      final failed = (await outbox().get(entry.id))!;
      expect(failed.state.submissionStatus, SubmissionStatus.failed);
      expect(failed.lastError, msg);
      // Tidak dicoba otomatis lagi.
      now = t0.add(const Duration(hours: 1));
      await engine().runOnce();
      expect(server.requests, hasLength(1));

      await outbox().retryNow(entry.id, now: now);
      await engine().runOnce();
      expect(server.requests, hasLength(2));
      expect(_FakeServer.keyOf(server.requests.last), entry.clientRequestId);
    });

    test('422 validasi → FAILED dengan pesan per field, data tetap', () async {
      final entry = await submitReport();
      server.script.add(
        (_) async => _FakeServer.json({
          'message': 'The given data was invalid.',
          'errors': {
            'installed_quantity': ['Jumlah terpasang wajib diisi.'],
          },
        }, 422),
      );
      await engine().runOnce();
      final rejected = (await outbox().get(entry.id))!;
      expect(rejected.state, OutboxState.rejectedValidation);
      expect(rejected.lastError, 'Jumlah terpasang wajib diisi.');
      expect(rejected.fieldErrors['installed_quantity'], [
        'Jumlah terpasang wajib diisi.',
      ]);
      expect(rejected.media.every((m) => File(m.path).existsSync()), isTrue);
    });

    test('foto beku hilang → FAILED tanpa mengirim', () async {
      final missing = await submitReport();
      File(missing.media.first.path).deleteSync();
      await engine().runOnce();
      expect(server.requests, isEmpty);
      final failed = (await outbox().get(missing.id))!;
      expect(failed.state.submissionStatus, SubmissionStatus.failed);
      expect(failed.lastError, contains('tidak ditemukan'));
    });

    test('foto beku berubah setelah SUBMIT → FAILED tanpa mengirim', () async {
      final changed = await submitReport();
      File(changed.media.first.path).writeAsBytesSync([9, 9, 9]);
      await engine().runOnce();
      expect(server.requests, isEmpty);
      expect((await outbox().get(changed.id))!.lastError, contains('berubah'));
    });

    test(
      'kiriman WO yang sama berurutan: yang gagal menahan yang berikutnya',
      () async {
        final first = await submitReport(draftKey: 'd-1');
        final second = await submitReport(draftKey: 'd-2');
        server.script.add(
          (_) async => _FakeServer.json({'message': 'Konflik'}, 409),
        );
        await engine().runOnce();
        expect(server.requests, hasLength(1));
        expect((await outbox().get(second.id))!.state, OutboxState.queued);

        await outbox().retryNow(first.id, now: now);
        final report = await engine().runOnce();
        expect(report.synced, 2);
        expect(server.requests.skip(1).map(_FakeServer.keyOf), [
          first.clientRequestId,
          second.clientRequestId,
        ]);
      },
    );
  });

  group('isolasi dan keamanan', () {
    test('hanya antrean akun yang login yang dikirim', () async {
      await outbox('account:99').enqueue(
        const NewSubmission(
          kind: 'WO_REPORT',
          path: 'work-orders/lain/reports',
          payload: {},
          formVersion: 1,
        ),
      );
      final report = await engine().runOnce();
      expect(report.synced, 0);
      expect(server.requests, isEmpty);
      expect(await outbox('account:99').pendingCount(), 1);
    });

    test('dua putaran bersamaan: yang kedua ditolak (single-flight)', () async {
      await submitReport();
      final e = engine();
      final results = await Future.wait([e.runOnce(), e.runOnce()]);
      expect(results.map((r) => r.stop), contains(SyncStop.busy));
      expect(server.requests, hasLength(1));
    });

    test(
      'retensi: salinan foto dibuang hanya setelah ACK dan lewat 7 hari',
      () async {
        final entry = await submitReport();
        await engine().runOnce();
        expect(entry.media.every((m) => File(m.path).existsSync()), isTrue);

        now = t0.add(const Duration(days: 8));
        await engine().runOnce();
        expect(await outbox().get(entry.id), isNull);
        expect(entry.media.every((m) => !File(m.path).existsSync()), isTrue);
      },
    );
  });

  group('SyncController', () {
    test('masih tertunda karena offline → jadwalkan tugas latar', () async {
      await submitReport();
      server.script.add((_) async => throw http.ClientException('offline'));
      var scheduled = 0;
      final controller = SyncController(
        engine: engine(),
        onStillPending: () async => scheduled++,
      );
      final report = await controller.requestSync();
      expect(report?.stop, SyncStop.offline);
      expect(scheduled, 1);
      expect(controller.lastReport?.stop, SyncStop.offline);
      expect(controller.running, isFalse);
    });

    test('SyncController.disabled tidak melakukan apa pun', () async {
      expect(await SyncController.disabled().requestSync(), isNull);
    });
  });
}
