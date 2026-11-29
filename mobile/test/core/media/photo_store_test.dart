import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:mobile/core/media/photo_group.dart';
import 'package:mobile/core/media/photo_store.dart';

void main() {
  late Directory root;
  PhotoStore store() => PhotoStore(rootDir: () async => root);
  const owner = 'account:7';
  const draft = 'wo-abc-PEMASANGAN_SELESAI';
  var clock = 0;

  Future<StoredPhoto> save(
    PhotoStore s,
    PhotoGroup group, {
    String draftKey = draft,
    String ownerKey = owner,
    String? replaceId,
  }) => s.save(
    ownerKey: ownerKey,
    draftKey: draftKey,
    group: group,
    bytes: [1, 2, 3, ++clock],
    capturedAt: DateTime.utc(2026, 11, 29, 8, 0, clock),
    replaceId: replaceId,
  );

  setUp(() => root = Directory.systemTemp.createTempSync('ulp_photos_'));
  tearDown(() => root.deleteSync(recursive: true));

  test('foto tersimpan permanen dan terbaca lagi setelah "restart"', () async {
    final before = await save(store(), PhotoGroup.before);
    final after = await save(store(), PhotoGroup.after);

    // Instance baru = aplikasi dibuka ulang.
    final photos = await store().list(owner, draft);
    expect(photos.map((p) => p.id), [before.id, after.id]);
    expect(photos.first.group, PhotoGroup.before);
    expect(File(photos.first.path).existsSync(), isTrue);
    expect(photos.first.capturedAt, before.capturedAt);
    // Di folder dokumen aplikasi, bukan cache kamera.
    expect(photos.first.path, startsWith(root.path));
  });

  test(
    'ambil ulang mengganti di posisi yang sama dan membuang file lama',
    () async {
      final s = store();
      final first = await save(s, PhotoGroup.before);
      final second = await save(s, PhotoGroup.before);

      final replaced = await save(s, PhotoGroup.before, replaceId: first.id);

      final photos = await s.list(owner, draft);
      expect(photos.map((p) => p.id), [replaced.id, second.id]);
      expect(File(first.path).existsSync(), isFalse);
    },
  );

  test('hapus satu foto', () async {
    final s = store();
    final photo = await save(s, PhotoGroup.after);
    await s.remove(owner, draft, photo.id);
    expect(await s.list(owner, draft), isEmpty);
    expect(File(photo.path).existsSync(), isFalse);
  });

  test('deleteDraft hanya menghapus draf itu', () async {
    final s = store();
    await save(s, PhotoGroup.before);
    final other = await save(s, PhotoGroup.evidence, draftKey: 'wo-xyz-X');

    await s.deleteDraft(owner, draft);

    expect(await s.list(owner, draft), isEmpty);
    expect((await s.list(owner, 'wo-xyz-X')).single.id, other.id);
  });

  test('foto akun lain tidak terlihat', () async {
    final s = store();
    await save(s, PhotoGroup.before);
    expect(await s.list('account:8', draft), isEmpty);
  });

  test('manifest rusak dibangun ulang dari file, urut waktu ambil', () async {
    final s = store();
    final a = await save(s, PhotoGroup.before);
    final b = await save(s, PhotoGroup.after);
    final manifest = File(
      '${File(a.path).parent.path}${Platform.pathSeparator}manifest.json',
    );
    manifest.writeAsStringSync('{rusak');

    final photos = await s.list(owner, draft);
    expect(photos.map((p) => p.id), [a.id, b.id]);
    expect(photos.map((p) => p.group), [PhotoGroup.before, PhotoGroup.after]);
  });

  test('file yang hilang dari disk dilewati', () async {
    final s = store();
    final a = await save(s, PhotoGroup.before);
    final b = await save(s, PhotoGroup.after);
    File(a.path).deleteSync();
    expect((await s.list(owner, draft)).single.id, b.id);
  });

  test('penanda kamera terbuka bisa dibaca sekali', () async {
    final s = store();
    await s.markPendingCapture(
      owner,
      const PendingCapture(
        draftKey: draft,
        group: PhotoGroup.after,
        replaceId: 'x',
      ),
    );
    final pending = await s.takePendingCapture(owner);
    expect(pending?.draftKey, draft);
    expect(pending?.group, PhotoGroup.after);
    expect(pending?.replaceId, 'x');
    expect(await s.takePendingCapture(owner), isNull);
  });
}
