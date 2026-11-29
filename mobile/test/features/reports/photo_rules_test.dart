import 'package:flutter_test/flutter_test.dart';
import 'package:mobile/core/media/photo_compressor.dart';
import 'package:mobile/core/media/photo_group.dart';
import 'package:mobile/core/media/photo_store.dart';
import 'package:mobile/features/reports/data/photo_rules.dart';

StoredPhoto _photo(PhotoGroup group, int n, {int size = 300 * 1024}) =>
    StoredPhoto(
      id: '${group.code}_$n.jpg',
      group: group,
      path: '/tmp/${group.code}_$n.jpg',
      capturedAt: DateTime.utc(2026, 11, 29, 8, n),
      sizeBytes: size,
    );

void main() {
  test('aturan per jenis laporan sesuai kontrak backend', () {
    for (final type in ['PEMASANGAN_SELESAI', 'PEKERJAAN_SELESAI']) {
      final rule = PhotoRequirement.forReportType(type)!;
      expect(rule.groups, [PhotoGroup.before, PhotoGroup.after]);
      expect(rule.required, {PhotoGroup.before, PhotoGroup.after});
    }
    final complete = PhotoRequirement.forReportType('TEMUAN_SUDAH_LENGKAP')!;
    expect(complete.groups, [PhotoGroup.evidence]);
    expect(PhotoRequirement.forReportType('LAINNYA'), isNull);
  });

  test('laporan selesai tanpa foto: BEFORE dan AFTER wajib', () {
    final errors = PhotoRequirement.completion.validate([]);
    expect(
      errors[PhotoGroup.before],
      'Foto Before wajib diisi minimal 1 foto.',
    );
    expect(errors[PhotoGroup.after], 'Foto After wajib diisi minimal 1 foto.');
  });

  test('hanya BEFORE belum cukup; BEFORE + AFTER lengkap', () {
    final rule = PhotoRequirement.completion;
    expect(rule.validate([_photo(PhotoGroup.before, 1)]).keys, [
      PhotoGroup.after,
    ]);
    expect(
      rule.validate([
        _photo(PhotoGroup.before, 1),
        _photo(PhotoGroup.after, 2),
      ]),
      isEmpty,
    );
  });

  test('foto bukti tidak menggantikan BEFORE/AFTER pada laporan selesai', () {
    final errors = PhotoRequirement.completion.validate([
      _photo(PhotoGroup.evidence, 1),
    ]);
    expect(errors.keys, containsAll([PhotoGroup.before, PhotoGroup.after]));
  });

  test('APKUK sudah lengkap wajib ≥1 foto bukti', () {
    final rule = PhotoRequirement.alreadyComplete;
    expect(rule.validate([]).keys, [PhotoGroup.evidence]);
    expect(rule.validate([_photo(PhotoGroup.evidence, 1)]), isEmpty);
  });

  test('lebih dari 10 foto per kelompok ditolak', () {
    final photos = [
      for (var i = 0; i < PhotoLimits.maxPhotosPerGroup + 1; i++)
        _photo(PhotoGroup.before, i, size: 10),
      _photo(PhotoGroup.after, 99, size: 10),
    ];
    expect(
      PhotoRequirement.completion.validate(photos)[PhotoGroup.before],
      contains('Maksimal 10'),
    );
  });

  test('total di atas batas satu kiriman ditolak', () {
    final photos = [
      for (var i = 0; i < 5; i++)
        _photo(PhotoGroup.before, i, size: 1500 * 1024),
      _photo(PhotoGroup.after, 9, size: 1500 * 1024),
    ];
    expect(
      PhotoRequirement.completion.validate(photos)[PhotoGroup.after],
      contains('Total ukuran foto terlalu besar'),
    );
  });

  test('berkas unggah memakai nama field array Laravel', () {
    final files = photoUploadFiles(PhotoRequirement.completion, [
      _photo(PhotoGroup.after, 3),
      _photo(PhotoGroup.before, 1),
      _photo(PhotoGroup.before, 2),
      _photo(PhotoGroup.evidence, 4), // bukan bagian laporan ini
    ]);
    expect(files.map((f) => f.field), [
      'photos_before[0]',
      'photos_before[1]',
      'photos_after[0]',
    ]);
    expect(files.first.filename, 'BEFORE_1.jpg');
  });
}
