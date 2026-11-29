import 'dart:typed_data';

import 'package:flutter_test/flutter_test.dart';
import 'package:image/image.dart' as img;
import 'package:mobile/core/media/photo_compressor.dart';

import '../../support/fake_photo_capture.dart';

void main() {
  test('batas bawaan sesuai kontrak unggah server', () {
    expect(PhotoLimits.maxBytesPerPhoto, lessThan(2 * 1024 * 1024));
    expect(PhotoLimits.maxBytesPerRequest, lessThan(8 * 1024 * 1024));
    expect(PhotoLimits.maxPhotosPerGroup, 10);
  });

  test('foto besar dikecilkan ke sisi panjang dan ukuran maksimum', () {
    final input = sampleJpeg(
      width: 1600,
      height: 1200,
      noise: true,
      quality: 100,
    );
    expect(input.length, greaterThan(150 * 1024));

    final result = PhotoCompressor.compressSync(
      input,
      maxLongSide: 800,
      maxBytes: 150 * 1024,
    );

    expect(result.bytes.length, lessThanOrEqualTo(150 * 1024));
    expect(result.width, lessThanOrEqualTo(800));
    expect(result.width / result.height, closeTo(4 / 3, 0.01));
    // Hasil tetap JPEG yang bisa dibaca.
    expect(img.decodeJpg(result.bytes), isNotNull);
  });

  test('foto potret menjaga rasio dan sisi panjangnya tinggi', () {
    final result = PhotoCompressor.compressSync(
      sampleJpeg(width: 600, height: 1000),
      maxLongSide: 500,
    );
    expect(result.height, 500);
    expect(result.width, 300);
  });

  test('foto kecil tidak diperbesar', () {
    final result = PhotoCompressor.compressSync(
      sampleJpeg(width: 64, height: 48),
    );
    expect(result.width, 64);
    expect(result.height, 48);
  });

  test('isi bukan gambar → pesan ambil ulang', () {
    expect(
      () => PhotoCompressor.compressSync(Uint8List.fromList([1, 2, 3])),
      throwsA(isA<PhotoCompressionException>()),
    );
  });

  test('versi isolate memberi hasil yang sama', () async {
    final result = await const PhotoCompressor(maxLongSide: 32)
        .compress(sampleJpeg());
    expect(result.width, 32);
  });
}
