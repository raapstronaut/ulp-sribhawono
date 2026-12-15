import 'package:mobile/core/location/geo_point.dart';
import 'package:mobile/core/media/photo_compressor.dart';
import 'package:mobile/core/media/photo_group.dart';
import 'package:mobile/core/media/photo_store.dart';
import 'package:mobile/core/storage/local_database.dart';
import 'package:mobile/core/storage/outbox_repository.dart';
import 'package:mobile/core/sync/outbox_media_store.dart';
import 'package:mobile/features/work_orders/data/work_order_actions.dart';

const p0CreateKind = 'P0_CREATE';
const p0ToFindingKind = 'P0_TO_FINDING';

/// Versi aturan form P0 lapangan (spec §4.2).
const p0FieldFormVersion = 1;

/// Sumber P0 lapangan (`source_type`).
enum P0OriginType {
  workOrder('WORK_ORDER'),
  pasilaSession('PASILA_SESSION');

  const P0OriginType(this.apiValue);
  final String apiValue;
}

/// Batas sesuai `P0Controller@store` / `@toFinding`.
const p0DescriptionMin = 10;
const p0TextMax = 2000;
const p0LabelMax = 160;

class P0CreateInput {
  const P0CreateInput({
    required this.source,
    required this.sourceId,
    required this.description,
    required this.location,
    this.assetLabel = '',
    this.section = '',
    this.occurredAt,
  });

  final P0OriginType source;
  final String sourceId;
  final String description;

  /// Koordinat wajib dan harus dari GPS HP.
  final ActualLocation? location;
  final String assetLabel;
  final String section;
  final DateTime? occurredAt;
}

class P0ToFindingInput {
  const P0ToFindingInput({
    required this.reason,
    this.notes = '',
    this.location,
    this.occurredAt,
    this.photosBefore = const [],
    this.photosAfter = const [],
  });

  /// Alasan P0 tidak dapat diselesaikan (≥10 karakter).
  final String reason;
  final String notes;
  final ActualLocation? location;
  final DateTime? occurredAt;
  final List<StoredPhoto> photosBefore;
  final List<StoredPhoto> photosAfter;
}

abstract final class P0FieldRules {
  static const _tolerance = Duration(minutes: 10);

  static Map<String, String> create(P0CreateInput input, {DateTime? now}) {
    final errors = <String, String>{};
    if (input.description.trim().length < p0DescriptionMin) {
      errors['description'] = 'Uraikan masalah P0 (minimal 10 karakter).';
    } else if (input.description.trim().length > p0TextMax) {
      errors['description'] = 'Uraian maksimal 2000 karakter.';
    }
    final location = input.location;
    if (location == null) {
      errors['latitude'] = 'Lokasi wajib diambil dari GPS HP.';
    } else if (location.point.latitude == 0 && location.point.longitude == 0) {
      errors['latitude'] =
          'GPS perangkat belum terkunci (0,0). Ulangi saat lokasi tersedia.';
    }
    if (input.assetLabel.trim().length > p0LabelMax) {
      errors['asset_label'] = 'Label aset maksimal 160 karakter.';
    }
    if (input.section.trim().length > p0LabelMax) {
      errors['section'] = 'Section maksimal 160 karakter.';
    }
    _future(errors, input.occurredAt, now);
    return errors;
  }

  static Map<String, String> toFinding(
    P0ToFindingInput input, {
    DateTime? now,
  }) {
    final errors = <String, String>{};
    if (input.reason.trim().length < p0DescriptionMin) {
      errors['reason'] = 'Jelaskan alasan tidak dapat diselesaikan (min. 10).';
    } else if (input.reason.trim().length > p0TextMax) {
      errors['reason'] = 'Alasan maksimal 2000 karakter.';
    }
    if (input.notes.trim().length > p0TextMax) {
      errors['notes'] = 'Catatan maksimal 2000 karakter.';
    }
    final location = input.location;
    if (location != null &&
        location.point.latitude == 0 &&
        location.point.longitude == 0) {
      errors['latitude'] =
          'GPS perangkat belum terkunci (0,0). Ulangi saat lokasi tersedia.';
    }
    if (input.photosBefore.length > PhotoLimits.maxPhotosPerGroup ||
        input.photosAfter.length > PhotoLimits.maxPhotosPerGroup) {
      errors['photos'] = 'Maksimal 10 foto per jenis.';
    }
    final bytes = [
      ...input.photosBefore,
      ...input.photosAfter,
    ].fold<int>(0, (sum, p) => sum + p.sizeBytes);
    if (bytes > PhotoLimits.maxBytesPerRequest) {
      errors['photos'] = 'Total ukuran foto melebihi batas aman 6 MB.';
    }
    _future(errors, input.occurredAt, now);
    return errors;
  }

  static void _future(
    Map<String, String> errors,
    DateTime? occurredAt,
    DateTime? now,
  ) {
    if (occurredAt != null &&
        occurredAt.toUtc().isAfter(
          (now ?? DateTime.now()).toUtc().add(_tolerance),
        )) {
      errors['occurred_at'] = 'Waktu kejadian tidak boleh di masa depan.';
    }
  }
}

/// Grup outbox agar P0 baru/konversi dikirim setelah kiriman WO yang sama
/// (mulai dan laporan lebih dulu).
String p0GroupKey(String workOrderId) => woGroupKey(workOrderId);

/// SUBMIT P0 lapangan = simpan aman di HP (outbox). Kunci stabil; retry
/// memakai payload yang sama. Flag backend mati → 403 `FIELD_P0_DISABLED`
/// ditangani sync engine (kiriman ditahan, tidak dibuang).
class P0FieldSubmitter {
  P0FieldSubmitter({
    required this.local,
    required this.media,
    required this.photos,
  });

  final LocalDatabase local;
  final OutboxMediaStore media;
  final PhotoStore photos;

  Future<int> create({
    required String ownerKey,
    required P0CreateInput input,

    /// Grup antrean bersama sumbernya (grup WO atau grup sesi PASILA).
    required String groupKey,
  }) => OutboxRepository(local, ownerKey).enqueue(
    NewSubmission(
      kind: p0CreateKind,
      path: 'p0',
      payload: {
        'source_type': input.source.apiValue,
        'source_id': input.sourceId,
        'description': input.description.trim(),
        ...input.location!.toApiFields(),
        if (input.assetLabel.trim().isNotEmpty)
          'asset_label': input.assetLabel.trim(),
        if (input.section.trim().isNotEmpty) 'section': input.section.trim(),
        if (input.occurredAt != null) 'occurred_at': isoUtc(input.occurredAt!),
      },
      formVersion: p0FieldFormVersion,
      groupKey: groupKey,
    ),
  );

  Future<int> toFinding({
    required String ownerKey,
    required String p0Id,
    required String workOrderId,
    required String draftKey,
    required P0ToFindingInput input,
  }) async {
    final all = [...input.photosBefore, ...input.photosAfter];
    final bytes = all.fold<int>(0, (sum, p) => sum + p.sizeBytes);
    if (bytes > PhotoLimits.maxBytesPerRequest) {
      throw StateError(
        'Total ukuran foto melebihi batas aman 6 MB per kiriman.',
      );
    }
    final key = newClientRequestId();
    final byField = <String, StoredPhoto>{
      for (final (i, photo) in input.photosBefore.indexed)
        '${PhotoGroup.before.apiField}[$i]': photo,
      for (final (i, photo) in input.photosAfter.indexed)
        '${PhotoGroup.after.apiField}[$i]': photo,
    };
    final refs = await media.freeze(
      ownerKey: ownerKey,
      clientRequestId: key,
      photos: byField,
    );
    final int id;
    try {
      id = await OutboxRepository(local, ownerKey).enqueue(
        NewSubmission(
          kind: p0ToFindingKind,
          path: 'p0/$p0Id/to-finding',
          payload: {
            'reason': input.reason.trim(),
            if (input.notes.trim().isNotEmpty) 'notes': input.notes.trim(),
            ...?input.location?.toApiFields(),
            if (input.occurredAt != null)
              'occurred_at': isoUtc(input.occurredAt!),
          },
          formVersion: p0FieldFormVersion,
          media: refs,
          clientRequestId: key,
          draftKey: draftKey,
          // Sama dengan laporan WO P0: berurutan dengan kiriman WO itu.
          groupKey: p0GroupKey(workOrderId),
        ),
      );
    } on Object {
      await media.deleteFiles(refs.map((r) => r.path));
      rethrow;
    }
    await photos.deleteDraft(ownerKey, draftKey);
    return id;
  }
}
