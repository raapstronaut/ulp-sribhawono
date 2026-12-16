import 'package:mobile/shared/widgets/server_photos.dart';
import 'package:mobile/core/location/geo_point.dart';
import 'package:mobile/core/media/photo_store.dart';

/// Status pemulihan (`recovery_status`). Berbeda dari status validasi TL.
enum IncidentRecovery {
  belumPulih('BELUM_PULIH', 'Belum pulih'),
  pulih('PULIH', 'Sudah pulih');

  const IncidentRecovery(this.code, this.label);
  final String code;
  final String label;

  static IncidentRecovery? fromApi(Object? value) {
    for (final status in values) {
      if (status.code == value) return status;
    }
    return null;
  }
}

/// Status validasi TL Teknik (`validation_status`). Diterima server
/// bukan berarti tervalidasi; pulih bukan berarti tervalidasi.
enum IncidentValidation {
  menunggu('MENUNGGU', 'Menunggu validasi TL'),
  perluKoreksi('PERLU_KOREKSI', 'Perlu koreksi'),
  disetujui('DISETUJUI', 'Tervalidasi TL'),
  ditolak('DITOLAK', 'Ditolak TL');

  const IncidentValidation(this.code, this.label);
  final String code;
  final String label;

  static IncidentValidation? fromApi(Object? value) {
    for (final status in values) {
      if (status.code == value) return status;
    }
    return null;
  }
}

/// Satu baris riwayat laporan (`history[]`).
class IncidentEvent {
  const IncidentEvent({
    required this.type,
    required this.label,
    this.note,
    this.createdAt,
  });

  factory IncidentEvent.fromJson(Map<String, dynamic> json) => IncidentEvent(
    type: '${json['event_type'] ?? ''}',
    label: '${json['label'] ?? json['event_type'] ?? ''}',
    note: _text(json['note']),
    createdAt: DateTime.tryParse('${json['created_at'] ?? ''}'),
  );

  final String type;
  final String label;
  final String? note;
  final DateTime? createdAt;
}

/// Ringkasan laporan dari `GET /incidents` dan detail dari
/// `GET /incidents/{id}`. Status hanya dari server; tidak ada hitungan
/// durasi, validasi, atau analitik di aplikasi selain tampilan
/// `duration_minutes` yang dikirim server.
class IncidentReport {
  const IncidentReport({
    required this.id,
    required this.code,
    required this.recovery,
    required this.validation,
    this.recoveryRaw,
    this.validationRaw,
    this.validationLabel,
    this.penyulang,
    this.penyulangId,
    this.occurredAt,
    this.recoveredAt,
    this.durationMinutes,
    this.receivedAt,
    this.description,
    this.actionsTaken,
    this.causeCode,
    this.causeNote,
    this.noTiang,
    this.assetLabel,
    this.apktNumber,
    this.latitude,
    this.longitude,
    this.validationNote,
    this.sectionName,
    this.history = const [],
    this.mediaCount = 0,
    this.photos = const [],
    this.isDetail = false,
  });

  /// Null bila `id`/`code` tidak ada: baris rusak tidak ditampilkan.
  static IncidentReport? tryParse(Object? value) {
    if (value is! Map) return null;
    final json = Map<String, dynamic>.from(value);
    final id = _text(json['id']);
    final code = _text(json['code']);
    if (id == null || code == null) return null;
    final recovery = IncidentRecovery.fromApi(json['recovery_status']);
    final validation = IncidentValidation.fromApi(json['validation_status']);
    return IncidentReport(
      id: id,
      code: code,
      recovery: recovery,
      validation: validation,
      recoveryRaw: _text(json['recovery_status']),
      validationRaw: _text(json['validation_status']),
      validationLabel: _text(json['validation_label']),
      penyulang: _text(json['penyulang']),
      penyulangId: _text(json['penyulang_id']),
      occurredAt: DateTime.tryParse('${json['occurred_at'] ?? ''}'),
      recoveredAt: DateTime.tryParse('${json['recovered_at'] ?? ''}'),
      durationMinutes: json['duration_minutes'] is num
          ? (json['duration_minutes'] as num).toInt()
          : null,
      receivedAt: DateTime.tryParse('${json['received_at'] ?? ''}'),
      description: _text(json['description']),
      actionsTaken: _text(json['actions_taken']),
      causeCode: _text(json['cause_code']),
      causeNote: _text(json['cause_note']),
      noTiang: _text(json['no_tiang']),
      assetLabel: _text(json['asset_label']),
      apktNumber: _text(json['apkt_number']),
      latitude: _number(json['latitude']),
      longitude: _number(json['longitude']),
      validationNote: _text(json['validation_note']),
      sectionName: _text(json['section_name']),
      history: [
        for (final e in (json['history'] as List?) ?? const [])
          if (e is Map) IncidentEvent.fromJson(Map<String, dynamic>.from(e)),
      ],
      mediaCount: json['media'] is List ? (json['media'] as List).length : 0,
      photos: ServerPhotoRef.incidentPhotos(id, json['media']),
      isDetail: json.containsKey('history'),
    );
  }

  final String id;
  final String code;

  /// Null bila server mengirim nilai yang belum dikenal aplikasi
  /// (lihat [recoveryRaw]); ditampilkan apa adanya.
  final IncidentRecovery? recovery;
  final IncidentValidation? validation;
  final String? recoveryRaw;
  final String? validationRaw;
  final String? validationLabel;
  final String? penyulang;
  final String? penyulangId;
  final DateTime? occurredAt;
  final DateTime? recoveredAt;
  final int? durationMinutes;
  final DateTime? receivedAt;
  final String? description;
  final String? actionsTaken;
  final String? causeCode;
  final String? causeNote;
  final String? noTiang;
  final String? assetLabel;
  final String? apktNumber;
  final double? latitude;
  final double? longitude;
  final String? validationNote;
  final String? sectionName;
  final List<IncidentEvent> history;
  final int mediaCount;

  /// Foto di server (`media[]`), diambil lewat endpoint media yang sah.
  final List<ServerPhotoRef> photos;

  /// Respons detail (memuat riwayat), bukan ringkasan daftar.
  final bool isDetail;

  String get recoveryLabel =>
      recovery?.label ?? recoveryRaw ?? 'Status pemulihan tidak dikenal';

  /// Label validasi dari server bila ada, jika tidak dari kode.
  String get validationText =>
      validationLabel ??
      validation?.label ??
      validationRaw ??
      'Status validasi tidak dikenal';

  bool get isRecovered => recovery == IncidentRecovery.pulih;

  /// Pemulihan hanya untuk laporan yang belum pulih dan belum ditolak TL
  /// (server menjawab 409 `INCIDENT_CLOSED` untuk laporan ditolak).
  bool get canReportRecovery =>
      recovery == IncidentRecovery.belumPulih &&
      validation != IncidentValidation.ditolak;

  /// Koreksi POSKO hanya saat TL meminta koreksi.
  bool get canCorrect => validation == IncidentValidation.perluKoreksi;

  GeoPoint? get point {
    final lat = latitude;
    final lng = longitude;
    if (lat == null || lng == null) return null;
    final p = GeoPoint(lat, lng);
    return p.isValid ? p : null;
  }
}

/// Halaman daftar laporan (`meta.available=false` = skema server belum ada).
class IncidentPage {
  const IncidentPage({
    required this.items,
    required this.available,
    this.page = 1,
    this.lastPage = 1,
    this.skipped = 0,
    this.rows = const [],
  });

  final List<IncidentReport> items;

  /// Baris JSON sah apa adanya (untuk cache offline).
  final List<Object?> rows;

  /// `meta.available`: false bila migrasi WP-06 belum diterapkan di server.
  final bool available;
  final int page;
  final int lastPage;

  /// Baris tanpa `id`/`code` yang dibuang.
  final int skipped;

  bool get hasMore => page < lastPage;
}

/// Isian laporan gangguan baru atau koreksi.
class IncidentInput {
  const IncidentInput({
    required this.penyulangId,
    required this.occurredAt,
    required this.description,
    this.recoveredAt,
    this.actionsTaken = '',
    this.causeCode,
    this.causeNote = '',
    this.noTiang = '',
    this.assetLabel = '',
    this.apktNumber = '',
    this.location,
    this.photos = const [],
  });

  final String? penyulangId;
  final DateTime? occurredAt;
  final DateTime? recoveredAt;
  final String description;
  final String actionsTaken;

  /// Null = penyebab belum diketahui (jangan dipaksa).
  final String? causeCode;
  final String causeNote;
  final String noTiang;
  final String assetLabel;

  /// Hanya bila sudah ada dari APKT; tidak pernah dikarang.
  final String apktNumber;
  final ActualLocation? location;
  final List<StoredPhoto> photos;
}

/// Isian pelaporan pemulihan.
class RecoveryInput {
  const RecoveryInput({
    required this.recoveredAt,
    this.actionsTaken = '',
    this.photos = const [],
  });

  final DateTime? recoveredAt;
  final String actionsTaken;
  final List<StoredPhoto> photos;
}

String? _text(Object? value) {
  final text = value?.toString().trim() ?? '';
  return text.isEmpty ? null : text;
}

double? _number(Object? value) =>
    value is num ? value.toDouble() : double.tryParse('${value ?? ''}');
