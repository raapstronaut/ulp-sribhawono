import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:mobile/core/location/geo_point.dart';
import 'package:mobile/core/media/photo_group.dart';
import 'package:mobile/core/media/photo_store.dart';
import 'package:mobile/core/storage/local_database.dart';
import 'package:mobile/core/storage/outbox_repository.dart';
import 'package:mobile/core/sync/outbox_media_store.dart';
import 'package:mobile/features/reports/data/report_submitter.dart';
import 'package:sqflite_common_ffi/sqflite_ffi.dart';

import '../../support/fake_work_orders.dart';

void main() {
  late Directory dir;
  late LocalDatabase local;
  late PhotoStore photos;
  const owner = 'account:7';
  const draft = 'wo-x-PEMASANGAN_SELESAI';
  final t0 = DateTime.utc(2026, 11, 30, 2);

  setUpAll(sqfliteFfiInit);
  setUp(() {
    dir = Directory.systemTemp.createTempSync('ulp_submit_');
    local = LocalDatabase(
      dbFactory: databaseFactoryFfi,
      dbPath: '${dir.path}${Platform.pathSeparator}submit.db',
    );
    photos = PhotoStore(rootDir: () async => dir);
  });
  tearDown(() async {
    await local.close();
    try {
      dir.deleteSync(recursive: true);
    } on FileSystemException {
      // Windows bisa masih memegang file sesaat.
    }
  });

  Future<WorkReportInput> input() async {
    final before = await photos.save(
      ownerKey: owner,
      draftKey: draft,
      group: PhotoGroup.before,
      bytes: [1, 2, 3],
      capturedAt: t0,
    );
    final after = await photos.save(
      ownerKey: owner,
      draftKey: draft,
      group: PhotoGroup.after,
      bytes: [4, 5, 6],
      capturedAt: t0,
    );
    return WorkReportInput(
      reportType: 'PEMASANGAN_SELESAI',
      personnelIds: const ['p1'],
      location: ActualLocation(
        point: const GeoPoint(-5.2, 105.7),
        accuracyM: 5,
        capturedAt: t0,
      ),
      photos: [before, after],
      occurredAt: t0,
      installedQuantity: 2,
    );
  }

  test(
    'SUBMIT: foto dibekukan dengan SHA-256, draf foto dibersihkan',
    () async {
      final id =
          await ReportSubmitter(
            local: local,
            media: OutboxMediaStore(rootDir: () async => dir),
            photos: photos,
          ).submitWorkReport(
            ownerKey: owner,
            item: sampleActive.first,
            draftKey: draft,
            input: await input(),
          );

      final entry = (await OutboxRepository(local, owner).get(id))!;
      expect(entry.formVersion, workReportFormVersion);
      expect(entry.groupKey, 'wo-${sampleActive.first.id}');
      expect(entry.payload['occurred_at'], '2026-11-30T02:00:00.000Z');
      expect(entry.payload.containsKey('notes'), isFalse);
      for (final ref in entry.media) {
        expect(await OutboxMediaStore.verify(ref), isNull);
      }
      expect(await photos.list(owner, draft), isEmpty);
    },
  );

  test('transaksi gagal: salinan dibuang, foto draf tetap utuh', () async {
    final data = await input();
    final brokenLocal = LocalDatabase(
      dbFactory: databaseFactoryFfi,
      dbPath: '${dir.path}${Platform.pathSeparator}rusak.db',
      migrations: [(db) async {}], // tanpa tabel outbox → INSERT gagal
    );
    addTearDown(brokenLocal.close);

    await expectLater(
      ReportSubmitter(
        local: brokenLocal,
        media: OutboxMediaStore(rootDir: () async => dir),
        photos: photos,
      ).submitWorkReport(
        ownerKey: owner,
        item: sampleActive.first,
        draftKey: draft,
        input: data,
      ),
      throwsA(anything),
    );

    expect(await photos.list(owner, draft), hasLength(2));
    final outboxDir = Directory('${dir.path}${Platform.pathSeparator}outbox');
    final leftovers = outboxDir.existsSync()
        ? outboxDir.listSync(recursive: true).whereType<File>().toList()
        : <File>[];
    expect(leftovers, isEmpty);
  });

  test('jenis laporan yang tidak berlaku untuk WO ditolak', () async {
    final data = await input();
    await expectLater(
      ReportSubmitter(
        local: local,
        media: OutboxMediaStore(rootDir: () async => dir),
        photos: photos,
      ).submitWorkReport(
        ownerKey: owner,
        item: sampleActive.first,
        draftKey: draft,
        input: WorkReportInput(
          reportType: 'PEKERJAAN_SELESAI',
          personnelIds: data.personnelIds,
          location: data.location,
          photos: data.photos,
          occurredAt: data.occurredAt,
        ),
      ),
      throwsArgumentError,
    );
    expect(await OutboxRepository(local, owner).pendingCount(), 0);
  });
}
