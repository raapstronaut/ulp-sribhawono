import 'package:mobile/core/location/geo_point.dart';
import 'package:mobile/core/media/photo_group.dart';
import 'package:mobile/core/media/photo_compressor.dart';
import 'package:mobile/core/media/photo_store.dart';
import 'package:mobile/core/storage/local_database.dart';
import 'package:mobile/core/storage/outbox_repository.dart';
import 'package:mobile/core/sync/outbox_media_store.dart';
import 'package:mobile/features/pasila/data/pasila_api.dart';
import 'package:mobile/features/reports/data/photo_rules.dart';

const pasilaFindingKind = 'PASILA_FINDING';
const pasilaNilKind = 'PASILA_NIL';
const pasilaCloseKind = 'PASILA_CLOSE';

/// Versi aturan form PASILA (spec §4.2).
const pasilaFormVersion = 1;

/// Batas sesuai `PasilaController` / `PasilaFindingService`.
const findingDescriptionMin = 5;
const nilNoteMin = 10;
const pasilaTextMax = 2000;
const pasilaPersonnelMax = 20;

/// Satu grup outbox per sesi: temuan dan laporan nihil dikirim sebelum
/// penutupan (bila penutupan tiba lebih dulu, server menolak 409).
String pasilaGroupKey(String sessionId) => 'pasila-$sessionId';

/// Kiriman sesi ini yang masih di HP, plus peringatan penutupan yang sudah
/// diterima server.
class PasilaPending {
  const PasilaPending({this.entries = const [], this.closeWarnings = const {}});

  final List<OutboxEntry> entries;

  /// `meta.warnings` penutupan yang sudah diterima server (kode → pesan).
  final Map<String, String> closeWarnings;

  List<OutboxEntry> get findings =>
      entries.where((e) => e.kind == pasilaFindingKind).toList();
  OutboxEntry? get nil =>
      entries.where((e) => e.kind == pasilaNilKind).firstOrNull;
  OutboxEntry? get close =>
      entries.where((e) => e.kind == pasilaCloseKind).firstOrNull;
}

/// Aksi sesi yang ditawarkan. Mengikuti aturan server, ditambah kiriman yang
/// masih di HP agar tidak membuat kiriman yang pasti ditolak (409).
class PasilaActions {
  const PasilaActions._({
    required this.canAddFinding,
    required this.canReportNil,
    required this.canClose,
    this.nilBlocked,
    this.closeBlocked,
    this.lateFinding = false,
  });

  factory PasilaActions.of(PasilaSessionDetail detail, PasilaPending pending) {
    final session = detail.session;
    final closed = session.isClosed || pending.close != null;
    final serverFindings =
        detail.findings.isNotEmpty || session.findingCount > 0;
    final hasFinding = serverFindings || pending.findings.isNotEmpty;
    final nilExists = detail.nilReport != null || pending.nil != null;
    final activeNil =
        (detail.nilReport?.isActive ?? false) || pending.nil != null;

    final nilBlocked = closed
        ? 'Sesi sudah ditutup.'
        : hasFinding
        ? 'Sesi ini sudah memiliki temuan; laporan nihil tidak dapat dibuat.'
        : nilExists
        ? 'Sesi ini sudah memiliki laporan nihil.'
        : null;
    final closeBlocked = session.isClosed
        ? 'Sesi sudah ditutup.'
        : pending.close != null
        ? 'Penutupan sesi ini sudah tersimpan di HP dan menunggu dikirim.'
        : !hasFinding && !activeNil
        ? 'Kirim minimal satu temuan atau laporan nihil sebelum menutup sesi.'
        : null;
    return PasilaActions._(
      // Server tetap menerima temuan setelah sesi ditutup (dicatat
      // terlambat), selama waktu kejadian di dalam shift sesi.
      canAddFinding: true,
      lateFinding: closed,
      canReportNil: nilBlocked == null,
      canClose: closeBlocked == null,
      nilBlocked: nilBlocked,
      closeBlocked: closeBlocked,
    );
  }

  final bool canAddFinding;
  final bool canReportNil;
  final bool canClose;
  final String? nilBlocked;
  final String? closeBlocked;

  /// Temuan baru akan tercatat sebagai kiriman setelah sesi ditutup.
  final bool lateFinding;
}

/// Isian temuan per titik (`POST /pasila/{id}/findings`).
class FindingInput {
  const FindingInput({
    required this.findingCode,
    required this.description,
    required this.location,
    required this.photos,
    required this.personnelIds,
    required this.occurredAt,
    this.section,
    this.assetLabel,
  });

  final String? findingCode;
  final String description;
  final ActualLocation? location;
  final List<StoredPhoto> photos;
  final List<String> personnelIds;
  final DateTime? occurredAt;

  /// Null = Section sesi.
  final String? section;
  final String? assetLabel;
}

/// Isian laporan nihil (`POST /pasila/{id}/nil-report`).
class NilInput {
  const NilInput({
    required this.note,
    required this.location,
    required this.personnelIds,
    required this.occurredAt,
    required this.confirmed,
  });

  final String note;
  final ActualLocation? location;
  final List<String> personnelIds;
  final DateTime? occurredAt;

  /// Petugas menyatakan eksplisit bahwa patroli selesai tanpa temuan.
  final bool confirmed;
}

/// Isian penutupan (`POST /pasila/{id}/close`).
class CloseInput {
  const CloseInput({
    required this.personnelIds,
    required this.occurredAt,
    this.note,
    this.location,
  });

  final List<String> personnelIds;
  final DateTime? occurredAt;
  final String? note;

  /// Opsional pada penutupan.
  final ActualLocation? location;
}

/// Validasi lokal yang meniru validator dan `PasilaFindingService`.
abstract final class PasilaRules {
  static const _tolerance = Duration(minutes: 10);

  static String? _gps(ActualLocation? location, {bool required = true}) {
    if (location == null) {
      return required ? 'Lokasi wajib diambil dari GPS HP.' : null;
    }
    final p = location.point;
    if (p.latitude == 0 && p.longitude == 0) {
      return 'GPS perangkat belum terkunci (0,0). Ulangi saat lokasi tersedia.';
    }
    return null;
  }

  static String? _personnel(List<String> ids) => ids.isEmpty
      ? 'Pilih minimal satu petugas yang benar-benar melapor.'
      : ids.length > pasilaPersonnelMax
      ? 'Maksimal $pasilaPersonnelMax petugas.'
      : null;

  /// Temuan dan nihil: di dalam jendela shift sesi, ≤ jam sekarang + 10 m.
  static String? _inShift(DateTime? at, PasilaSession session, DateTime now) {
    if (at == null) return 'Isi waktu kejadian.';
    final t = at.toUtc();
    if (t.isAfter(now.toUtc().add(_tolerance))) {
      return 'Waktu kejadian tidak boleh di masa depan.';
    }
    final start = session.startsAt;
    final end = session.endsAt;
    if (start != null &&
        end != null &&
        (t.isBefore(start) || !t.isBefore(end))) {
      return 'Waktu kejadian harus di dalam Shift ${session.shiftCode} sesi ini.';
    }
    return null;
  }

  static Map<String, String> finding(
    FindingInput input, {
    required PasilaSessionDetail detail,
    required DateTime now,
  }) {
    final errors = <String, String>{};
    if (detail.findingCodes.isEmpty) {
      errors['finding_code'] =
          'Kode temuan PASILA belum tersedia; Admin perlu mengisi Master Data.';
    } else if (!detail.findingCodes.containsKey(input.findingCode)) {
      errors['finding_code'] = 'Pilih kode temuan dari daftar.';
    }
    final text = input.description.trim();
    if (text.length < findingDescriptionMin) {
      errors['description'] = 'Uraikan temuan (minimal 5 karakter).';
    } else if (text.length > pasilaTextMax) {
      errors['description'] = 'Uraian maksimal 2000 karakter.';
    }
    final options = {for (final s in detail.sections) s.section};
    final section = input.section;
    if (section == null && detail.session.section == null) {
      errors['section'] =
          'Sesi belum memiliki Section. Pilih Section milik Posko ini.';
    } else if (section != null && !options.contains(section)) {
      errors['section'] = 'Pilih Section dari daftar milik Posko ini.';
    }
    final photoErrors = PhotoRequirement.pasilaFinding.validate(input.photos);
    if (photoErrors.isNotEmpty) errors['photos'] = photoErrors.values.first;
    final gps = _gps(input.location);
    if (gps != null) errors['latitude'] = gps;
    final when = _inShift(input.occurredAt, detail.session, now);
    if (when != null) errors['occurred_at'] = when;
    final people = _personnel(input.personnelIds);
    if (people != null) errors['personnel_ids'] = people;
    return errors;
  }

  static Map<String, String> nil(
    NilInput input, {
    required PasilaSessionDetail detail,
    required DateTime now,
  }) {
    final errors = <String, String>{};
    if (!input.confirmed) {
      errors['confirmed'] =
          'Centang pernyataan bahwa patroli selesai tanpa temuan.';
    }
    final note = input.note.trim();
    if (note.length < nilNoteMin) {
      errors['note'] =
          'Laporan nihil wajib menyebut area/rute yang dipatroli '
          '(minimal 10 karakter).';
    } else if (note.length > pasilaTextMax) {
      errors['note'] = 'Catatan maksimal 2000 karakter.';
    }
    final gps = _gps(input.location);
    if (gps != null) errors['latitude'] = gps;
    final when = _inShift(input.occurredAt, detail.session, now);
    if (when != null) errors['occurred_at'] = when;
    final people = _personnel(input.personnelIds);
    if (people != null) errors['personnel_ids'] = people;
    return errors;
  }

  static Map<String, String> close(
    CloseInput input, {
    required PasilaSessionDetail detail,
    required DateTime now,
  }) {
    final errors = <String, String>{};
    final at = input.occurredAt?.toUtc();
    final start = detail.session.startsAt;
    if (at == null) {
      errors['occurred_at'] = 'Isi waktu penutupan.';
    } else if (at.isAfter(now.toUtc().add(_tolerance))) {
      errors['occurred_at'] = 'Waktu penutupan tidak boleh di masa depan.';
    } else if (start != null && at.isBefore(start)) {
      errors['occurred_at'] =
          'Waktu penutupan tidak boleh sebelum shift sesi dimulai.';
    }
    if ((input.note?.trim().length ?? 0) > pasilaTextMax) {
      errors['note'] = 'Catatan maksimal 2000 karakter.';
    }
    final gps = _gps(input.location, required: false);
    if (gps != null) errors['latitude'] = gps;
    final people = _personnel(input.personnelIds);
    if (people != null) errors['personnel_ids'] = people;
    return errors;
  }
}

/// SUBMIT PASILA = simpan aman di HP (outbox) lalu dikirim otomatis dengan
/// `client_request_id` yang sama di setiap percobaan.
class PasilaSubmitter {
  PasilaSubmitter({
    required this.local,
    required this.media,
    required this.photos,
  });

  final LocalDatabase local;
  final OutboxMediaStore media;
  final PhotoStore photos;

  Future<PasilaPending> pending(String ownerKey, String sessionId) async {
    final outbox = OutboxRepository(local, ownerKey);
    final group = pasilaGroupKey(sessionId);
    final acked = await outbox.acknowledgedInGroup(group);
    final close = acked.where((e) => e.kind == pasilaCloseKind).firstOrNull;
    final warnings = close?.responseMeta['warnings'];
    return PasilaPending(
      entries: await outbox.pendingInGroup(group),
      closeWarnings: warnings is Map
          ? {for (final e in warnings.entries) '${e.key}': '${e.value}'}
          : const {},
    );
  }

  Future<int> finding({
    required String ownerKey,
    required String sessionId,
    required String draftKey,
    required FindingInput input,
  }) async {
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
    final inGroup = input.photos.where((p) => p.group == PhotoGroup.finding);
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
          kind: pasilaFindingKind,
          path: 'pasila/$sessionId/findings',
          payload: {
            'finding_code': input.findingCode,
            'description': input.description.trim(),
            'section': ?input.section,
            if (input.assetLabel != null && input.assetLabel!.trim().isNotEmpty)
              'asset_label': input.assetLabel!.trim(),
            ...input.location!.toApiFields(),
            'occurred_at': isoUtc(input.occurredAt!),
            'personnel_ids': input.personnelIds,
          },
          formVersion: pasilaFormVersion,
          media: refs,
          clientRequestId: key,
          groupKey: pasilaGroupKey(sessionId),
        ),
      );
    } on Object {
      await media.deleteFiles(refs.map((r) => r.path));
      rethrow;
    }
    await photos.deleteDraft(ownerKey, draftKey);
    return id;
  }

  Future<int> nil({
    required String ownerKey,
    required String sessionId,
    required NilInput input,
  }) => OutboxRepository(local, ownerKey).enqueue(
    NewSubmission(
      kind: pasilaNilKind,
      path: 'pasila/$sessionId/nil-report',
      payload: {
        'note': input.note.trim(),
        ...input.location!.toApiFields(),
        'occurred_at': isoUtc(input.occurredAt!),
        'personnel_ids': input.personnelIds,
      },
      formVersion: pasilaFormVersion,
      groupKey: pasilaGroupKey(sessionId),
    ),
  );

  Future<int> close({
    required String ownerKey,
    required String sessionId,
    required CloseInput input,
  }) => OutboxRepository(local, ownerKey).enqueue(
    NewSubmission(
      kind: pasilaCloseKind,
      path: 'pasila/$sessionId/close',
      payload: {
        'occurred_at': isoUtc(input.occurredAt!),
        'personnel_ids': input.personnelIds,
        if (input.note != null && input.note!.trim().isNotEmpty)
          'note': input.note!.trim(),
        ...?input.location?.toApiFields(),
      },
      formVersion: pasilaFormVersion,
      groupKey: pasilaGroupKey(sessionId),
    ),
  );
}
