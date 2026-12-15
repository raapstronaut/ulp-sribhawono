import 'package:mobile/core/location/geo_point.dart';
import 'package:mobile/core/media/photo_store.dart';
import 'package:mobile/core/media/photo_compressor.dart';
import 'package:mobile/core/storage/local_database.dart';
import 'package:mobile/core/storage/outbox_repository.dart';
import 'package:mobile/core/sync/outbox_media_store.dart';
import 'package:mobile/features/reports/data/photo_rules.dart';
import 'package:mobile/features/reports/data/vegetation_report.dart';
import 'package:mobile/features/work_orders/data/work_order_actions.dart';
import 'package:mobile/features/work_orders/models/work_order.dart';

/// Versi aturan form laporan WO (spec §4.2). Naikkan bila aturan berubah.
const workReportFormVersion = 1;

/// Isian laporan WO yang sudah lolos validasi lokal.
class WorkReportInput {
  const WorkReportInput({
    required this.reportType,
    required this.personnelIds,
    required this.location,
    required this.photos,
    required this.occurredAt,
    this.installedQuantity,
    this.notes,
    this.vegetation,
  });

  final String reportType;
  final List<String> personnelIds;

  /// Lokasi aktual dari GPS (bukan target WO).
  final ActualLocation location;
  final List<StoredPhoto> photos;

  /// Waktu kerja di lapangan (dikirim sebagai `occurred_at`).
  final DateTime occurredAt;
  final int? installedQuantity;
  final String? notes;

  /// Observasi vegetasi (hanya laporan ROW `PEKERJAAN_SELESAI`).
  final VegetationReport? vegetation;
}

/// SUBMIT laporan WO = simpan aman di HP dulu, kirim belakangan.
///
/// Urutan: salin foto → satu transaksi SQLite (payload beku +
/// `client_request_id` + referensi foto) → hapus foto draf. Pengiriman
/// dilakukan `OutboxSyncEngine` dengan kunci yang sama di setiap percobaan.
class ReportSubmitter {
  ReportSubmitter({
    required this.local,
    required this.media,
    required this.photos,
  });

  final LocalDatabase local;
  final OutboxMediaStore media;
  final PhotoStore photos;

  /// Mengembalikan ID outbox. Setelah ini laporan aman walau aplikasi
  /// ditutup, HP restart, atau sinyal hilang.
  Future<int> submitWorkReport({
    required String ownerKey,
    required WorkOrderItem item,
    required String draftKey,
    required WorkReportInput input,
  }) async {
    final requirement = PhotoRequirement.forReportType(input.reportType);
    if (requirement == null || !item.reportTypes.contains(input.reportType)) {
      throw ArgumentError.value(input.reportType, 'reportType');
    }
    final photoBytes = input.photos.fold<int>(
      0,
      (sum, photo) => sum + photo.sizeBytes,
    );
    if (photoBytes > PhotoLimits.maxBytesPerRequest) {
      throw StateError(
        'Total ukuran foto melebihi batas aman 6 MB per kiriman.',
      );
    }
    final key = newClientRequestId();

    // Nama field sesuai kontrak: photos_before[0], photos_after[0], ...
    final byField = <String, StoredPhoto>{};
    for (final group in requirement.groups) {
      final inGroup = input.photos.where((p) => p.group == group);
      for (final (i, photo) in inGroup.indexed) {
        byField['${group.apiField}[$i]'] = photo;
      }
    }
    final refs = await media.freeze(
      ownerKey: ownerKey,
      clientRequestId: key,
      photos: byField,
    );

    final payload = <String, dynamic>{
      'report_type': input.reportType,
      'installed_quantity': ?input.installedQuantity,
      if (input.notes != null && input.notes!.trim().isNotEmpty)
        'notes': input.notes!.trim(),
      ...input.location.toApiFields(),
      'occurred_at': isoUtc(input.occurredAt),
      'personnel_ids': input.personnelIds,
      // WP-04: dibekukan dari WO saat laporan disiapkan.
      ...item.revisionFields,
      // WP-05: observasi vegetasi dibekukan bersama payload.
      ...?input.vegetation?.toPayload(),
    };

    final int id;
    try {
      id = await OutboxRepository(local, ownerKey).enqueue(
        NewSubmission(
          kind: woReportKind,
          path: 'work-orders/${item.id}/reports',
          payload: payload,
          formVersion: workReportFormVersion,
          media: refs,
          clientRequestId: key,
          // Isian draf dihapus dalam transaksi yang sama.
          draftKey: draftKey,
          // Mulai dan laporan WO yang sama dikirim berurutan.
          groupKey: woGroupKey(item.id),
        ),
      );
    } on Object {
      // Transaksi gagal: tidak ada kiriman, buang salinan foto saja.
      // Foto draf masih utuh, petugas bisa menekan Kirim lagi.
      await media.deleteFiles(refs.map((r) => r.path));
      rethrow;
    }

    // Foto sudah tersalin dan kiriman tercatat: draf boleh dibersihkan.
    await photos.deleteDraft(ownerKey, draftKey);
    return id;
  }
}
