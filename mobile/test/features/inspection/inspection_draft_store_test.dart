import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:mobile/core/media/photo_group.dart';
import 'package:mobile/core/media/photo_store.dart';
import 'package:mobile/core/storage/draft_repository.dart';
import 'package:mobile/core/storage/local_database.dart';
import 'package:mobile/features/auth/data/field_role.dart';
import 'package:mobile/features/inspection/data/inspection_draft_store.dart';
import 'package:sqflite_common_ffi/sqflite_ffi.dart';

void main() {
  late Directory root;
  late Directory photoRoot;
  late String dbPath;
  final opened = <LocalDatabase>[];

  LocalDatabase open() {
    final local = LocalDatabase(dbFactory: databaseFactoryFfi, dbPath: dbPath);
    opened.add(local);
    return local;
  }

  InspectionDraftStore store(
    LocalDatabase local, {
    String owner = 'account:7',
    FieldRole role = FieldRole.inspeksi,
  }) => InspectionDraftStore(
    local: local,
    photos: PhotoStore(rootDir: () async => photoRoot),
    ownerKey: owner,
    role: role,
  );

  setUpAll(sqfliteFfiInit);
  setUp(() {
    root = Directory.systemTemp.createTempSync('ulp_inspection_draft_');
    photoRoot = Directory('${root.path}${Platform.pathSeparator}photos')
      ..createSync();
    dbPath = '${root.path}${Platform.pathSeparator}test.db';
  });
  tearDown(() async {
    for (final local in opened) {
      await local.close();
    }
    opened.clear();
    try {
      root.deleteSync(recursive: true);
    } on FileSystemException {
      // Windows may briefly keep SQLite handles open after close.
    }
  });

  test(
    'draft, foto persisten dan ID retry sama setelah database dibuka ulang',
    () async {
      final before = store(open());
      final photo = await before.photos.save(
        ownerKey: before.ownerKey,
        draftKey: before.draftKey,
        group: PhotoGroup.finding,
        bytes: [1, 2, 3, 4],
        capturedAt: DateTime.utc(2026, 12, 10),
      );
      await before.save(
        InspectionVisitDraft(
          clientRequestId: 'stable-inspection-request',
          retryLocked: true,
          fields: {
            'penyulang_id': 'feeder-1',
            'personnel_ids': ['person-1'],
            'findings': [
              {'local_id': 'finding-1', 'photo_id': photo.id},
            ],
          },
        ),
      );
      await opened.last.close();

      final restarted = store(open());
      final restored = await restarted.load();
      expect(restored?.clientRequestId, 'stable-inspection-request');
      expect(restored?.retryLocked, isTrue);
      expect(restored?.fields['penyulang_id'], 'feeder-1');
      expect(restored?.fields['personnel_ids'], ['person-1']);
      expect(restored?.fields['findings'][0]['photo_id'], photo.id);
      final restoredPhoto = (await restarted.listPhotos()).single;
      expect(restoredPhoto.id, photo.id);
      expect(await restoredPhoto.file.exists(), isTrue);
    },
  );

  test('draft dipisah menurut akun dan role', () async {
    final inspector = store(open());
    await inspector.save(
      const InspectionVisitDraft(
        clientRequestId: 'request-a',
        fields: {'summary': 'Area diperiksa'},
      ),
    );

    expect(await store(open(), owner: 'account:8').load(), isNull);
    expect(await store(open(), role: FieldRole.row).load(), isNull);
    expect((await store(open()).load())?.clientRequestId, 'request-a');
  });

  test('foto dan draft dibersihkan setelah server accepted', () async {
    final draftStore = store(open());
    final photo = await draftStore.photos.save(
      ownerKey: draftStore.ownerKey,
      draftKey: draftStore.draftKey,
      group: PhotoGroup.finding,
      bytes: [5, 6, 7],
      capturedAt: DateTime.utc(2026, 12, 10),
    );
    await draftStore.save(
      InspectionVisitDraft(
        clientRequestId: 'accepted-request',
        fields: {
          'findings': [
            {'photo_id': photo.id},
          ],
        },
      ),
    );
    expect(await photo.file.exists(), isTrue);

    await draftStore.save(
      InspectionVisitDraft(
        clientRequestId: 'accepted-request',
        fields: {
          'findings': [
            {'photo_id': photo.id},
          ],
        },
        retryLocked: true,
        serverAccepted: true,
      ),
    );
    await draftStore.clearAfterServerAccepted();

    expect(await draftStore.load(), isNull);
    expect(await draftStore.listPhotos(), isEmpty);
    expect(await photo.file.exists(), isFalse);
  });

  test(
    'draft versi yang tidak dikenal ditolak tanpa menghapus datanya',
    () async {
      final draftStore = store(open());
      await DraftRepository(open(), draftStore.ownerKey).save(
        Draft(
          draftKey: draftStore.draftKey,
          kind: inspectionVisitDraftKind,
          formVersion: inspectionVisitDraftVersion + 1,
          payload: const {'client_request_id': 'future-request', 'fields': {}},
        ),
      );

      await expectLater(
        draftStore.load(),
        throwsA(isA<UnsupportedInspectionDraftException>()),
      );
      expect(
        (await DraftRepository(
          open(),
          draftStore.ownerKey,
        ).get(draftStore.draftKey))?.payload['client_request_id'],
        'future-request',
      );
    },
  );
}
