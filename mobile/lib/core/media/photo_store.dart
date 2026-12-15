import 'dart:convert';
import 'dart:io';
import 'dart:math';

import 'package:path_provider/path_provider.dart';

import 'package:mobile/core/media/photo_group.dart';

/// Satu foto yang tersimpan permanen di HP.
class StoredPhoto {
  const StoredPhoto({
    required this.id,
    required this.group,
    required this.path,
    required this.capturedAt,
    required this.sizeBytes,
    this.width,
    this.height,
  });

  final String id;
  final PhotoGroup group;

  /// Path absolut file JPEG di folder dokumen aplikasi.
  final String path;

  /// Waktu foto diambil (jam HP), dikirim sebagai bukti waktu kerja.
  final DateTime capturedAt;
  final int sizeBytes;
  final int? width;
  final int? height;

  File get file => File(path);

  Map<String, dynamic> toJson() => {
    'id': id,
    'group': group.code,
    'file': path.split(RegExp(r'[\\/]')).last,
    'captured_at': capturedAt.toUtc().toIso8601String(),
    'size': sizeBytes,
    'width': width,
    'height': height,
  };

  static StoredPhoto? fromJson(Map<String, dynamic> json, Directory dir) {
    final group = PhotoGroup.fromCode(json['group']?.toString());
    final file = json['file'];
    final captured = DateTime.tryParse(json['captured_at']?.toString() ?? '');
    if (group == null || file is! String || captured == null) return null;
    return StoredPhoto(
      id: json['id']?.toString() ?? file,
      group: group,
      path: '${dir.path}${Platform.pathSeparator}$file',
      capturedAt: captured,
      sizeBytes: (json['size'] as num?)?.toInt() ?? 0,
      width: (json['width'] as num?)?.toInt(),
      height: (json['height'] as num?)?.toInt(),
    );
  }
}

/// Kamera sedang dibuka untuk draf ini; dipakai memulihkan foto bila
/// Android menutup aplikasi selama kamera terbuka.
class PendingCapture {
  const PendingCapture({
    required this.draftKey,
    required this.group,
    this.replaceId,
  });

  final String draftKey;
  final PhotoGroup group;

  /// Foto yang sedang diambil ulang, bila ada.
  final String? replaceId;
}

/// Penyimpanan foto permanen untuk kebutuhan offline.
///
/// Struktur: `<dokumen aplikasi>/photos/<akun>/<draf>/` berisi file JPEG dan
/// `manifest.json` (urutan dan metadata). File disimpan **sebelum**
/// dikirim, bertahan saat aplikasi ditutup, HP restart, atau unggah gagal,
/// dan hanya dihapus oleh petugas (hapus/ambil ulang) atau setelah server
/// menerima laporan ([deleteDraft]).
///
/// Foto dipisah per akun ([ownerKey] = `FieldSession.accountKey`), jadi
/// akun lain di HP yang sama tidak bisa membuka foto akun sebelumnya.
class PhotoStore {
  PhotoStore({Future<Directory> Function()? rootDir})
    : _rootDir = rootDir ?? getApplicationDocumentsDirectory;

  final Future<Directory> Function() _rootDir;
  static final _random = Random.secure();

  static String _safe(String key) =>
      key.replaceAll(RegExp(r'[^A-Za-z0-9_-]'), '_');

  Future<Directory> _ownerDir(String ownerKey) async {
    final root = await _rootDir();
    return Directory(
      [root.path, 'photos', _safe(ownerKey)].join(Platform.pathSeparator),
    );
  }

  Future<Directory> _draftDir(String ownerKey, String draftKey) async {
    final owner = await _ownerDir(ownerKey);
    return Directory(
      [owner.path, _safe(draftKey)].join(Platform.pathSeparator),
    );
  }

  File _manifest(Directory dir) =>
      File('${dir.path}${Platform.pathSeparator}manifest.json');

  /// Tulis ke file sementara lalu ganti nama: file lama tidak pernah
  /// setengah tertulis bila aplikasi mati di tengah jalan.
  static Future<void> _writeAtomic(File file, List<int> bytes) async {
    final tmp = File('${file.path}.tmp');
    await tmp.writeAsBytes(bytes, flush: true);
    await tmp.rename(file.path);
  }

  /// Foto milik draf, urut sesuai urutan diambil. File yang hilang dilewati;
  /// manifest rusak dibangun ulang dari nama file.
  Future<List<StoredPhoto>> list(String ownerKey, String draftKey) async {
    final dir = await _draftDir(ownerKey, draftKey);
    if (!await dir.exists()) return [];

    List<StoredPhoto>? photos;
    final manifest = _manifest(dir);
    if (await manifest.exists()) {
      try {
        final decoded = jsonDecode(await manifest.readAsString());
        if (decoded is List) {
          photos = [
            for (final entry in decoded.whereType<Map<String, dynamic>>())
              ?StoredPhoto.fromJson(entry, dir),
          ];
        }
      } on FormatException {
        photos = null;
      }
    }
    photos ??= await _rebuild(dir);
    return [
      for (final photo in photos)
        if (await photo.file.exists()) photo,
    ];
  }

  /// Membangun ulang daftar dari file `<GROUP>_<epochMs>_<acak>.jpg`.
  Future<List<StoredPhoto>> _rebuild(Directory dir) async {
    final photos = <StoredPhoto>[];
    await for (final entity in dir.list()) {
      if (entity is! File || !entity.path.endsWith('.jpg')) continue;
      final name = entity.path.split(RegExp(r'[\\/]')).last;
      final parts = name.replaceAll('.jpg', '').split('_');
      final group = PhotoGroup.fromCode(parts.first);
      final epoch = parts.length > 1 ? int.tryParse(parts[1]) : null;
      if (group == null || epoch == null) continue;
      photos.add(
        StoredPhoto(
          id: name,
          group: group,
          path: entity.path,
          capturedAt: DateTime.fromMillisecondsSinceEpoch(epoch, isUtc: true),
          sizeBytes: await entity.length(),
        ),
      );
    }
    photos.sort((a, b) => a.capturedAt.compareTo(b.capturedAt));
    await _saveManifest(dir, photos);
    return photos;
  }

  Future<void> _saveManifest(Directory dir, List<StoredPhoto> photos) =>
      _writeAtomic(
        _manifest(dir),
        utf8.encode(jsonEncode([for (final p in photos) p.toJson()])),
      );

  /// Simpan foto baru (atau ganti [replaceId] di posisi yang sama).
  Future<StoredPhoto> save({
    required String ownerKey,
    required String draftKey,
    required PhotoGroup group,
    required List<int> bytes,
    required DateTime capturedAt,
    int? width,
    int? height,
    String? replaceId,
  }) async {
    final dir = await _draftDir(ownerKey, draftKey);
    await dir.create(recursive: true);
    final photos = await list(ownerKey, draftKey);

    final stamp = capturedAt.toUtc().millisecondsSinceEpoch;
    final suffix = _random.nextInt(1 << 32).toRadixString(16);
    final name = '${group.code}_${stamp}_$suffix.jpg';
    final file = File('${dir.path}${Platform.pathSeparator}$name');
    await _writeAtomic(file, bytes);

    final photo = StoredPhoto(
      id: name,
      group: group,
      path: file.path,
      capturedAt: capturedAt,
      sizeBytes: bytes.length,
      width: width,
      height: height,
    );
    final index = replaceId == null
        ? -1
        : photos.indexWhere((p) => p.id == replaceId);
    if (index >= 0) {
      final old = photos[index];
      photos[index] = photo;
      await _saveManifest(dir, photos);
      // File lama baru dihapus setelah manifest baru tersimpan.
      await _deleteFile(old.file);
    } else {
      photos.add(photo);
      await _saveManifest(dir, photos);
    }
    return photo;
  }

  /// Dihapus petugas sendiri dari form.
  Future<void> remove(String ownerKey, String draftKey, String id) async {
    final dir = await _draftDir(ownerKey, draftKey);
    final photos = await list(ownerKey, draftKey);
    final target = photos.where((p) => p.id == id).firstOrNull;
    if (target == null) return;
    photos.remove(target);
    await _saveManifest(dir, photos);
    await _deleteFile(target.file);
  }

  /// Hapus seluruh foto draf. **Hanya** setelah server membalas 2xx
  /// (termasuk `idempotent_replay`) untuk laporan yang memakai foto ini.
  Future<void> deleteDraft(String ownerKey, String draftKey) async {
    final dir = await _draftDir(ownerKey, draftKey);
    if (await dir.exists()) await dir.delete(recursive: true);
  }

  static Future<void> _deleteFile(File file) async {
    try {
      if (await file.exists()) await file.delete();
    } on FileSystemException {
      // File sedang dibuka (mis. masih tampil di layar). Manifest sudah tidak
      // memakainya, jadi file sisa ini tidak pernah ikut terkirim.
    }
  }

  // --- Pemulihan kamera -----------------------------------------------------

  Future<File> _pendingFile(String ownerKey) async {
    final dir = await _ownerDir(ownerKey);
    await dir.create(recursive: true);
    return File('${dir.path}${Platform.pathSeparator}pending_capture.json');
  }

  Future<void> markPendingCapture(
    String ownerKey,
    PendingCapture capture,
  ) async {
    await _writeAtomic(
      await _pendingFile(ownerKey),
      utf8.encode(
        jsonEncode({
          'draft': capture.draftKey,
          'group': capture.group.code,
          'replace': capture.replaceId,
        }),
      ),
    );
  }

  /// Read the marker without removing it so recovery can persist the photo
  /// before acknowledging that the pending capture has been handled.
  Future<PendingCapture?> peekPendingCapture(String ownerKey) async {
    final file = await _pendingFile(ownerKey);
    if (!await file.exists()) return null;
    try {
      final json = jsonDecode(await file.readAsString());
      if (json is! Map) return null;
      final group = PhotoGroup.fromCode(json['group']?.toString());
      final draft = json['draft'];
      if (group == null || draft is! String) return null;
      return PendingCapture(
        draftKey: draft,
        group: group,
        replaceId: json['replace'] as String?,
      );
    } on FormatException {
      return null;
    }
  }

  Future<void> clearPendingCapture(String ownerKey) async {
    await _deleteFile(await _pendingFile(ownerKey));
  }

  /// Ambil lalu hapus penanda kamera terbuka.
  Future<PendingCapture?> takePendingCapture(String ownerKey) async {
    final pending = await peekPendingCapture(ownerKey);
    await clearPendingCapture(ownerKey);
    return pending;
  }
}
