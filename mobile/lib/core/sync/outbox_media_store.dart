import 'dart:io';

import 'package:crypto/crypto.dart';
import 'package:path_provider/path_provider.dart';

import 'package:mobile/core/media/photo_store.dart';
import 'package:mobile/core/storage/outbox_repository.dart';

/// Salinan foto yang dibekukan untuk satu kiriman outbox.
///
/// Saat SUBMIT, foto draf disalin ke `<dokumen>/outbox/<akun>/<kunci>/`
/// dan SHA-256-nya dicatat. Sesudahnya, ambil ulang/hapus di form tidak
/// bisa mengubah isi kiriman, dan setiap kirim ulang memakai file yang
/// persis sama (server menolak kunci sama dengan isi berbeda).
class OutboxMediaStore {
  OutboxMediaStore({Future<Directory> Function()? rootDir})
    : _rootDir = rootDir ?? getApplicationDocumentsDirectory;

  final Future<Directory> Function() _rootDir;

  static String _safe(String key) =>
      key.replaceAll(RegExp(r'[^A-Za-z0-9_-]'), '_');

  Future<Directory> _dir(String ownerKey, String clientRequestId) async {
    final root = await _rootDir();
    return Directory(
      [
        root.path,
        'outbox',
        _safe(ownerKey),
        _safe(clientRequestId),
      ].join(Platform.pathSeparator),
    );
  }

  /// Salin [photos] (pasangan nama field → foto) dan kembalikan referensinya.
  Future<List<MediaRef>> freeze({
    required String ownerKey,
    required String clientRequestId,
    required Map<String, StoredPhoto> photos,
  }) async {
    final dir = await _dir(ownerKey, clientRequestId);
    await dir.create(recursive: true);
    final refs = <MediaRef>[];
    for (final MapEntry(key: field, value: photo) in photos.entries) {
      final bytes = await File(photo.path).readAsBytes();
      final target = File(
        '${dir.path}${Platform.pathSeparator}${_safe(field)}.jpg',
      );
      final tmp = File('${target.path}.tmp');
      await tmp.writeAsBytes(bytes, flush: true);
      await tmp.rename(target.path);
      refs.add(
        MediaRef(
          field: field,
          path: target.path,
          sha256: sha256.convert(bytes).toString(),
          sizeBytes: bytes.length,
          capturedAt: photo.capturedAt,
        ),
      );
    }
    return refs;
  }

  /// `null` bila file masih utuh; selain itu pesan untuk petugas.
  static Future<String?> verify(MediaRef ref) async {
    final file = File(ref.path);
    if (!await file.exists()) {
      return 'Foto ${ref.field} tidak ditemukan di HP. Laporan perlu dibuat ulang.';
    }
    final digest = sha256.convert(await file.readAsBytes()).toString();
    if (digest != ref.sha256) {
      return 'Foto ${ref.field} berubah sejak laporan disimpan. Laporan perlu dibuat ulang.';
    }
    return null;
  }

  /// Hapus salinan foto kiriman yang sudah lama diterima server (retensi).
  Future<void> deleteFiles(Iterable<String> paths) async {
    for (final path in paths) {
      final file = File(path);
      try {
        if (await file.exists()) await file.delete();
        final parent = file.parent;
        if (await parent.exists() && await parent.list().isEmpty) {
          await parent.delete();
        }
      } on FileSystemException {
        // Dicoba lagi pada retensi berikutnya.
      }
    }
  }
}
