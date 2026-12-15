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
import 'package:mobile/features/auth/data/field_auth.dart';
import 'package:mobile/features/reports/data/report_submitter.dart';
import 'package:mobile/features/work_orders/data/work_order_actions.dart';
import 'package:mobile/features/work_orders/data/work_order_read_api.dart';
import 'package:mobile/features/work_orders/data/wo_request_submitter.dart';
import 'package:mobile/features/work_orders/models/work_order.dart';
import 'package:sqflite_common_ffi/sqflite_ffi.dart';

import '../../support/fake_work_orders.dart';

const _owner = 'account:3';
const _base = 'https://example.test/api/v1/mobile';

http.Response _json(Object body, int status) => http.Response(
  jsonEncode(body),
  status,
  headers: {'content-type': 'application/json'},
);

Map<String, dynamic> _liveJson({Object? revision, Object? cycle}) => {
  'id': '00000000-0000-4000-8000-000000000003',
  'code': 'WO-APKUK-1',
  'status': 'DITUGASKAN',
  'work_type': 'PEMASANGAN_APKUK',
  'team_type': 'POSKO',
  'target': {'label': 'JP-045'},
  'target_revision': ?revision,
  'work_cycle': ?cycle,
  'priority_requeued': true,
};

void main() {
  late Directory dir;
  late LocalDatabase local;
  late OutboxMediaStore media;
  final requests = <http.Request>[];
  final script = <http.Response Function(http.Request)>[];
  final t0 = DateTime.utc(2026, 12, 15, 2);

  setUpAll(sqfliteFfiInit);
  setUp(() {
    dir = Directory.systemTemp.createTempSync('ulp_wp04_');
    local = LocalDatabase(
      dbFactory: databaseFactoryFfi,
      dbPath: '${dir.path}${Platform.pathSeparator}w.db',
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

  OutboxRepository outbox() => OutboxRepository(local, _owner);

  WorkOrderItem item({int? revision, int? cycle}) =>
      sampleActive.first.copyWith(targetRevision: revision, workCycle: cycle);

  group('parsing revisi WO', () {
    test('target_revision, work_cycle, priority_requeued dari server', () {
      final wo = LiveWorkOrder.tryParse(_liveJson(revision: 2, cycle: 3))!;
      expect(wo.targetRevision, 2);
      expect(wo.workCycle, 3);
      expect(wo.priorityRequeued, isTrue);
      final model = WorkOrderItem.fromLive(wo);
      expect(model.revisionFields, {'target_revision': 2, 'work_cycle': 3});
    });

    test('server lama tanpa field: tidak ada revisi dikirim', () {
      final wo = LiveWorkOrder.tryParse(_liveJson())!;
      expect(wo.targetRevision, isNull);
      expect(WorkOrderItem.fromLive(wo).revisionFields, isEmpty);
    });

    test('nilai tidak sah (0, negatif, teks) dianggap tidak ada', () {
      for (final bad in [0, -1, 'x', null]) {
        final wo = LiveWorkOrder.tryParse(_liveJson(revision: bad))!;
        expect(wo.targetRevision, isNull, reason: '$bad');
      }
    });
  });

  group('kode galat 409 WP-04', () {
    test('kode mesin dan current dibaca dari respons', () {
      final e = ApiHttpException.fromResponse(409, {
        'message': 'Target WO sudah diganti',
        'errors': {
          'workflow': ['x'],
          'code': ['WO_TARGET_CHANGED'],
        },
        'current': {'target_revision': 2, 'work_cycle': 1},
      });
      expect(e.code, 'WO_TARGET_CHANGED');
      expect(e.isStaleWorkOrder, isTrue);
      expect(e.current?['target_revision'], 2);
    });

    test('409 tanpa kode = konflik status biasa, bukan stale', () {
      final e = ApiHttpException.fromResponse(409, {
        'message': 'WO sudah selesai',
        'errors': {
          'workflow': ['WO sudah selesai'],
        },
      });
      expect(e.isStaleWorkOrder, isFalse);
    });

    test('403 *_DISABLED dibedakan dari 403 role dan akun nonaktif', () {
      final flag = ApiHttpException.fromResponse(403, {
        'message': 'P0 lapangan belum diaktifkan',
        'errors': {
          'code': ['FIELD_P0_DISABLED'],
        },
      });
      final role = ApiHttpException.fromResponse(403, {
        'message': 'Hanya akun tim POSKO.',
      });
      final disabled = ApiHttpException.fromResponse(403, {
        'message': 'Akun nonaktif',
        'errors': {
          'auth': ['Akun nonaktif'],
        },
      });
      expect(flag.isFeatureDisabled, isTrue);
      expect(role.isFeatureDisabled, isFalse);
      expect(disabled.isFeatureDisabled, isFalse);
      expect(disabled.kind, ApiErrorKind.accountDisabled);
    });

    test('503 skema tidak tersedia membawa Retry-After', () {
      final e = ApiHttpException.fromResponse(503, {
        'errors': {
          'code': ['VEGETATION_SCHEMA_UNAVAILABLE'],
        },
      }, retryAfterHeader: '3600');
      expect(e.isSchemaUnavailable, isTrue);
      expect(e.retryAfter, const Duration(hours: 1));
      expect(e.isRetryable, isTrue);
    });
  });

  group('revisi dibekukan di outbox', () {
    test('reschedule, limpahan, dan kendala membawa revisi/siklus', () async {
      final wo = item(revision: 2, cycle: 4);
      final submitter = WoRequestSubmitter(local);
      final ids = [
        await submitter.reschedule(
          ownerKey: _owner,
          item: wo,
          input: const RescheduleInput(
            reasonCode: 'CUACA',
            note: 'Hujan deras',
            proposedDate: '2026-12-16',
            proposedShift: 'A',
          ),
        ),
        await submitter.escalation(
          ownerKey: _owner,
          item: wo,
          input: const EscalationInput(
            targetTeam: 'ROW',
            targetWorkType: 'RABAS',
            reasonCode: 'VEGETASI_PERLU_ROW',
            note: 'Pohon dekat JTM',
          ),
        ),
        await submitter.issue(
          ownerKey: _owner,
          item: wo,
          input: const IssueInput(
            issueType: 'AKSES',
            description: 'Akses jalan tertutup longsor',
          ),
        ),
      ];
      for (final id in ids) {
        final payload = (await outbox().get(id))!.payload;
        expect(payload['target_revision'], 2);
        expect(payload['work_cycle'], 4);
      }
    });

    test('server lama: payload tidak membawa revisi', () async {
      final id = await WoRequestSubmitter(local).issue(
        ownerKey: _owner,
        item: item(),
        input: const IssueInput(
          issueType: 'AKSES',
          description: 'Akses jalan tertutup longsor',
        ),
      );
      final payload = (await outbox().get(id))!.payload;
      expect(payload.containsKey('target_revision'), isFalse);
      expect(payload.containsKey('work_cycle'), isFalse);
    });

    test(
      'mulai pekerjaan offline membawa revisi dari data yang dibekukan',
      () async {
        final starter = WorkOrderStarter(
          api: ApiClient(
            baseUrl: _base,
            client: MockClient(
              (_) async => throw http.ClientException('putus'),
            ),
          ),
          local: local,
        );
        final result = await starter.start(
          session: const FieldSession(
            token: 'tok',
            account: {'id': 3},
            bootstrap: {},
          ),
          item: item(revision: 2, cycle: 1),
        );
        expect(result, isA<StartQueued>());
        final queued = (await outbox().pending()).single;
        expect(queued.kind, 'WO_START');
        expect(queued.payload['target_revision'], 2);
        expect(queued.payload['work_cycle'], 1);
      },
    );

    test('laporan WO membawa revisi dan foto tersimpan permanen', () async {
      final photos = PhotoStore(rootDir: () async => dir);
      Future<StoredPhoto> photo(PhotoGroup g, int seed) => photos.save(
        ownerKey: _owner,
        draftKey: 'd',
        group: g,
        bytes: [1, 2, 3, seed],
        capturedAt: t0,
      );
      final id =
          await ReportSubmitter(
            local: local,
            media: media,
            photos: photos,
          ).submitWorkReport(
            ownerKey: _owner,
            item: item(revision: 2, cycle: 3),
            draftKey: 'd',
            input: WorkReportInput(
              reportType: 'PEMASANGAN_SELESAI',
              personnelIds: const ['p1'],
              location: ActualLocation(
                point: const GeoPoint(-5.2, 105.4),
                accuracyM: 8,
                capturedAt: t0,
              ),
              photos: [
                await photo(PhotoGroup.before, 1),
                await photo(PhotoGroup.after, 2),
              ],
              occurredAt: t0,
              installedQuantity: 3,
            ),
          );
      final entry = (await outbox().get(id))!;
      expect(entry.payload['target_revision'], 2);
      expect(entry.payload['work_cycle'], 3);
    });
  });

  group('409 WO_TARGET_CHANGED / WO_CYCLE_CHANGED saat sinkronisasi', () {
    for (final code in staleWorkOrderCodes) {
      test('$code: ditahan, tidak di-retry, foto dan payload utuh', () async {
        final photos = PhotoStore(rootDir: () async => dir);
        final before = await photos.save(
          ownerKey: _owner,
          draftKey: 'd',
          group: PhotoGroup.before,
          bytes: [9, 9, 9],
          capturedAt: t0,
        );
        final after = await photos.save(
          ownerKey: _owner,
          draftKey: 'd',
          group: PhotoGroup.after,
          bytes: [8, 8, 8],
          capturedAt: t0,
        );
        final id =
            await ReportSubmitter(
              local: local,
              media: media,
              photos: photos,
            ).submitWorkReport(
              ownerKey: _owner,
              item: item(revision: 1, cycle: 1),
              draftKey: 'd',
              input: WorkReportInput(
                reportType: 'PEMASANGAN_SELESAI',
                personnelIds: const ['p1'],
                location: ActualLocation(
                  point: const GeoPoint(-5.2, 105.4),
                  accuracyM: 8,
                  capturedAt: t0,
                ),
                photos: [before, after],
                occurredAt: t0,
                installedQuantity: 3,
              ),
            );
        final frozen = (await outbox().get(id))!;
        script.add(
          (_) => _json({
            'message': 'Target berubah',
            'errors': {
              'workflow': ['x'],
              'code': [code],
            },
            'current': {'target_revision': 2, 'work_cycle': 2},
          }, 409),
        );
        await engine().runOnce();

        final held = (await outbox().get(id))!;
        expect(held.state, OutboxState.actionRequired);
        expect(held.lastStatusCode, 409);
        expect(held.lastError, contains('Muat ulang WO'));
        expect(held.fieldErrors['code'], [code]);
        expect(held.clientRequestId, frozen.clientRequestId);
        expect(held.payload['target_revision'], 1);
        expect(held.media, hasLength(2));
        for (final ref in held.media) {
          expect(File(ref.path).existsSync(), isTrue);
        }

        // Putaran berikutnya tidak mengirim ulang kiriman yang ditahan.
        script.add((_) => throw StateError('tidak boleh mengirim ulang'));
        await engine().runOnce();
        expect(requests, hasLength(1));
      });
    }
  });

  group('kiriman basi terhadap WO terkini', () {
    OutboxEntry entry(Map<String, dynamic> payload) => OutboxEntry(
      id: 1,
      clientRequestId: 'k',
      kind: 'WO_REPORT',
      path: 'work-orders/x/reports',
      payload: payload,
      formVersion: 1,
      state: OutboxState.queued,
      attempts: 0,
      createdAt: t0,
      media: const [],
    );

    test('revisi atau siklus berbeda = basi', () {
      final pending = WoPendingWork(
        entries: [
          entry({'target_revision': 1, 'work_cycle': 1}),
        ],
      );
      expect(pending.staleFor(item(revision: 2, cycle: 1)), hasLength(1));
      expect(pending.staleFor(item(revision: 1, cycle: 2)), hasLength(1));
      expect(pending.staleFor(item(revision: 1, cycle: 1)), isEmpty);
    });

    test('tanpa revisi pada kiriman tetapi WO pernah diganti = basi', () {
      final pending = WoPendingWork(entries: [entry({})]);
      expect(pending.staleFor(item(revision: 2, cycle: 1)), hasLength(1));
      expect(pending.staleFor(item(revision: 1, cycle: 1)), isEmpty);
      expect(pending.staleFor(item()), isEmpty);
    });

    test('WoActions menampilkan peringatan dan tidak membuang kiriman', () {
      final pending = WoPendingWork(
        entries: [
          entry({'target_revision': 1, 'work_cycle': 1}),
        ],
      );
      final actions = WoActions.of(item(revision: 2, cycle: 1), pending);
      expect(actions.staleWarning, contains('tidak dikirim ke target baru'));
      final clean = WoActions.of(item(revision: 1, cycle: 1), pending);
      expect(clean.staleWarning, isNull);
    });
  });
}
