import 'package:mobile/core/media/photo_compressor.dart';
import 'package:mobile/core/media/photo_group.dart';
import 'package:mobile/core/media/photo_store.dart';
import 'package:mobile/core/storage/local_database.dart';
import 'package:mobile/core/storage/outbox_repository.dart';
import 'package:mobile/core/sync/outbox_media_store.dart';
import 'package:mobile/features/incidents/data/incident_models.dart';

const incidentCreateKind = 'INCIDENT_CREATE';
const incidentRecoveryKind = 'INCIDENT_RECOVERY';
const incidentCorrectionKind = 'INCIDENT_CORRECTION';

/// Versi aturan form gangguan (spec §4.2).
const incidentFormVersion = 1;

/// Laporan baru berdiri sendiri (tidak terkait WO/PASILA).
const incidentCreateGroupKey = 'incidents';

/// Pemulihan dan koreksi satu laporan dikirim berurutan.
String incidentGroupKey(String incidentId) => 'incident-$incidentId';

/// Kunci draf foto untuk setiap jenis form.
const incidentCreateDraftKey = 'incident-new';
String incidentRecoveryDraftKey(String id) => 'incident-$id-recovery';
String incidentCorrectionDraftKey(String id) => 'incident-$id-correction';

const incidentDescriptionMin = 5;
const incidentTextMax = 4000;
const incidentCauseNoteMax = 2000;

/// Validasi lokal sebatas aturan `IncidentController`. Server tetap
/// pemeriksa akhir; aplikasi tidak menghitung durasi atau validasi.
abstract final class IncidentRules {
  static const _tolerance = Duration(minutes: 10);

  static Map<String, String> create(
    IncidentInput input, {
    required Set<String> penyulangIds,
    required Set<String> causeCodes,
    required DateTime now,
  }) {
    final errors = <String, String>{};
    final penyulang = input.penyulangId;
    if (penyulang == null || !penyulangIds.contains(penyulang)) {
      errors['penyulang_id'] = 'Pilih penyulang dari daftar.';
    }
    _times(errors, input.occurredAt, input.recoveredAt, now);
    _fields(errors, input, causeCodes);
    if (input.description.trim().length < incidentDescriptionMin) {
      errors['description'] = 'Uraian kejadian wajib (minimal 5 karakter).';
    }
    _photos(errors, input.photos);
    return errors;
  }

  /// Koreksi: semua field opsional kecuali yang diisi harus sah.
  static Map<String, String> correction(
    IncidentInput input, {
    required Set<String> penyulangIds,
    required Set<String> causeCodes,
    required DateTime now,
  }) {
    final errors = <String, String>{};
    final penyulang = input.penyulangId;
    if (penyulang != null && !penyulangIds.contains(penyulang)) {
      errors['penyulang_id'] = 'Pilih penyulang dari daftar.';
    }
    if (input.occurredAt != null) {
      _times(errors, input.occurredAt, input.recoveredAt, now);
    }
    _fields(errors, input, causeCodes);
    final description = input.description.trim();
    if (description.isNotEmpty && description.length < incidentDescriptionMin) {
      errors['description'] = 'Uraian minimal 5 karakter.';
    }
    _photos(errors, input.photos);
    return errors;
  }

  static Map<String, String> recovery(
    RecoveryInput input, {
    required DateTime? occurredAt,
    required DateTime now,
  }) {
    final errors = <String, String>{};
    final at = input.recoveredAt?.toUtc();
    if (at == null) {
      errors['recovered_at'] = 'Isi waktu pulih.';
    } else if (at.isAfter(now.toUtc().add(_tolerance))) {
      errors['recovered_at'] = 'Waktu pulih tidak boleh di masa depan.';
    } else if (occurredAt != null && at.isBefore(occurredAt.toUtc())) {
      errors['recovered_at'] =
          'Waktu pulih tidak boleh sebelum waktu kejadian.';
    }
    if (input.actionsTaken.trim().length > incidentTextMax) {
      errors['actions_taken'] = 'Tindakan maksimal 4000 karakter.';
    }
    _photos(errors, input.photos);
    return errors;
  }

  static void _times(
    Map<String, String> errors,
    DateTime? occurred,
    DateTime? recovered,
    DateTime now,
  ) {
    final limit = now.toUtc().add(_tolerance);
    if (occurred == null) {
      errors['occurred_at'] = 'Isi waktu kejadian.';
    } else if (occurred.toUtc().isAfter(limit)) {
      errors['occurred_at'] = 'Waktu kejadian tidak boleh di masa depan.';
    }
    if (recovered != null) {
      if (recovered.toUtc().isAfter(limit)) {
        errors['recovered_at'] = 'Waktu pulih tidak boleh di masa depan.';
      } else if (occurred != null &&
          recovered.toUtc().isBefore(occurred.toUtc())) {
        errors['recovered_at'] =
            'Waktu pulih tidak boleh sebelum waktu kejadian.';
      }
    }
  }

  static void _fields(
    Map<String, String> errors,
    IncidentInput input,
    Set<String> causeCodes,
  ) {
    final cause = input.causeCode;
    // Penyebab opsional: null = belum diketahui. Bila diisi harus kode
    // aktif dari server, tidak dikarang aplikasi.
    if (cause != null && !causeCodes.contains(cause)) {
      errors['cause_code'] = 'Pilih penyebab dari daftar atau kosongkan.';
    }
    if (input.description.trim().length > incidentTextMax) {
      errors['description'] = 'Uraian maksimal 4000 karakter.';
    }
    if (input.actionsTaken.trim().length > incidentTextMax) {
      errors['actions_taken'] = 'Tindakan maksimal 4000 karakter.';
    }
    if (input.causeNote.trim().length > incidentCauseNoteMax) {
      errors['cause_note'] = 'Catatan penyebab maksimal 2000 karakter.';
    }
    if (input.noTiang.trim().length > 64) {
      errors['no_tiang'] = 'Nomor tiang maksimal 64 karakter.';
    }
    if (input.assetLabel.trim().length > 255) {
      errors['asset_label'] = 'Label aset maksimal 255 karakter.';
    }
    if (input.apktNumber.trim().length > 64) {
      errors['apkt_number'] = 'Nomor APKT maksimal 64 karakter.';
    }
    final location = input.location;
    if (location != null &&
        location.point.latitude == 0 &&
        location.point.longitude == 0) {
      errors['latitude'] =
          'GPS perangkat belum terkunci (0,0). Ulangi saat lokasi tersedia.';
    }
  }

  static void _photos(Map<String, String> errors, List<StoredPhoto> photos) {
    if (photos.length > PhotoLimits.maxPhotosPerGroup) {
      errors['photos'] = 'Maksimal 10 foto.';
    }
    final bytes = photos.fold<int>(0, (sum, p) => sum + p.sizeBytes);
    if (bytes > PhotoLimits.maxBytesPerRequest) {
      errors['photos'] = 'Total ukuran foto melebihi batas aman 6 MB.';
    }
  }
}

/// SUBMIT gangguan = simpan aman di HP (outbox), kirim belakangan dengan
/// `client_request_id` yang sama di setiap percobaan. Pemulihan dan koreksi
/// memakai kunci baru masing-masing.
class IncidentSubmitter {
  IncidentSubmitter({
    required this.local,
    required this.media,
    required this.photos,
  });

  final LocalDatabase local;
  final OutboxMediaStore media;
  final PhotoStore photos;

  /// Kiriman gangguan akun ini yang belum diterima server.
  Future<List<OutboxEntry>> pending(String ownerKey) async {
    final all = await OutboxRepository(local, ownerKey).pending();
    return [
      for (final e in all)
        if (e.kind.startsWith('INCIDENT_')) e,
    ];
  }

  Future<int> create({
    required String ownerKey,
    required String draftKey,
    required IncidentInput input,
  }) {
    return _submit(
      ownerKey: ownerKey,
      draftKey: draftKey,
      kind: incidentCreateKind,
      path: 'incidents',
      groupKey: incidentCreateGroupKey,
      photoList: input.photos,
      payload: {
        'penyulang_id': input.penyulangId,
        'occurred_at': isoUtc(input.occurredAt!),
        if (input.recoveredAt != null)
          'recovered_at': isoUtc(input.recoveredAt!),
        'description': input.description.trim(),
        ..._optional(input),
      },
    );
  }

  Future<int> recovery({
    required String ownerKey,
    required String incidentId,
    required String draftKey,
    required RecoveryInput input,
  }) {
    return _submit(
      ownerKey: ownerKey,
      draftKey: draftKey,
      kind: incidentRecoveryKind,
      path: 'incidents/$incidentId/recovery',
      groupKey: incidentGroupKey(incidentId),
      photoList: input.photos,
      payload: {
        'recovered_at': isoUtc(input.recoveredAt!),
        if (input.actionsTaken.trim().isNotEmpty)
          'actions_taken': input.actionsTaken.trim(),
      },
    );
  }

  /// [changes] hanya berisi field yang benar-benar diubah petugas
  /// (nama API → nilai), ditambah [note].
  Future<int> correction({
    required String ownerKey,
    required String incidentId,
    required String draftKey,
    required Map<String, dynamic> changes,
    required String note,
    required List<StoredPhoto> photoList,
  }) {
    return _submit(
      ownerKey: ownerKey,
      draftKey: draftKey,
      kind: incidentCorrectionKind,
      path: 'incidents/$incidentId/corrections',
      groupKey: incidentGroupKey(incidentId),
      photoList: photoList,
      payload: {...changes, if (note.trim().isNotEmpty) 'note': note.trim()},
    );
  }

  static Map<String, dynamic> _optional(IncidentInput input) => {
    if (input.actionsTaken.trim().isNotEmpty)
      'actions_taken': input.actionsTaken.trim(),
    'cause_code': ?input.causeCode,
    if (input.causeNote.trim().isNotEmpty) 'cause_note': input.causeNote.trim(),
    if (input.noTiang.trim().isNotEmpty) 'no_tiang': input.noTiang.trim(),
    if (input.assetLabel.trim().isNotEmpty)
      'asset_label': input.assetLabel.trim(),
    if (input.apktNumber.trim().isNotEmpty)
      'apkt_number': input.apktNumber.trim(),
    ...?input.location?.toApiFields(),
  };

  Future<int> _submit({
    required String ownerKey,
    required String draftKey,
    required String kind,
    required String path,
    required String groupKey,
    required List<StoredPhoto> photoList,
    required Map<String, dynamic> payload,
  }) async {
    final bytes = photoList.fold<int>(0, (sum, p) => sum + p.sizeBytes);
    if (bytes > PhotoLimits.maxBytesPerRequest) {
      throw StateError(
        'Total ukuran foto melebihi batas aman 6 MB per kiriman.',
      );
    }
    final key = newClientRequestId();
    final inGroup = photoList.where((p) => p.group == PhotoGroup.finding);
    final refs = await media.freeze(
      ownerKey: ownerKey,
      clientRequestId: key,
      photos: {
        for (final (i, photo) in inGroup.indexed)
          '${PhotoGroup.finding.apiField}[$i]': photo,
      },
    );
    final int id;
    try {
      id = await OutboxRepository(local, ownerKey).enqueue(
        NewSubmission(
          kind: kind,
          path: path,
          payload: payload,
          formVersion: incidentFormVersion,
          media: refs,
          clientRequestId: key,
          draftKey: draftKey,
          groupKey: groupKey,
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
