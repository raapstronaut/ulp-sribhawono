import 'dart:math';
import 'dart:typed_data';

import 'package:image/image.dart' as img;
import 'package:mobile/core/media/photo_capture.dart';

/// JPEG contoh untuk tes. [noise] membuat file besar (sulit dikompres).
Uint8List sampleJpeg({
  int width = 64,
  int height = 48,
  bool noise = false,
  int seed = 1,
  int quality = 90,
}) {
  final image = img.Image(width: width, height: height);
  final random = Random(seed);
  for (final pixel in image) {
    if (noise) {
      pixel
        ..r = random.nextInt(256)
        ..g = random.nextInt(256)
        ..b = random.nextInt(256);
    } else {
      pixel
        ..r = (pixel.x * 4 + seed * 30) % 256
        ..g = (pixel.y * 4) % 256
        ..b = 120;
    }
  }
  return img.encodeJpg(image, quality: quality);
}

/// Kamera palsu: mengembalikan [results] berurutan, lalu foto contoh.
class FakePhotoCapture implements PhotoCapture {
  FakePhotoCapture({List<CaptureResult>? results, this.lost})
    : results = [...?results];

  final List<CaptureResult> results;

  /// Foto yang "sempat diambil" sebelum aplikasi ditutup Android.
  Uint8List? lost;
  int takeCalls = 0;

  @override
  Future<CaptureResult> take() async {
    takeCalls++;
    if (results.isNotEmpty) return results.removeAt(0);
    return Captured(sampleJpeg(seed: takeCalls));
  }

  @override
  Future<Uint8List?> recoverLost() async {
    final bytes = lost;
    lost = null;
    return bytes;
  }
}
