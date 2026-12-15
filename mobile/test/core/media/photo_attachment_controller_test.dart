import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:image/image.dart' as img;
import 'package:mobile/core/api/api_client.dart';
import 'package:mobile/core/media/photo_attachment_controller.dart';
import 'package:mobile/core/media/photo_capture.dart';
import 'package:mobile/core/media/photo_group.dart';
import 'package:mobile/core/media/photo_store.dart';
import 'package:mobile/features/reports/data/photo_rules.dart';

import '../../support/fake_photo_capture.dart';

void main() {
  late Directory root;
  late PhotoStore store;
  const owner = 'account:7';
  const draft = 'wo-abc-PEMASANGAN_SELESAI';
  final now = DateTime.utc(2026, 11, 29, 2, 30);

  PhotoAttachmentController controller(FakePhotoCapture camera) =>
      PhotoAttachmentController(
        store: store,
        capture: camera,
        ownerKey: owner,
        draftKey: draft,
        clock: () => now,
      );

  setUp(() {
    root = Directory.systemTemp.createTempSync('ulp_ctrl_');
    store = PhotoStore(rootDir: () async => root);
  });
  tearDown(() => root.deleteSync(recursive: true));

  test('ambil foto: dikompres ke JPEG dan disimpan permanen', () async {
    final c = controller(FakePhotoCapture());
    await c.load();
    await c.take(PhotoGroup.before);

    final photo = c.of(PhotoGroup.before).single;
    expect(photo.capturedAt, now);
    expect(img.decodeJpg(await File(photo.path).readAsBytes()), isNotNull);
    expect(c.busyGroup, isNull);

    // Controller baru (aplikasi dibuka ulang) melihat foto yang sama.
    final restarted = controller(FakePhotoCapture());
    await restarted.load();
    expect(restarted.of(PhotoGroup.before).single.id, photo.id);
  });

  test('batal memotret tidak menambah apa pun', () async {
    final c = controller(FakePhotoCapture(results: [const CaptureCancelled()]));
    await c.load();
    await c.take(PhotoGroup.after);
    expect(c.photos, isEmpty);
    expect(c.message, isNull);
  });

  test('izin kamera ditolak → pesan untuk petugas', () async {
    final c = controller(
      FakePhotoCapture(
        results: [
          const CaptureFailed(
            CameraPhotoCapture.permissionMessage,
            permissionDenied: true,
          ),
        ],
      ),
    );
    await c.load();
    await c.take(PhotoGroup.before);
    expect(c.message, CameraPhotoCapture.permissionMessage);
    expect(c.photos, isEmpty);
  });

  test('foto rusak → pesan ambil ulang, tanpa file tersimpan', () async {
    final c = controller(
      FakePhotoCapture(results: [Captured(sampleJpeg().sublist(0, 20))]),
    );
    await c.load();
    await c.take(PhotoGroup.before);
    expect(c.message, contains('Ambil ulang'));
    expect(c.photos, isEmpty);
  });

  test('ambil ulang mengganti foto lama', () async {
    final c = controller(FakePhotoCapture());
    await c.load();
    await c.take(PhotoGroup.before);
    final old = c.of(PhotoGroup.before).single;

    await c.take(PhotoGroup.before, replace: old);

    final current = c.of(PhotoGroup.before).single;
    expect(current.id, isNot(old.id));
    expect(File(old.path).existsSync(), isFalse);
  });

  test('maksimal 10 foto: kamera tidak dibuka lagi', () async {
    final camera = FakePhotoCapture();
    final c = controller(camera);
    await c.load();
    for (var i = 0; i < 10; i++) {
      await c.take(PhotoGroup.after);
    }
    await c.take(PhotoGroup.after);
    expect(camera.takeCalls, 10);
    expect(c.of(PhotoGroup.after), hasLength(10));
    expect(c.message, contains('Maksimal 10'));
  });

  test(
    'foto dipulihkan bila Android menutup aplikasi saat kamera terbuka',
    () async {
      await store.markPendingCapture(
        owner,
        const PendingCapture(draftKey: draft, group: PhotoGroup.after),
      );
      final c = controller(FakePhotoCapture()..lost = sampleJpeg(seed: 5));

      await c.load();

      expect(c.of(PhotoGroup.after), hasLength(1));
      expect(c.message, 'Foto terakhir dipulihkan.');
    },
  );

  test(
    'penanda kamera tetap ada sampai foto hasil kompresi tersimpan',
    () async {
      final camera = FakePhotoCapture(
        results: [Captured(sampleJpeg().sublist(0, 20))],
      );
      final c = controller(camera);
      await c.load();
      await c.take(PhotoGroup.finding);
      expect(c.photos, isEmpty);
      expect(await store.peekPendingCapture(owner), isNotNull);

      final restarted = controller(
        FakePhotoCapture()..lost = sampleJpeg(seed: 9),
      );
      await restarted.load();
      expect(restarted.of(PhotoGroup.finding), hasLength(1));
      expect(await store.peekPendingCapture(owner), isNull);
    },
  );

  test(
    'penanda kamera milik draf lain tidak dipakai dan tetap disimpan',
    () async {
      await store.markPendingCapture(
        owner,
        const PendingCapture(draftKey: 'wo-lain-X', group: PhotoGroup.after),
      );
      final c = controller(FakePhotoCapture()..lost = sampleJpeg());
      await c.load();

      expect(c.photos, isEmpty);
      expect((await store.takePendingCapture(owner))?.draftKey, 'wo-lain-X');
    },
  );

  group('unggah', () {
    Future<PhotoAttachmentController> withPhotos() async {
      final c = controller(FakePhotoCapture());
      await c.load();
      await c.take(PhotoGroup.before);
      await c.take(PhotoGroup.after);
      return c;
    }

    ApiClient api(int status) => ApiClient(
      baseUrl: 'https://example.test/api/v1/mobile',
      client: MockClient(
        (_) async => http.Response(
          status < 300
              ? '{"data":{"report_id":"r1"},"meta":{}}'
              : '{"message":"Server Error"}',
          status,
          headers: {'content-type': 'application/json'},
        ),
      ),
    );

    Future<void> upload(ApiClient client, PhotoAttachmentController c) =>
        client.upload(
          'work-orders/abc/reports',
          token: 't',
          fields: {'report_type': 'PEMASANGAN_SELESAI'},
          files: photoUploadFiles(PhotoRequirement.completion, c.photos),
          parse: asJsonObject,
        );

    test('unggah gagal: foto tetap ada di HP', () async {
      final c = await withPhotos();
      await expectLater(upload(api(503), c), throwsA(isA<ApiHttpException>()));

      final photos = await store.list(owner, draft);
      expect(photos, hasLength(2));
      expect(photos.every((p) => File(p.path).existsSync()), isTrue);
    });

    test('unggah sukses lalu markSubmitted: baru foto dihapus', () async {
      final c = await withPhotos();
      final paths = c.photos.map((p) => p.path).toList();

      await upload(api(201), c);
      expect(await store.list(owner, draft), hasLength(2));

      await c.markSubmitted();
      expect(await store.list(owner, draft), isEmpty);
      expect(paths.every((p) => !File(p).existsSync()), isTrue);
    });
  });
}
