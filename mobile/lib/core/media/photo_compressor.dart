import 'package:flutter/foundation.dart';
import 'package:image/image.dart' as img;

/// Batas foto sesuai `MOBILE_API_GUIDE.md` §9.
///
/// Server menerima jpg/png/webp/heic ≤ 10 MB, tetapi PHP bawaan hanya
/// `upload_max_filesize = 2M` dan `post_max_size = 8M`. Karena itu foto
/// dikompres ke sisi panjang ≤ 1920 px, JPEG ±80, dan ≤ 1,5 MB per foto,
/// serta satu kiriman dijaga < 7 MB termasuk overhead multipart.
abstract final class PhotoLimits {
  static const int maxLongSide = 1920;
  static const int startQuality = 80;
  static const int minQuality = 50;
  static const int maxBytesPerPhoto = 1536 * 1024;

  /// Batas agregat berkas; ruang tersisa dipakai field dan overhead multipart.
  static const int maxBytesPerRequest = 6 * 1024 * 1024;
  static const int maxPhotosPerGroup = 10;
}

class PhotoCompressionException implements Exception {
  const PhotoCompressionException(this.message);
  final String message;
  @override
  String toString() => message;
}

/// Hasil kompresi: JPEG siap unggah.
class CompressedPhoto {
  const CompressedPhoto({
    required this.bytes,
    required this.width,
    required this.height,
  });

  final Uint8List bytes;
  final int width;
  final int height;
}

/// Mengecilkan foto kamera agar lolos batas server.
///
/// Murni Dart (paket `image`) dan dijalankan di isolate terpisah, jadi UI
/// tidak macet dan bisa diuji tanpa HP.
class PhotoCompressor {
  const PhotoCompressor({
    this.maxLongSide = PhotoLimits.maxLongSide,
    this.maxBytes = PhotoLimits.maxBytesPerPhoto,
  });

  final int maxLongSide;
  final int maxBytes;

  Future<CompressedPhoto> compress(Uint8List input) =>
      compute(_compress, (input, maxLongSide, maxBytes));

  /// Versi sinkron untuk tes dan isolate.
  static CompressedPhoto compressSync(
    Uint8List input, {
    int maxLongSide = PhotoLimits.maxLongSide,
    int maxBytes = PhotoLimits.maxBytesPerPhoto,
  }) => _compress((input, maxLongSide, maxBytes));
}

CompressedPhoto _compress((Uint8List, int, int) args) {
  final (input, maxLongSide, maxBytes) = args;
  final decoded = img.decodeImage(input);
  if (decoded == null) {
    throw const PhotoCompressionException(
      'Foto tidak dapat dibaca. Ambil ulang foto.',
    );
  }
  // Putar sesuai EXIF agar foto tidak miring di Web Admin.
  var image = img.bakeOrientation(decoded);
  var longSide = maxLongSide;

  // Turunkan kualitas dulu, lalu ukuran, sampai di bawah batas.
  while (true) {
    final resized = _fitLongSide(image, longSide);
    for (
      var quality = PhotoLimits.startQuality;
      quality >= PhotoLimits.minQuality;
      quality -= 10
    ) {
      final bytes = img.encodeJpg(resized, quality: quality);
      if (bytes.length <= maxBytes) {
        return CompressedPhoto(
          bytes: bytes,
          width: resized.width,
          height: resized.height,
        );
      }
    }
    if (longSide <= 640) {
      throw const PhotoCompressionException(
        'Foto terlalu besar untuk dikirim. Ambil ulang foto.',
      );
    }
    longSide = (longSide * 0.75).round();
    image = resized;
  }
}

img.Image _fitLongSide(img.Image image, int longSide) {
  final current = image.width >= image.height ? image.width : image.height;
  if (current <= longSide) return image;
  return image.width >= image.height
      ? img.copyResize(
          image,
          width: longSide,
          interpolation: img.Interpolation.average,
        )
      : img.copyResize(
          image,
          height: longSide,
          interpolation: img.Interpolation.average,
        );
}
