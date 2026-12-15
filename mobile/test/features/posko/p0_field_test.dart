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
import 'package:mobile/features/pasila/data/pasila_api.dart';
import 'package:mobile/features/posko/data/p0_field.dart';
import 'package:mobile/features/posko/data/posko_ops_source.dart';
import 'package:sqflite_common_ffi/sqflite_ffi.dart';

const _owner = 'account:5';
const _base = 'https://example.test/api/v1/mobile';
const _wo = '01a26166-0000-7000-8000-0000000000aa';
const _p0 = '01a26166-0000-7000-8000-0000000000bb';

Map<String, dynamic> _p0Json({
  String key = 'k',
  Object? session,
  String stage = 'AKTIF',
  String monitoring = 'AKTIF',
  Map<String, dynamic>? finding,
}) => {
  'id': _p0,
  'code': 'P0-20261215-A-PUGUNG-01',
  'pasila_session': session,
  'origin': 'WORK_ORDER',
  'source_work_order': {'id': _wo, 'code': 'WO-APKUK-1'},
  'stage': stage,
  'monitoring_stage': monitoring,
  'source_type': 'PASILA_FINDING',
  'section': 'REC JABO',
  'penyulang': 'PUGUNG',
  'description': 'Pohon menyentuh JTM',
  'client_request_id': key,
  'field_finding': ?finding,
  'work_order': {
    'id': _wo,
    'code': 'WO-P0-1',
    'status': 'DITUGASKAN',
    'work_date': '2026-12-15',
    'shift_code': 'A',
  },
};

http.Response _json(Object body, int status) => http.Response(
  jsonEncode(body),
  status,
  headers: {'content-type': 'application/json'},
);

http.Response _ok(Map<String, dynamic> data, [int status = 201]) => _json({
  'data': data,
  'meta': {'server_time': '2026-12-15T02:00:00+00:00'},
}, status);

ActualLocation _loc() => ActualLocation(
  point: const GeoPoint(-5.21, 105.46),
  accuracyM: 8,
  capturedAt: DateTime.utc(2026, 12, 15, 2),
);

void main() {
  late Directory dir;
  late LocalDatabase local;
  late OutboxMediaStore media;
  final requests = <http.Request>[];
  final script = <http.Response Function(http.Request)>[];
  final t0 = DateTime.utc(2026, 12, 15, 2);

  setUpAll(sqfliteFfiInit);
  setUp(() {
    dir = Directory.systemTemp.createTempSync('ulp_p0_');
    local = LocalDatabase(
      dbFactory: databaseFactoryFfi,
      dbPath: '${dir.path}${Platform.pathSeparator}p.db',
    );
    media = OutboxMediaStore(rootDir: () async => dir);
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
        return script.removeAt(0)(r);
      }),
    ),
    credentials: () async =>
        const SyncCredentials(ownerKey: _owner, token: 'tok'),
    media: media,
    clock: () => t0,
  );

  P0FieldSubmitter submitter() => P0FieldSubmitter(
    local: local,
    media: media,
    photos: PhotoStore(rootDir: () async => dir),
  );

  OutboxRepository outbox() => OutboxRepository(local, _owner);

  group('membaca P0 (WP-03)', () {
    test('pasila_session null: P0 dari WO harian tetap terbaca', () {
      final p0 = P0Summary.tryParse(_p0Json())!;
      expect(p0.hasPasilaSession, isFalse);
      expect(p0.sessionCode, '');
      expect(p0.sourceWorkOrderCode, 'WO-APKUK-1');
      expect(p0.isActive, isTrue);
    });

    test('P0 legacy dengan sesi PASILA tetap terbaca', () {
      final p0 = P0Summary.tryParse(
        _p0Json(session: {'id': 'sesi-1', 'code': 'PSL-1'}),
      )!;
      expect(p0.hasPasilaSession, isTrue);
      expect(p0.sessionCode, 'PSL-1');
    });

    test(
      'MENJADI_TEMUAN: stage lama TIDAK_DILANJUTKAN, label dari monitoring',
      () {
        final p0 = P0Summary.tryParse(
          _p0Json(
            stage: 'TIDAK_DILANJUTKAN',
            monitoring: 'MENJADI_TEMUAN',
            finding: {'validation_status': 'MENUNGGU_VALIDASI'},
          ),
        )!;
        expect(p0.becameFinding, isTrue);
        expect(p0.isActive, isFalse);
        expect(p0.stageLabel, contains('temuan lapangan'));
        expect(p0.stageLabel, contains('menunggu validasi TL'));
      },
    );

    test('SELESAI_DITERUSKAN tidak disebut selesai fisik', () {
      final p0 = P0Summary.tryParse(
        _p0Json(stage: 'TIDAK_DILANJUTKAN', monitoring: 'SELESAI_DITERUSKAN'),
      )!;
      expect(p0.stageLabel, contains('belum tentu selesai fisik'));
    });

    test('server lama tanpa monitoring_stage memakai label lama', () {
      final json = _p0Json()..remove('monitoring_stage');
      expect(P0Summary.tryParse(json)!.stageLabel, 'Aktif (dikerjakan POSKO)');
    });
  });

  group('validasi lokal P0', () {
    test('uraian ≥10, koordinat dari GPS, bukan (0,0)', () {
      expect(
        P0FieldRules.create(
          const P0CreateInput(
            source: P0OriginType.workOrder,
            sourceId: _wo,
            description: 'pendek',
            location: null,
          ),
        ).keys,
        containsAll(['description', 'latitude']),
      );
      expect(
        P0FieldRules.create(
          P0CreateInput(
            source: P0OriginType.workOrder,
            sourceId: _wo,
            description: 'Pohon menyentuh JTM',
            location: _loc(),
          ),
        ),
        isEmpty,
      );
    });

    test('jadikan temuan: alasan ≥10, foto dalam batas', () {
      expect(
        P0FieldRules.toFinding(const P0ToFindingInput(reason: 'x')).keys,
        contains('reason'),
      );
      expect(
        P0FieldRules.toFinding(
          const P0ToFindingInput(reason: 'Butuh padam, tidak bisa dikerjakan'),
        ),
        isEmpty,
      );
    });
  });

  group('outbox P0 lapangan', () {
    test('buat P0 dari WO: payload sesuai kontrak, tanpa ACC awal', () async {
      final id = await submitter().create(
        ownerKey: _owner,
        groupKey: 'wo-$_wo',
        input: P0CreateInput(
          source: P0OriginType.workOrder,
          sourceId: _wo,
          description: 'Pohon menyentuh JTM',
          location: _loc(),
          section: 'REC JABO',
        ),
      );
      final entry = (await outbox().get(id))!;
      expect(entry.kind, 'P0_CREATE');
      expect(entry.path, 'p0');
      expect(entry.groupKey, 'wo-$_wo');
      expect(entry.payload['source_type'], 'WORK_ORDER');
      expect(entry.payload['source_id'], _wo);
      expect(entry.payload['latitude'], -5.21);
      expect(entry.payload['section'], 'REC JABO');
      expect(entry.payload.containsKey('asset_label'), isFalse);
    });

    test('201 dengan WO P0 baru = ACK', () async {
      final id = await submitter().create(
        ownerKey: _owner,
        groupKey: 'wo-$_wo',
        input: P0CreateInput(
          source: P0OriginType.pasilaSession,
          sourceId: 'sesi-1',
          description: 'Isolator pecah dekat tiang',
          location: _loc(),
        ),
      );
      final key = (await outbox().get(id))!.clientRequestId;
      script.add((_) => _ok(_p0Json(key: key)));
      await engine().runOnce();
      expect(requests.single.url.path, '/api/v1/mobile/p0');
      expect((await outbox().get(id))!.state, OutboxState.acknowledged);
    });

    test('403 FIELD_P0_DISABLED: ditahan tanpa retry, payload utuh', () async {
      final id = await submitter().create(
        ownerKey: _owner,
        groupKey: 'wo-$_wo',
        input: P0CreateInput(
          source: P0OriginType.workOrder,
          sourceId: _wo,
          description: 'Pohon menyentuh JTM',
          location: _loc(),
        ),
      );
      script.add(
        (_) => _json({
          'message':
              'P0 lapangan belum diaktifkan di server (FIELD_P0_DISABLED).',
          'errors': {
            'code': ['FIELD_P0_DISABLED'],
          },
        }, 403),
      );
      await engine().runOnce();
      final held = (await outbox().get(id))!;
      expect(held.state, OutboxState.actionRequired);
      expect(held.lastError, contains('FIELD_P0_DISABLED'));
      expect(held.payload['description'], 'Pohon menyentuh JTM');
      // Tidak dicoba lagi otomatis.
      script.add((_) => throw StateError('tidak boleh retry'));
      await engine().runOnce();
      expect(requests, hasLength(1));
    });

    test(
      'jadikan temuan: foto dibekukan, 201 dengan p0_item_id = ACK',
      () async {
        final photos = PhotoStore(rootDir: () async => dir);
        final before = await photos.save(
          ownerKey: _owner,
          draftKey: 'd',
          group: PhotoGroup.before,
          bytes: [1, 2, 3],
          capturedAt: t0,
        );
        final id = await submitter().toFinding(
          ownerKey: _owner,
          p0Id: _p0,
          workOrderId: _wo,
          draftKey: 'd',
          input: P0ToFindingInput(
            reason: 'Butuh padam, tidak bisa dikerjakan',
            location: _loc(),
            photosBefore: [before],
          ),
        );
        final entry = (await outbox().get(id))!;
        expect(entry.path, 'p0/$_p0/to-finding');
        expect(entry.media.map((m) => m.field), ['photos_before[0]']);
        script.add(
          (_) => _ok({
            'id': 'finding-1',
            'code': 'TMN-1',
            'p0_item_id': _p0,
            'validation_status': 'MENUNGGU_VALIDASI',
          }),
        );
        await engine().runOnce();
        expect((await outbox().get(id))!.state, OutboxState.acknowledged);
      },
    );

    test('rekonsiliasi P0: kunci pada path, 404 bukan bukti gagal', () async {
      final id = await submitter().create(
        ownerKey: _owner,
        groupKey: 'wo-$_wo',
        input: P0CreateInput(
          source: P0OriginType.workOrder,
          sourceId: _wo,
          description: 'Pohon menyentuh JTM',
          location: _loc(),
        ),
      );
      script.add((_) => _ok(const {}));
      await engine().runOnce();
      expect((await outbox().get(id))!.uncertain, isTrue);
      final key = (await outbox().get(id))!.clientRequestId;

      script.add((_) => _json({'message': 'tidak ditemukan'}, 404));
      await engine().runOnce();
      expect((await outbox().get(id))!.state, isNot(OutboxState.acknowledged));

      script.add((r) {
        expect(r.url.path, '/api/v1/mobile/p0/by-client-request-id/$key');
        return _ok({
          ..._p0Json(key: key),
          'submission_status': 'DITERIMA',
        }, 200);
      });
      // Penjadwalan ulang: percobaan berikutnya dilakukan setelah jeda.
      await outbox().requestReconciliationNow(id, now: t0);
      await engine().runOnce();
      expect((await outbox().get(id))!.state, OutboxState.acknowledged);
    });
  });

  group('readiness PASILA dari server', () {
    test('READY dan belum siap dibaca apa adanya', () {
      final blocked = PasilaReadiness.tryParse({
        'ready': false,
        'status': 'WORK_INCOMPLETE',
        'code': 'WORK_INCOMPLETE',
        'label': 'PASILA belum tersedia',
        'reason': 'Masih ada WO APKUK yang belum selesai.',
        'blocking_work_orders': [
          {'id': 'x', 'code': 'WO-9', 'status_label': 'Ditugaskan'},
        ],
        'forwarded_count': 1,
      })!;
      expect(blocked.ready, isFalse);
      expect(blocked.code, 'WORK_INCOMPLETE');
      expect(blocked.blockingWorkOrders, ['WO-9 (Ditugaskan)']);
      expect(blocked.forwardedCount, 1);
    });

    test('server lama tanpa blok readiness: null, tidak ditebak', () {
      expect(PasilaReadiness.tryParse(null), isNull);
      expect(PasilaReadiness.tryParse({'reason': 'x'}), isNull);
    });
  });
}
