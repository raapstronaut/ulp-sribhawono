import 'dart:convert';
import 'dart:io';

import 'package:crypto/crypto.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:mobile/core/media/photo_group.dart';
import 'package:mobile/core/media/photo_store.dart';
import 'package:mobile/core/storage/account_local_store.dart';
import 'package:mobile/core/storage/draft_repository.dart';
import 'package:mobile/core/storage/local_database.dart';
import 'package:mobile/core/storage/local_schema.dart';
import 'package:mobile/core/storage/outbox_repository.dart';
import 'package:sqflite_common_ffi/sqflite_ffi.dart';

const _a = 'account:1';
const _b = 'account:2';

void main() {
  late Directory dir;
  late String path;
  final opened = <LocalDatabase>[];

  LocalDatabase open({List<LocalMigration>? migrations}) {
    final db = LocalDatabase(
      dbFactory: databaseFactoryFfi,
      dbPath: path,
      migrations: migrations,
    );
    opened.add(db);
    return db;
  }

  setUpAll(sqfliteFfiInit);
  setUp(() {
    dir = Directory.systemTemp.createTempSync('ulp_sqlite_');
    path = '${dir.path}${Platform.pathSeparator}test.db';
  });
  tearDown(() async {
    for (final db in opened) {
      await db.close();
    }
    opened.clear();
    try {
      dir.deleteSync(recursive: true);
    } on FileSystemException {
      // Windows bisa masih memegang file sesaat.
    }
  });

  final t0 = DateTime.utc(2026, 11, 29, 2);

  NewSubmission report({
    String? key,
    String? draftKey,
    String? group,
    int? dependsOn,
    List<MediaRef> media = const [],
    String kind = 'WO_REPORT',
  }) => NewSubmission(
    kind: kind,
    path: 'work-orders/wo-1/reports',
    payload: {'report_type': 'PEMASANGAN_SELESAI', 'installed_quantity': 3},
    formVersion: 1,
    clientRequestId: key,
    draftKey: draftKey,
    groupKey: group,
    dependsOn: dependsOn,
    media: media,
  );

  MediaRef media(String field, [String file = '/foto/a.jpg']) => MediaRef(
    field: field,
    path: file,
    sha256: 'abc',
    sizeBytes: 1000,
    capturedAt: t0,
  );

  group('skema dan migrasi', () {
    test(
      'database baru: semua tabel, versi skema, foreign key aktif',
      () async {
        final db = await open().database;
        final tables = (await db.rawQuery(
          "SELECT name FROM sqlite_master WHERE type = 'table'",
        )).map((r) => r['name']).toSet();
        expect(
          tables,
          containsAll([
            'work_order_cache',
            'reference_cache',
            'drafts',
            'outbox',
            'media',
            'sync_meta',
          ]),
        );
        expect(await db.getVersion(), LocalSchema.version);
        expect(
          (await db.rawQuery('PRAGMA foreign_keys')).first.values.first,
          1,
        );
      },
    );

    test('naik versi: data lama tetap, kolom baru ada', () async {
      final v1 = open();
      await AccountLocalStore(v1, _a).outbox.enqueue(report(key: 'k-1'));
      await v1.close();

      final v2 = open(
        migrations: [
          ...LocalSchema.migrations,
          (db) => db.execute('ALTER TABLE outbox ADD COLUMN note TEXT'),
        ],
      );
      final db = await v2.database;
      expect(await db.getVersion(), LocalSchema.version + 1);
      expect(await AccountLocalStore(v2, _a).outbox.pendingCount(), 1);
      final columns = (await db.rawQuery('PRAGMA table_info(outbox)'))
          .map((c) => c['name']);
      expect(columns, contains('note'));
    });

    test('migrasi gagal dibatalkan utuh, data dan versi lama aman', () async {
      final v1 = open();
      await AccountLocalStore(v1, _a).outbox.enqueue(report(key: 'k-1'));
      await v1.close();

      final broken = open(
        migrations: [
          ...LocalSchema.migrations,
          (db) async {
            await db.execute('CREATE TABLE setengah (x INTEGER)');
            throw StateError('migrasi rusak');
          },
        ],
      );
      await expectLater(broken.database, throwsA(anything));
      await broken.close();

      final again = open();
      final db = await again.database;
      expect(await db.getVersion(), LocalSchema.version);
      expect(await AccountLocalStore(again, _a).outbox.pendingCount(), 1);
      final tables = (await db.rawQuery(
        "SELECT name FROM sqlite_master WHERE name = 'setengah'",
      ));
      expect(tables, isEmpty);
    });

    test('turun versi ditolak tanpa menghapus data', () async {
      final newer = open(
        migrations: [...LocalSchema.migrations, (db) async {}],
      );
      await AccountLocalStore(newer, _a).outbox.enqueue(report(key: 'k-1'));
      await newer.close();

      final older = open();
      await expectLater(older.database, throwsA(isA<LocalSchemaException>()));
      await older.close();

      final reopened = open(
        migrations: [...LocalSchema.migrations, (db) async {}],
      );
      expect(await AccountLocalStore(reopened, _a).outbox.pendingCount(), 1);
    });
  });

  group('tanpa token/password', () {
    test(
      'data berisi token atau password ditolak di semua repository',
      () async {
        final store = AccountLocalStore(open(), _a);
        await expectLater(
          store.references.saveBootstrap({
            'team': {'id': 't', 'token': 'rahasia'},
          }, fetchedAt: t0),
          throwsA(isA<LocalSecretException>()),
        );
        await expectLater(
          store.drafts.save(
            const Draft(
              draftKey: 'd',
              kind: 'WO_REPORT',
              formVersion: 1,
              payload: {'password': 'x'},
            ),
          ),
          throwsA(isA<LocalSecretException>()),
        );
        await expectLater(
          store.workOrders.replaceFeed('active', [
            {'id': 'wo-1', 'Authorization': 'Bearer x'},
          ], fetchedAt: t0),
          throwsA(isA<LocalSecretException>()),
        );
      },
    );

    test('file database tidak memuat token sesi setelah dipakai', () async {
      const token = '42|token-sanctum-asli-jangan-disimpan';
      final local = open();
      final store = AccountLocalStore(local, _a);
      // Data yang dipakai aplikasi: bootstrap, feed, draf, outbox.
      await store.references.saveBootstrap({
        'team': {'id': 't', 'name': 'Tim'},
        'personnel': [
          {'id': 'p1', 'name': 'Budi'},
        ],
      }, fetchedAt: t0);
      await store.workOrders.replaceFeed('active', [
        {'id': 'wo-1', 'code': 'WO-1'},
      ], fetchedAt: t0);
      await store.outbox.enqueue(report());
      await local.close();

      final bytes = await File(path).readAsBytes();
      expect(latin1.decode(bytes, allowInvalid: true), isNot(contains(token)));
      expect(latin1.decode(bytes, allowInvalid: true), contains('Budi'));
    });
  });

  group('cache WO', () {
    test('urutan server, detail dipertahankan, WO hilang dibuang', () async {
      final repo = AccountLocalStore(open(), _a).workOrders;
      await repo.replaceFeed('active', [
        {'id': 'wo-1', 'code': 'A'},
        {'id': 'wo-2', 'code': 'B'},
        {'id': 'wo-3', 'code': 'C'},
      ], fetchedAt: t0);
      await repo.saveDetail('wo-2', {
        'id': 'wo-2',
        'reports': [],
      }, fetchedAt: t0);

      await repo.replaceFeed('active', [
        {'id': 'wo-2', 'code': 'B2'},
        {'id': 'wo-1', 'code': 'A'},
      ], fetchedAt: t0.add(const Duration(minutes: 5)));

      final feed = await repo.feed('active');
      expect(feed.map((w) => w['code']), ['B2', 'A']);
      expect(await repo.detail('wo-2'), isNotNull);
      expect(await repo.detail('wo-3'), isNull);
      expect(
        await repo.lastFetchedAt('active'),
        t0.add(const Duration(minutes: 5)),
      );
    });

    test('WO pindah dari aktif ke riwayat', () async {
      final repo = AccountLocalStore(open(), _a).workOrders;
      await repo.replaceFeed('active', [
        {'id': 'wo-1'},
      ], fetchedAt: t0);
      await repo.replaceFeed('history', [
        {'id': 'wo-1', 'status': 'SELESAI'},
      ], fetchedAt: t0);
      expect(await repo.feed('history'), hasLength(1));
      expect(await repo.feed('active'), isEmpty);
    });

    test('akun lain tidak melihat dan tidak bisa menghapus cache', () async {
      final local = open();
      await AccountLocalStore(local, _a).workOrders.replaceFeed('active', [
        {'id': 'wo-1'},
      ], fetchedAt: t0);
      final other = AccountLocalStore(local, _b).workOrders;
      expect(await other.feed('active'), isEmpty);
      expect(await other.detail('wo-1'), isNull);
      await other.clear();
      expect(
        await AccountLocalStore(local, _a).workOrders.feed('active'),
        hasLength(1),
      );
    });
  });

  group('cache referensi', () {
    test('bagian bootstrap yang dikenal saja yang disimpan', () async {
      final repo = AccountLocalStore(open(), _a).references;
      await repo.saveBootstrap({
        'team': {'id': 't', 'name': 'Tim Uji'},
        'personnel': [
          {'id': 'p1', 'name': 'Budi'},
        ],
        'reference_codes': {
          'RESCHEDULE_REASON': [
            {'code': 'CUACA', 'label': 'Cuaca buruk'},
          ],
        },
        'lain_lain': {'x': 1},
      }, fetchedAt: t0);

      expect((await repo.personnel()).single['name'], 'Budi');
      expect(
        (await repo.referenceCodes('RESCHEDULE_REASON')).single['code'],
        'CUACA',
      );
      expect(await repo.referenceCodes('PASILA_FINDING'), isEmpty);
      expect((await repo.bootstrap()).keys, isNot(contains('lain_lain')));
      expect(await repo.lastFetchedAt(), t0);
    });

    test('dipisah per akun', () async {
      final local = open();
      await AccountLocalStore(local, _a).references.saveBootstrap({
        'personnel': [
          {'id': 'p1'},
        ],
      }, fetchedAt: t0);
      expect(
        await AccountLocalStore(local, _b).references.personnel(),
        isEmpty,
      );
    });
  });

  group('draf', () {
    test('simpan, perbarui (waktu dibuat tetap), daftar, hapus', () async {
      final repo = AccountLocalStore(open(), _a).drafts;
      Draft draft(int qty) => Draft(
        draftKey: 'wo-1-PEMASANGAN_SELESAI',
        kind: 'WO_REPORT',
        workOrderId: 'wo-1',
        formVersion: 1,
        payload: {'installed_quantity': qty},
      );

      await repo.save(draft(2), now: t0);
      await repo.save(draft(3), now: t0.add(const Duration(minutes: 1)));

      final saved = (await repo.get('wo-1-PEMASANGAN_SELESAI'))!;
      expect(saved.payload['installed_quantity'], 3);
      expect(saved.createdAt, t0);
      expect(saved.updatedAt, t0.add(const Duration(minutes: 1)));
      expect(await repo.list(), hasLength(1));

      await repo.delete('wo-1-PEMASANGAN_SELESAI');
      expect(await repo.get('wo-1-PEMASANGAN_SELESAI'), isNull);
    });
  });

  group('outbox', () {
    test('SUBMIT: payload beku + kunci + foto + draf terhapus dalam satu transaksi', () async {
      final store = AccountLocalStore(open(), _a);
      await store.drafts.save(
        const Draft(
          draftKey: 'd1',
          kind: 'WO_REPORT',
          formVersion: 1,
          payload: {},
        ),
      );

      final id = await store.outbox.enqueue(
        report(
          draftKey: 'd1',
          media: [
            media('photos_before[0]'),
            media('photos_after[0]', '/foto/b.jpg'),
          ],
        ),
        now: t0,
      );

      final entry = (await store.outbox.get(id))!;
      expect(entry.state, OutboxState.queued);
      expect(entry.clientRequestId, matches(RegExp(r'^[0-9a-f-]{36}$')));
      expect(entry.payload['client_request_id'], entry.clientRequestId);
      expect(entry.payload['installed_quantity'], 3);
      expect(entry.media.map((m) => m.field), [
        'photos_before[0]',
        'photos_after[0]',
      ]);
      expect(await store.drafts.get('d1'), isNull);
    });

    test(
      'kunci ganda ditolak dan draf tidak ikut terhapus (rollback)',
      () async {
        final store = AccountLocalStore(open(), _a);
        await store.outbox.enqueue(report(key: 'k-1'));
        await store.drafts.save(
          const Draft(
            draftKey: 'd2',
            kind: 'WO_REPORT',
            formVersion: 1,
            payload: {},
          ),
        );

        await expectLater(
          store.outbox.enqueue(report(key: 'k-1', draftKey: 'd2')),
          throwsA(isA<DatabaseException>()),
        );
        expect(await store.drafts.get('d2'), isNotNull);
        expect(await store.outbox.pendingCount(), 1);
      },
    );

    test(
      'kiriman belum diterima server tidak bisa dihapus (trigger)',
      () async {
        final local = open();
        final id = await AccountLocalStore(local, _a).outbox.enqueue(report());
        final db = await local.database;
        await expectLater(
          db.delete('outbox', where: 'id = ?', whereArgs: [id]),
          throwsA(isA<DatabaseException>()),
        );
      },
    );

    test('FIFO, jadwal backoff, dan percobaan', () async {
      final outbox = AccountLocalStore(open(), _a).outbox;
      final first = await outbox.enqueue(report(), now: t0);
      final second = await outbox.enqueue(report(), now: t0);

      expect((await outbox.nextReady(now: t0))!.id, first);
      await outbox.markSending(first, now: t0);
      await outbox.markRetryable(
        first,
        statusCode: 503,
        error: 'Server Error',
        now: t0,
      );

      // Yang pertama menunggu backoff 30 dtk; yang kedua boleh jalan.
      expect((await outbox.nextReady(now: t0))!.id, second);
      final retry = (await outbox.get(first))!;
      expect(retry.attempts, 1);
      expect(retry.nextAttemptAt, t0.add(const Duration(seconds: 30)));
      expect(retry.state.label, 'Menunggu jaringan / mencoba lagi');

      await outbox.markSending(second, now: t0);
      await outbox.markAcknowledged(second, serverId: 'r2', now: t0);
      expect(await outbox.nextReady(now: t0), isNull);
      expect(
        (await outbox.nextReady(now: t0.add(const Duration(seconds: 30))))!.id,
        first,
      );
    });

    test('backoff naik dua kali lipat sampai maksimal 30 menit', () {
      expect(OutboxRepository.backoff(1), const Duration(seconds: 30));
      expect(OutboxRepository.backoff(2), const Duration(minutes: 1));
      expect(OutboxRepository.backoff(4), const Duration(minutes: 4));
      expect(OutboxRepository.backoff(20), const Duration(minutes: 30));
    });

    test('429 memakai Retry-After dari server', () async {
      final outbox = AccountLocalStore(open(), _a).outbox;
      final id = await outbox.enqueue(report(), now: t0);
      await outbox.markSending(id, now: t0);
      await outbox.markRetryable(
        id,
        statusCode: 429,
        error: 'Terlalu banyak',
        retryAfter: const Duration(seconds: 90),
        now: t0,
      );
      expect(
        (await outbox.get(id))!.nextAttemptAt,
        t0.add(const Duration(seconds: 90)),
      );
    });

    test('PASILA: penutupan menunggu semua temuan sesi diterima', () async {
      final outbox = AccountLocalStore(open(), _a).outbox;
      final finding = await outbox.enqueue(
        report(kind: 'PASILA_FINDING', group: 'pasila-s1'),
        now: t0,
      );
      final close = await outbox.enqueue(
        report(kind: 'PASILA_CLOSE', group: 'pasila-s1'),
        now: t0,
      );

      await outbox.markSending(finding, now: t0);
      await outbox.markRetryable(finding, error: 'offline', now: t0);
      // Temuan belum terkirim → penutupan tidak boleh dikirim.
      expect(
        await outbox.nextReady(now: t0.add(const Duration(seconds: 5))),
        isNull,
      );

      await outbox.markSending(
        finding,
        now: t0.add(const Duration(minutes: 1)),
      );
      await outbox.markAcknowledged(finding, now: t0);
      expect((await outbox.nextReady(now: t0))!.id, close);
    });

    test('dependsOn: menunggu kiriman induk diterima', () async {
      final outbox = AccountLocalStore(open(), _a).outbox;
      final parent = await outbox.enqueue(report(), now: t0);
      final child = await outbox.enqueue(report(dependsOn: parent), now: t0);

      await outbox.markSending(parent, now: t0);
      await outbox.markActionRequired(
        parent,
        statusCode: 409,
        error: 'konflik',
        now: t0,
      );
      expect(await outbox.nextReady(now: t0), isNull);

      await outbox.retryNow(parent, now: t0);
      await outbox.markSending(parent, now: t0);
      await outbox.markAcknowledged(parent, now: t0);
      expect((await outbox.nextReady(now: t0))!.id, child);
    });

    test('409 → perlu tindakan; Kirim Ulang memakai kunci yang sama', () async {
      final outbox = AccountLocalStore(open(), _a).outbox;
      final id = await outbox.enqueue(report(key: 'k-sama'), now: t0);
      await outbox.markSending(id, now: t0);
      await outbox.markActionRequired(
        id,
        statusCode: 409,
        error: 'WO berstatus Selesai',
        fieldErrors: {
          'workflow': ['WO berstatus Selesai'],
        },
        now: t0,
      );
      final failed = (await outbox.get(id))!;
      expect(failed.state, OutboxState.actionRequired);
      expect(failed.fieldErrors['workflow'], ['WO berstatus Selesai']);
      expect(await outbox.nextReady(now: t0), isNull);

      await outbox.retryNow(id, now: t0);
      final again = (await outbox.nextReady(now: t0))!;
      expect(again.clientRequestId, 'k-sama');
      expect(again.payload['client_request_id'], 'k-sama');
    });

    test('422 → perbaikan jadi kiriman baru; yang lama SUPERSEDED', () async {
      final outbox = AccountLocalStore(open(), _a).outbox;
      final id = await outbox.enqueue(report(key: 'k-lama'), now: t0);
      await outbox.markSending(id, now: t0);
      await outbox.markRejected(id, error: 'Foto wajib', now: t0);
      expect(await outbox.pendingCount(), 1);
      await expectLater(outbox.retryNow(id), throwsStateError);

      final newId = await outbox.supersedeRejected(id, report(), now: t0);

      expect((await outbox.get(id))!.state, OutboxState.superseded);
      final fresh = (await outbox.get(newId))!;
      expect(fresh.clientRequestId, isNot('k-lama'));
      expect(await outbox.pendingCount(), 1);
    });

    test('status tidak sah: kirim ulang yang sudah ACK ditolak', () async {
      final outbox = AccountLocalStore(open(), _a).outbox;
      final id = await outbox.enqueue(report(), now: t0);
      await outbox.markSending(id, now: t0);
      await outbox.markAcknowledged(id, now: t0);
      await expectLater(outbox.markSending(id), throwsStateError);
      await expectLater(outbox.retryNow(id), throwsStateError);
    });

    test(
      'aplikasi mati saat SENDING → dijadwalkan ulang, kunci sama',
      () async {
        final local = open();
        final outbox = AccountLocalStore(local, _a).outbox;
        final id = await outbox.enqueue(report(key: 'k-crash'), now: t0);
        await outbox.markSending(id, now: t0);
        await local.close();

        final restarted = AccountLocalStore(open(), _a).outbox;
        expect(await restarted.recoverInterrupted(now: t0), 1);
        final entry = (await restarted.nextReady(now: t0))!;
        expect(entry.clientRequestId, 'k-crash');
        expect(entry.state, OutboxState.retryableError);
      },
    );

    test('retensi hanya membuang yang sudah ACK dan cukup lama', () async {
      final outbox = AccountLocalStore(open(), _a).outbox;
      final done = await outbox.enqueue(
        report(media: [media('photos_before[0]', '/foto/lama.jpg')]),
        now: t0,
      );
      await outbox.enqueue(
        report(media: [media('photos_before[0]', '/foto/tertunda.jpg')]),
        now: t0,
      );
      await outbox.markSending(done, now: t0);
      await outbox.markAcknowledged(done, now: t0);

      final paths = await outbox.purgeAcknowledged(
        before: t0.add(const Duration(days: 7)),
      );

      expect(paths, ['/foto/lama.jpg']);
      expect(await outbox.get(done), isNull);
      expect(await outbox.pendingCount(), 1);
      expect(
        (await outbox.pending()).single.media.single.path,
        '/foto/tertunda.jpg',
      );
    });

    test('isolasi akun: antrean, hitungan, dan dependensi', () async {
      final local = open();
      final mine = AccountLocalStore(local, _a).outbox;
      final id = await mine.enqueue(report(), now: t0);
      final theirs = AccountLocalStore(local, _b).outbox;

      expect(await theirs.nextReady(now: t0), isNull);
      expect(await theirs.pending(), isEmpty);
      expect(await theirs.get(id), isNull);
      expect(await SqliteOutboxStore(local).pendingCount(_a), 1);
      expect(await SqliteOutboxStore(local).pendingCount(_b), 0);
      await expectLater(theirs.markSending(id), throwsStateError);
      await expectLater(
        theirs.enqueue(report(dependsOn: id)),
        throwsArgumentError,
      );
    });

    test('outbox bertahan setelah database ditutup dan dibuka lagi', () async {
      final local = open();
      await AccountLocalStore(
        local,
        _a,
      ).outbox.enqueue(report(media: [media('photos_after[0]')]), now: t0);
      await local.close();

      final pending = await AccountLocalStore(open(), _a).outbox.pending();
      expect(pending.single.media.single.field, 'photos_after[0]');
    });
  });

  group('referensi foto dan metadata sinkron', () {
    test('mediaRefFor menghitung SHA-256 file foto', () async {
      final file = File('${dir.path}${Platform.pathSeparator}foto.jpg')
        ..writeAsBytesSync([1, 2, 3, 4]);
      final ref = await mediaRefFor(
        StoredPhoto(
          id: 'foto.jpg',
          group: PhotoGroup.before,
          path: file.path,
          capturedAt: t0,
          sizeBytes: 4,
        ),
        'photos_before[0]',
      );
      expect(ref.sha256, sha256.convert([1, 2, 3, 4]).toString());
      expect(ref.sizeBytes, 4);
      expect(ref.field, 'photos_before[0]');
    });

    test('sync meta per akun', () async {
      final local = open();
      final meta = AccountLocalStore(local, _a).syncMeta;
      await meta.setTime('outbox.last_run_at', t0);
      await meta.set('outbox.last_result', 'OK');
      expect(await meta.getTime('outbox.last_run_at'), t0);
      expect(await meta.get('outbox.last_result'), 'OK');
      expect(
        await AccountLocalStore(local, _b).syncMeta.get('outbox.last_result'),
        isNull,
      );
    });
  });
}
