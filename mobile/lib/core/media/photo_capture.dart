import 'package:flutter/services.dart';
import 'package:image_picker/image_picker.dart';

import 'package:mobile/core/media/photo_compressor.dart';

/// Hasil membuka kamera.
sealed class CaptureResult {
  const CaptureResult();
}

class Captured extends CaptureResult {
  const Captured(this.bytes);

  /// Foto mentah dari kamera (sudah diperkecil kasar oleh kamera).
  final Uint8List bytes;
}

/// Petugas menutup kamera tanpa memotret.
class CaptureCancelled extends CaptureResult {
  const CaptureCancelled();
}

/// Izin kamera ditolak atau kamera tidak tersedia; [message] untuk petugas.
class CaptureFailed extends CaptureResult {
  const CaptureFailed(this.message, {this.permissionDenied = false});
  final String message;
  final bool permissionDenied;
}

/// Sumber foto. Implementasi palsu dipakai di tes.
abstract class PhotoCapture {
  /// Buka kamera belakang dan kembalikan foto yang diambil.
  Future<CaptureResult> take();

  /// Foto yang sempat diambil sebelum Android menutup aplikasi (kamera
  /// memakan banyak memori). `null` bila tidak ada.
  Future<Uint8List?> recoverLost();
}

/// Kamera HP lewat `image_picker` (intent kamera Android).
///
/// Aplikasi tidak mendeklarasikan izin `CAMERA`, sehingga kamera bawaan HP
/// yang memotret dan tidak perlu meminta izin runtime. Bila HP/MDM tetap
/// menolak, hasilnya [CaptureFailed] dengan petunjuk membuka Pengaturan.
/// Hanya kamera: galeri sengaja tidak disediakan agar foto lapangan asli.
class CameraPhotoCapture implements PhotoCapture {
  CameraPhotoCapture({ImagePicker? picker}) : _picker = picker ?? ImagePicker();

  final ImagePicker _picker;

  static const permissionMessage =
      'Izin kamera ditolak. Aktifkan izin kamera untuk aplikasi kamera di '
      'Pengaturan HP, lalu coba lagi.';

  @override
  Future<CaptureResult> take() async {
    try {
      final file = await _picker.pickImage(
        source: ImageSource.camera,
        preferredCameraDevice: CameraDevice.rear,
        // Perkecil di kamera dulu (cepat, native); kompresi akhir oleh
        // PhotoCompressor agar pasti di bawah batas server.
        maxWidth: PhotoLimits.maxLongSide.toDouble(),
        maxHeight: PhotoLimits.maxLongSide.toDouble(),
        imageQuality: 90,
      );
      if (file == null) return const CaptureCancelled();
      return Captured(await file.readAsBytes());
    } on PlatformException catch (e) {
      final denied =
          e.code == 'camera_access_denied' ||
          e.code == 'photo_access_denied' ||
          e.code.contains('permission');
      return CaptureFailed(
        denied
            ? permissionMessage
            : 'Kamera tidak dapat dibuka (${e.code}). Coba lagi.',
        permissionDenied: denied,
      );
    }
  }

  @override
  Future<Uint8List?> recoverLost() async {
    final response = await _picker.retrieveLostData();
    if (response.isEmpty || response.file == null) return null;
    return response.file!.readAsBytes();
  }
}
