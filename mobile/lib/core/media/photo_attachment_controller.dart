import 'package:flutter/foundation.dart';

import 'package:mobile/core/media/photo_capture.dart';
import 'package:mobile/core/media/photo_compressor.dart';
import 'package:mobile/core/media/photo_group.dart';
import 'package:mobile/core/media/photo_store.dart';

/// State foto untuk satu draf laporan/temuan: ambil, ambil ulang, hapus,
/// dan pulihkan setelah aplikasi dibuka lagi.
///
/// Dipakai ulang oleh semua role (laporan WO POSKO/HARSUS/ROW, temuan
/// PASILA/INSPEKSI). Foto langsung disimpan permanen di [PhotoStore].
class PhotoAttachmentController extends ChangeNotifier {
  PhotoAttachmentController({
    required this.store,
    required this.capture,
    required this.ownerKey,
    required this.draftKey,
    this.maxPhotosPerGroup = PhotoLimits.maxPhotosPerGroup,
    this.compressor = const PhotoCompressor(),
    DateTime Function()? clock,
  }) : _clock = clock ?? DateTime.now;

  final PhotoStore store;
  final PhotoCapture capture;
  final PhotoCompressor compressor;

  /// `FieldSession.accountKey`: foto hanya milik akun ini.
  final String ownerKey;

  /// Mis. `wo-<id>-PEMASANGAN_SELESAI`.
  final String draftKey;
  final int maxPhotosPerGroup;
  final DateTime Function() _clock;

  List<StoredPhoto> _photos = const [];
  bool _loading = true;
  PhotoGroup? _busyGroup;
  String? _message;
  bool _disposed = false;

  List<StoredPhoto> get photos => _photos;
  bool get loading => _loading;

  /// Kelompok yang sedang memproses foto (kamera/kompresi).
  PhotoGroup? get busyGroup => _busyGroup;

  /// Pesan terakhir untuk petugas (izin kamera, foto gagal dibaca, …).
  String? get message => _message;

  List<StoredPhoto> of(PhotoGroup group) =>
      _photos.where((p) => p.group == group).toList(growable: false);

  void _notify() {
    if (!_disposed) notifyListeners();
  }

  /// Muat foto tersimpan dan pulihkan foto yang sempat diambil sebelum
  /// Android menutup aplikasi.
  Future<void> load() async {
    _loading = true;
    _notify();
    try {
      final pending = await store.peekPendingCapture(ownerKey);
      if (pending != null) {
        if (pending.draftKey == draftKey) {
          final bytes = await capture.recoverLost();
          if (bytes != null) {
            await _saveBytes(bytes, pending.group, pending.replaceId);
            _message = 'Foto terakhir dipulihkan.';
          }
          await store.clearPendingCapture(ownerKey);
        }
      }
      _photos = await store.list(ownerKey, draftKey);
    } finally {
      _loading = false;
      _notify();
    }
  }

  /// Buka kamera untuk [group]. Dengan [replace], foto lama diganti
  /// (ambil ulang) setelah foto baru berhasil disimpan.
  Future<void> take(PhotoGroup group, {StoredPhoto? replace}) async {
    if (_busyGroup != null) return;
    if (replace == null && of(group).length >= maxPhotosPerGroup) {
      _message = 'Maksimal $maxPhotosPerGroup foto untuk ${group.label}.';
      _notify();
      return;
    }
    _busyGroup = group;
    _message = null;
    _notify();
    try {
      await store.markPendingCapture(
        ownerKey,
        PendingCapture(
          draftKey: draftKey,
          group: group,
          replaceId: replace?.id,
        ),
      );
      final result = await capture.take();
      switch (result) {
        case Captured(:final bytes):
          await _saveBytes(bytes, group, replace?.id);
          await store.clearPendingCapture(ownerKey);
        case CaptureCancelled():
          await store.clearPendingCapture(ownerKey);
          break;
        case CaptureFailed(:final message):
          await store.clearPendingCapture(ownerKey);
          _message = message;
      }
    } on PhotoCompressionException catch (e) {
      _message = e.message;
    } finally {
      _photos = await store.list(ownerKey, draftKey);
      _busyGroup = null;
      _notify();
    }
  }

  Future<void> _saveBytes(
    Uint8List bytes,
    PhotoGroup group,
    String? replaceId,
  ) async {
    final compressed = await compressor.compress(bytes);
    await store.save(
      ownerKey: ownerKey,
      draftKey: draftKey,
      group: group,
      bytes: compressed.bytes,
      capturedAt: _clock(),
      width: compressed.width,
      height: compressed.height,
      replaceId: replaceId,
    );
  }

  /// Dihapus petugas (setelah konfirmasi di UI).
  Future<void> remove(StoredPhoto photo) async {
    await store.remove(ownerKey, draftKey, photo.id);
    _photos = await store.list(ownerKey, draftKey);
    _notify();
  }

  /// Panggil **hanya** setelah server membalas 2xx untuk laporan ini.
  /// Gagal unggah (jaringan, 5xx, 409, 422) tidak boleh memanggil ini.
  Future<void> markSubmitted() async {
    await store.deleteDraft(ownerKey, draftKey);
    _photos = const [];
    _notify();
  }

  void clearMessage() {
    _message = null;
    _notify();
  }

  @override
  void dispose() {
    _disposed = true;
    super.dispose();
  }
}
