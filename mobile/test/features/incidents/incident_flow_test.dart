import 'dart:convert';
import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:mobile/core/api/api_client.dart';
import 'package:mobile/core/location/geo_point.dart';
import 'package:mobile/core/media/photo_store.dart';
import 'package:mobile/core/storage/local_database.dart';
import 'package:mobile/core/storage/outbox_repository.dart';
import 'package:mobile/core/sync/outbox_media_store.dart';
import 'package:mobile/core/sync/outbox_sync_engine.dart';
import 'package:mobile/features/incidents/data/incident_api.dart';
import 'package:mobile/features/incidents/data/incident_models.dart';
import 'package:mobile/features/incidents/data/incident_submitter.dart';
import 'package:sqflite_common_ffi/sqflite_ffi.dart';

const _owner = 'account:9';
const _base = 'https://example.test/api/v1/mobile';
const _incidentId = '01a26166-0000-7000-8000-000000000001';

Map<String, dynamic> _detail({
  String recovery = 'BELUM_PULIH',
  String validation = 'MENUNGGU',
  String? key,
  Map<String, dynamic>? matchedEvent,
}) => {
  'id': _incidentId,
  'code': 'GGI-20261215-0001',
  'source': 'INTERNAL',
  'penyulang': 'PUGUNG',
  'occurred_at': '2026-12-15T01:00:00+00:00',
  'recovered_at': null,
  'duration_minutes': null,
  'recovery_status': recovery,
  'validation_status': validation,
  'validation_label': 'Menunggu validasi TL',
  'received_at': '2026-12-15T01:05:00+00:00',
  'history': const [],
  'media': const [],
  'client_request_id': ?key,
  'matched_event': ?matchedEvent,
};

http.Response _json(Object body, int status, {Map<String, String>? headers}) =>
    http.Response(
      jsonEncode(body),
      status,
      headers: {'content-type': 'application/json', ...?headers},
    );

http.Response _ok(Map<String, dynamic> data, [int status = 200]) => _json({
  'data': data,
  'meta': {'server_time': '2026-12-15T01:06:00+00:00'},
}, status);

void main() {
  late Directory dir;
  late LocalDatabase local;
  late OutboxMediaStore media;
  late DateTime now;
  final requests = <http.Request>[];
  final script = <http.Response Function(http.Request)>[];

  final t0 = DateTime.utc(2026, 12, 15, 2);

  setUpAll(sqfliteFfiInit);
  setUp(() {
    dir = Directory.systemTemp.createTempSync('ulp_incident_');
    local = LocalDatabase(
      dbFactory: databaseFactoryFfi,
      dbPath: '${dir.path}${Platform.pathSeparator}i.db',
    );
    media = OutboxMediaStore(rootDir: () async => dir);
    now = t0;
    requests.clear();
    script.clear();
  });
  tearDown(() async {
    await local.close();
    try {
      dir.deleteSync(recursive: true);
    } on FileSystemException {
      // Windows bisa masih memegang berkas sesaat.
    }
  });

  OutboxSyncEngine engine() => OutboxSyncEngine(
    local: local,
    api: ApiClient(
      baseUrl: _base,
      client: MockClient((r) async {
        requests.add(r);
        if (script.isEmpty) throw StateError('tidak ada jawaban terjadwal');
        return script.removeAt(0)(r);
      }),
    ),
    credentials: () async =>
        const SyncCredentials(ownerKey: _owner, token: 'tok'),
    media: media,
    clock: () => now,
  );

  IncidentSubmitter submitter() => IncidentSubmitter(
    local: local,
    media: media,
    photos: PhotoStore(rootDir: () async => dir),
  );

  OutboxRepository outbox() => OutboxRepository(local, _owner);

  IncidentInput input({String? cause, DateTime? recovered}) => IncidentInput(
    penyulangId: 'pen-1',
    occurredAt: DateTime.utc(2026, 12, 15, 1),
    recoveredAt: recovered,
    description: 'Penyulang trip akibat pohon tumbang',
    causeCode: cause,
    location: ActualLocation(
      point: const GeoPoint(-5.2111, 105.4602),
      accuracyM: 9,
      capturedAt: t0,
    ),
  );

  group('model: status pemulihan dan validasi terpisah', () {
    test('pulih belum tentu tervalidasi', () {
      final r = IncidentReport.tryParse(
        _detail(recovery: 'PULIH', validation: 'MENUNGGU'),
      )!;
      expect(r.isRecovered, isTrue);
      expect(r.validation, IncidentValidation.menunggu);
      expect(r.validationText, 'Menunggu validasi TL');
      expect(r.canReportRecovery, isFalse);
      expect(r.canCorrect, isFalse);
    });

    test('perlu koreksi membuka koreksi; ditolak menutup pemulihan', () {
      final fix = IncidentReport.tryParse(
        _detail(validation: 'PERLU_KOREKSI'),
      )!;
      expect(fix.canCorrect, isTrue);
      expect(fix.canReportRecovery, isTrue);
      final rejected = IncidentReport.tryParse(_detail(validation: 'DITOLAK'))!;
      expect(rejected.canReportRecovery, isFalse);
      expect(rejected.canCorrect, isFalse);
    });

    test('nilai status yang belum dikenal ditampilkan apa adanya', () {
      final r = IncidentReport.tryParse(
        _detail(recovery: 'SEBAGIAN', validation: 'BARU'),
      )!;
      expect(r.recovery, isNull);
      expect(r.recoveryLabel, 'SEBAGIAN');
      expect(r.canReportRecovery, isFalse);
    });

    test('baris tanpa id atau kode dibuang', () {
      expect(IncidentReport.tryParse({'code': 'X'}), isNull);
      expect(IncidentReport.tryParse({'id': 'a'}), isNull);
    });
  });

  group('validasi lokal', () {
    final now0 = DateTime.utc(2026, 12, 15, 3);
    Map<String, String> check(IncidentInput i) => IncidentRules.create(
      i,
      penyulangIds: {'pen-1'},
      causeCodes: {'POHON'},
      now: now0,
    );

    test('laporan valid tanpa penyebab, APKT, atau foto', () {
      expect(check(input()), isEmpty);
    });

    test('penyebab diisi harus kode aktif; kosong = belum diketahui', () {
      expect(check(input(cause: 'KARANGAN')), contains('cause_code'));
      expect(check(input(cause: 'POHON')), isEmpty);
    });

    test('waktu masa depan dan pulih sebelum kejadian ditolak', () {
      final future = IncidentInput(
        penyulangId: 'pen-1',
        occurredAt: DateTime.utc(2026, 12, 15, 5),
        description: 'Gangguan pada penyulang',
      );
      expect(check(future), contains('occurred_at'));
      expect(
        check(input(recovered: DateTime.utc(2026, 12, 15, 0, 30))),
        contains('recovered_at'),
      );
    });

    test('penyulang, uraian, dan GPS (0,0) divalidasi', () {
      const empty = IncidentInput(
        penyulangId: null,
        occurredAt: null,
        description: 'x',
      );
      expect(
        check(empty).keys,
        containsAll(['penyulang_id', 'occurred_at', 'description']),
      );
      final zero = IncidentInput(
        penyulangId: 'pen-1',
        occurredAt: DateTime.utc(2026, 12, 15, 1),
        description: 'Gangguan pada penyulang',
        location: ActualLocation(
          point: const GeoPoint(0, 0),
          accuracyM: 5,
          capturedAt: t0,
        ),
      );
      expect(check(zero), contains('latitude'));
    });

    test('pemulihan: waktu wajib, tidak sebelum kejadian', () {
      final occurred = DateTime.utc(2026, 12, 15, 1);
      expect(
        IncidentRules.recovery(
          const RecoveryInput(recoveredAt: null),
          occurredAt: occurred,
          now: now0,
        ),
        contains('recovered_at'),
      );
      expect(
        IncidentRules.recovery(
          RecoveryInput(recoveredAt: DateTime.utc(2026, 12, 15, 2)),
          occurredAt: occurred,
          now: now0,
        ),
        isEmpty,
      );
    });
  });

  group('outbox: laporan baru', () {
    test('payload beku, kunci stabil, tanpa field kosong', () async {
      final id = await submitter().create(
        ownerKey: _owner,
        draftKey: incidentCreateDraftKey,
        input: input(),
      );
      final entry = (await outbox().get(id))!;
      expect(entry.kind, 'INCIDENT_CREATE');
      expect(entry.path, 'incidents');
      expect(entry.groupKey, incidentCreateGroupKey);
      expect(entry.payload['penyulang_id'], 'pen-1');
      expect(entry.payload['occurred_at'], '2026-12-15T01:00:00.000Z');
      expect(entry.payload.containsKey('apkt_number'), isFalse);
      expect(entry.payload.containsKey('cause_code'), isFalse);
      expect(entry.payload.containsKey('recovered_at'), isFalse);
      expect(entry.payload['latitude'], -5.2111);
      // Berdiri sendiri: tidak ada hubungan ke WO atau PASILA.
      expect(entry.payload.keys, isNot(contains('work_order_id')));
      expect(entry.payload.keys, isNot(contains('pasila_session_id')));
    });

    test('201 diterima: ACK, status validasi tidak dianggap selesai', () async {
      final id = await submitter().create(
        ownerKey: _owner,
        draftKey: incidentCreateDraftKey,
        input: input(),
      );
      final key = (await outbox().get(id))!.clientRequestId;
      script.add((_) => _ok(_detail(key: key), 201));
      final report = await engine().runOnce();
      expect(report.synced, 1);
      expect(requests.single.url.path, '/api/v1/mobile/incidents');
      final done = (await outbox().get(id))!;
      expect(done.state, OutboxState.acknowledged);
      expect(done.serverId, _incidentId);
    });

    test('jaringan putus: kunci dan payload sama saat dicoba lagi', () async {
      final id = await submitter().create(
        ownerKey: _owner,
        draftKey: incidentCreateDraftKey,
        input: input(),
      );
      final key = (await outbox().get(id))!.clientRequestId;
      script.add((_) => throw http.ClientException('putus'));
      expect((await engine().runOnce()).stop, SyncStop.offline);
      final waiting = (await outbox().get(id))!;
      expect(waiting.state, OutboxState.retryableError);

      now = now.add(const Duration(hours: 1));
      script.add((_) => _ok(_detail(key: key), 201));
      await engine().runOnce();
      expect(requests, hasLength(2));
      expect(
        jsonDecode(requests[0].body)['client_request_id'],
        jsonDecode(requests[1].body)['client_request_id'],
      );
      expect(jsonDecode(requests[1].body)['client_request_id'], key);
      expect((await outbox().get(id))!.state, OutboxState.acknowledged);
    });

    test('403 INCIDENT_REPORTING_DISABLED: ditahan, bukan dibuang', () async {
      final id = await submitter().create(
        ownerKey: _owner,
        draftKey: incidentCreateDraftKey,
        input: input(),
      );
      script.add(
        (_) => _json({
          'message': 'Laporan gangguan internal belum diaktifkan di server.',
          'errors': {
            'code': ['INCIDENT_REPORTING_DISABLED'],
          },
        }, 403),
      );
      await engine().runOnce();
      final held = (await outbox().get(id))!;
      expect(held.state, OutboxState.actionRequired);
      expect(held.lastError, contains('belum diaktifkan'));
      expect(held.payload['description'], isNotEmpty);

      // Setelah fitur aktif, Kirim ulang memakai kunci yang sama.
      await outbox().retryNow(id);
      script.add((_) => _ok(_detail(key: held.clientRequestId), 201));
      await engine().runOnce();
      expect((await outbox().get(id))!.state, OutboxState.acknowledged);
    });

    test('503 INCIDENT_SCHEMA_UNAVAILABLE menghormati Retry-After', () async {
      final id = await submitter().create(
        ownerKey: _owner,
        draftKey: incidentCreateDraftKey,
        input: input(),
      );
      script.add(
        (_) => _json(
          {
            'message': 'Skema belum tersedia',
            'errors': {
              'code': ['INCIDENT_SCHEMA_UNAVAILABLE'],
            },
          },
          503,
          headers: {'retry-after': '600'},
        ),
      );
      await engine().runOnce();
      final entry = (await outbox().get(id))!;
      expect(entry.state, OutboxState.retryableError);
      expect(entry.nextAttemptAt, now.add(const Duration(seconds: 600)));
    });
  });

  group('pemulihan dan koreksi memakai kunci baru dan status 200', () {
    test(
      'pemulihan: 200 + id sesuai = ACK; 201 tidak sesuai kontrak',
      () async {
        final id = await submitter().recovery(
          ownerKey: _owner,
          incidentId: _incidentId,
          draftKey: incidentRecoveryDraftKey(_incidentId),
          input: RecoveryInput(
            recoveredAt: DateTime.utc(2026, 12, 15, 2),
            actionsTaken: 'Penggantian fuse',
          ),
        );
        final entry = (await outbox().get(id))!;
        expect(entry.path, 'incidents/$_incidentId/recovery');
        expect(entry.groupKey, incidentGroupKey(_incidentId));
        script.add((_) => _ok(_detail(recovery: 'PULIH'), 200));
        await engine().runOnce();
        expect((await outbox().get(id))!.state, OutboxState.acknowledged);
      },
    );

    test('pemulihan dijawab 201 diperlakukan belum pasti', () async {
      final id = await submitter().recovery(
        ownerKey: _owner,
        incidentId: _incidentId,
        draftKey: incidentRecoveryDraftKey(_incidentId),
        input: RecoveryInput(recoveredAt: DateTime.utc(2026, 12, 15, 2)),
      );
      script.add((_) => _ok(_detail(recovery: 'PULIH'), 201));
      await engine().runOnce();
      expect((await outbox().get(id))!.uncertain, isTrue);
    });

    test('409 INCIDENT_ALREADY_RECOVERED: tidak di-retry otomatis', () async {
      final id = await submitter().recovery(
        ownerKey: _owner,
        incidentId: _incidentId,
        draftKey: incidentRecoveryDraftKey(_incidentId),
        input: RecoveryInput(recoveredAt: DateTime.utc(2026, 12, 15, 2)),
      );
      script.add(
        (_) => _json({
          'message': 'Laporan sudah tercatat pulih.',
          'errors': {
            'code': ['INCIDENT_ALREADY_RECOVERED'],
          },
        }, 409),
      );
      await engine().runOnce();
      final entry = (await outbox().get(id))!;
      expect(entry.state, OutboxState.actionRequired);
      expect(requests, hasLength(1));
    });

    test('koreksi hanya mengirim field yang berubah + catatan', () async {
      final id = await submitter().correction(
        ownerKey: _owner,
        incidentId: _incidentId,
        draftKey: incidentCorrectionDraftKey(_incidentId),
        changes: {'description': 'Uraian diperbaiki'},
        note: 'Sesuai permintaan TL',
        photoList: const [],
      );
      final entry = (await outbox().get(id))!;
      expect(entry.kind, 'INCIDENT_CORRECTION');
      expect(entry.payload['client_request_id'], entry.clientRequestId);
      expect(Map.of(entry.payload)..remove('client_request_id'), {
        'description': 'Uraian diperbaiki',
        'note': 'Sesuai permintaan TL',
      });
    });
  });

  group('rekonsiliasi gangguan', () {
    Future<int> uncertainCreate() async {
      final id = await submitter().create(
        ownerKey: _owner,
        draftKey: incidentCreateDraftKey,
        input: input(),
      );
      script.add((_) => _ok(const {}, 201));
      await engine().runOnce();
      expect((await outbox().get(id))!.uncertain, isTrue);
      return id;
    }

    test(
      '200 dengan kunci laporan sama = terkirim tanpa upload ulang',
      () async {
        final id = await uncertainCreate();
        final key = (await outbox().get(id))!.clientRequestId;
        script.add((r) {
          expect(r.method, 'GET');
          expect(
            r.url.path,
            '/api/v1/mobile/incidents/by-client-request-id/$key',
          );
          return _ok(_detail(key: key));
        });
        await engine().runOnce();
        expect((await outbox().get(id))!.state, OutboxState.acknowledged);
      },
    );

    test(
      '404 bukan bukti gagal: tetap dijadwalkan ulang, kunci sama',
      () async {
        final id = await uncertainCreate();
        final key = (await outbox().get(id))!.clientRequestId;
        script.add(
          (_) => _json({
            'message': 'Laporan dengan client_request_id ini tidak ditemukan.',
          }, 404),
        );
        await engine().runOnce();
        final entry = (await outbox().get(id))!;
        expect(entry.state, isNot(OutboxState.acknowledged));
        expect(entry.clientRequestId, key);
        expect(entry.uncertain, isTrue);
      },
    );

    test('kunci laporan berbeda pada respons 200 tidak diakui', () async {
      final id = await uncertainCreate();
      script.add((_) => _ok(_detail(key: 'kunci-lain')));
      await engine().runOnce();
      expect((await outbox().get(id))!.state, isNot(OutboxState.acknowledged));
    });

    test(
      'pemulihan diakui lewat matched_event pada laporan yang sama',
      () async {
        final id = await submitter().recovery(
          ownerKey: _owner,
          incidentId: _incidentId,
          draftKey: incidentRecoveryDraftKey(_incidentId),
          input: RecoveryInput(recoveredAt: DateTime.utc(2026, 12, 15, 2)),
        );
        script.add((_) => _ok(const {}, 200));
        await engine().runOnce();
        expect((await outbox().get(id))!.uncertain, isTrue);

        script.add(
          (_) => _ok(
            _detail(
              recovery: 'PULIH',
              key: 'kunci-laporan-asli',
              matchedEvent: {
                'id': 'ev-1',
                'event_type': 'PEMULIHAN',
                'created_at': '2026-12-15T02:00:00+00:00',
              },
            ),
          ),
        );
        await engine().runOnce();
        expect((await outbox().get(id))!.state, OutboxState.acknowledged);
      },
    );
  });

  group('API baca', () {
    test('meta.available=false: modul belum tersedia di server', () async {
      final api = IncidentApi(
        api: ApiClient(
          baseUrl: _base,
          client: MockClient(
            (_) async => _json({
              'data': const [],
              'meta': {'available': false, 'server_time': 'x'},
            }, 200),
          ),
        ),
        token: 'tok',
      );
      final page = await api.list();
      expect(page.available, isFalse);
      expect(page.items, isEmpty);
    });

    test('daftar: filter dikirim ke server, baris rusak dihitung', () async {
      late Uri url;
      final api = IncidentApi(
        api: ApiClient(
          baseUrl: _base,
          client: MockClient((r) async {
            url = r.url;
            return _json({
              'data': [
                _detail(),
                {'code': 'tanpa-id'},
              ],
              'meta': {
                'available': true,
                'page': 1,
                'last_page': 2,
                'server_time': 'x',
              },
            }, 200);
          }),
        ),
        token: 'tok',
      );
      final page = await api.list(recovery: IncidentRecovery.belumPulih);
      expect(url.queryParameters['recovery_status'], 'BELUM_PULIH');
      expect(page.items, hasLength(1));
      expect(page.skipped, 1);
      expect(page.hasMore, isTrue);
    });

    test('pesan galat per kode mesin', () {
      const disabled = ApiHttpException(
        statusCode: 403,
        kind: ApiErrorKind.forbidden,
        message: 'x',
        fieldErrors: {
          'code': ['INCIDENT_POSKO_ONLY'],
        },
      );
      expect(
        incidentErrorMessage(disabled),
        contains('hanya untuk akun POSKO'),
      );
    });
  });
}
