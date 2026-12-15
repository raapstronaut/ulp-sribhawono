import 'package:mobile/core/api/api_client.dart';
import 'package:mobile/core/media/photo_compressor.dart';
import 'package:mobile/core/media/photo_group.dart';
import 'package:mobile/core/media/photo_store.dart';

/// Aturan foto per jenis laporan, mengikuti validator
/// `POST /work-orders/{id}/reports` dan `POST /pasila/{id}/findings`:
///
/// | Laporan | Wajib |
/// |---|---|
/// | `PEMASANGAN_SELESAI` (APKUK) | ≥1 BEFORE dan ≥1 AFTER |
/// | `PEKERJAAN_SELESAI` (P0, HARSUS, ROW) | ≥1 BEFORE dan ≥1 AFTER |
/// | `TEMUAN_SUDAH_LENGKAP` (APKUK) | ≥1 foto bukti |
/// | Temuan PASILA | 1–10 foto |
///
/// Maksimal 10 foto per kelompok; satu kiriman dijaga < 7 MB.
class PhotoRequirement {
  const PhotoRequirement._({
    required this.title,
    required this.groups,
    required this.required,
  });

  /// Laporan selesai: foto BEFORE + AFTER wajib (PRD §7).
  static const completion = PhotoRequirement._(
    title: 'Laporan selesai',
    groups: [PhotoGroup.before, PhotoGroup.after],
    required: {PhotoGroup.before, PhotoGroup.after},
  );

  static const alreadyComplete = PhotoRequirement._(
    title: 'APKUK sudah lengkap',
    groups: [PhotoGroup.evidence],
    required: {PhotoGroup.evidence},
  );

  static const pasilaFinding = PhotoRequirement._(
    title: 'Temuan PASILA',
    groups: [PhotoGroup.finding],
    required: {PhotoGroup.finding},
  );

  /// Aturan untuk `report_type` WO; `null` bila jenis tidak dikenal.
  static PhotoRequirement? forReportType(String reportType) =>
      switch (reportType) {
        'PEMASANGAN_SELESAI' || 'PEKERJAAN_SELESAI' => completion,
        'TEMUAN_SUDAH_LENGKAP' => alreadyComplete,
        _ => null,
      };

  final String title;

  /// Kelompok yang ditampilkan di form, berurutan.
  final List<PhotoGroup> groups;
  final Set<PhotoGroup> required;

  /// Galat per kelompok (kosong = lengkap). Pesan berbahasa Indonesia.
  Map<PhotoGroup, String> validate(List<StoredPhoto> photos) {
    final errors = <PhotoGroup, String>{};
    for (final group in groups) {
      final count = photos.where((p) => p.group == group).length;
      if (required.contains(group) && count == 0) {
        errors[group] = '${group.label} wajib diisi minimal 1 foto.';
      } else if (count > PhotoLimits.maxPhotosPerGroup) {
        errors[group] =
            'Maksimal ${PhotoLimits.maxPhotosPerGroup} foto untuk '
            '${group.label}.';
      }
    }
    final total = photos
        .where((p) => groups.contains(p.group))
        .fold<int>(0, (sum, p) => sum + p.sizeBytes);
    if (total > PhotoLimits.maxBytesPerRequest && errors.isEmpty) {
      errors[groups.last] =
          'Ukuran total foto melebihi batas aman 6 MB per kiriman. '
          'Kurangi jumlah foto sebelum mengirim.';
    }
    return errors;
  }
}

/// Berkas multipart sesuai kontrak: `photos_before[0]`, `photos_before[1]`,
/// `photos_after[0]`, … Urutan mengikuti urutan diambil.
List<ApiUploadFile> photoUploadFiles(
  PhotoRequirement requirement,
  List<StoredPhoto> photos,
) {
  final files = <ApiUploadFile>[];
  for (final group in requirement.groups) {
    final inGroup = photos.where((p) => p.group == group).toList();
    for (final (i, photo) in inGroup.indexed) {
      files.add(
        ApiUploadFile.path(
          '${group.apiField}[$i]',
          photo.path,
          filename: photo.id,
        ),
      );
    }
  }
  return files;
}
