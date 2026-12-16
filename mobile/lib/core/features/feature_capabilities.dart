/// Kemampuan server dari `GET /bootstrap` → `data.features` (WP-09A B4).
///
/// Hanya informasi untuk menjelaskan keadaan kepada petugas. Server tetap
/// memeriksa setiap mutasi, jadi 403 `*_DISABLED`, 409, 422, dan 503 tetap
/// ditangani walau bootstrap sempat menyatakan tersedia.
///
/// Aturan:
/// - Blok `features` tidak ada (server lama) → [FeatureCapabilities.unknown]:
///   semua fitur dianggap boleh dicoba; perilaku berbasis kode galat.
/// - `flag_enabled` boleh null (kemampuan tanpa flag).
/// - Mematikan fitur tidak pernah menyembunyikan histori yang boleh dibaca,
///   dan tidak menghapus draf atau outbox.
library;

/// Nama kemampuan sesuai kontrak.
abstract final class Feature {
  static const incidentReporting = 'incident_reporting';
  static const fieldP0 = 'field_p0';
  static const escalationKind = 'escalation_kind';
  static const vegetationObservation = 'vegetation_observation';
  static const rowReportVegetationRequired = 'row_report_vegetation_required';

  static const all = [
    incidentReporting,
    fieldP0,
    escalationKind,
    vegetationObservation,
    rowReportVegetationRequired,
  ];
}

class FeatureCapability {
  const FeatureCapability({
    required this.available,
    required this.roleAllowed,
    required this.schemaReady,
    this.flagEnabled,
  });

  static FeatureCapability? tryParse(Object? value) {
    if (value is! Map) return null;
    final available = value['available'];
    final role = value['role_allowed'];
    final schema = value['schema_ready'];
    if (available is! bool || role is! bool || schema is! bool) return null;
    final flag = value['flag_enabled'];
    return FeatureCapability(
      available: available,
      roleAllowed: role,
      schemaReady: schema,
      flagEnabled: flag is bool ? flag : null,
    );
  }

  final bool available;
  final bool roleAllowed;
  final bool schemaReady;

  /// Null = kemampuan tanpa flag rollout.
  final bool? flagEnabled;

  /// Alasan fitur belum tersedia; null bila tersedia.
  String? get reason {
    if (available) return null;
    if (!roleAllowed) return 'Fitur ini tidak tersedia untuk role akun ini.';
    if (!schemaReady) {
      return 'Server belum menyiapkan modul ini (pembaruan database belum '
          'dijalankan). Hubungi admin sistem.';
    }
    if (flagEnabled == false) {
      return 'Fitur ini belum diaktifkan di server. Data yang sudah '
          'dibuat tetap tersimpan di HP.';
    }
    return 'Fitur ini belum tersedia di server.';
  }
}

class FeatureCapabilities {
  const FeatureCapabilities._(this._map, {required this.known});

  /// Server lama: tidak ada informasi.
  static const unknown = FeatureCapabilities._({}, known: false);

  factory FeatureCapabilities.fromBootstrap(Map<String, dynamic>? bootstrap) {
    final raw = bootstrap?['features'];
    if (raw is! Map) return unknown;
    final map = <String, FeatureCapability>{};
    for (final entry in raw.entries) {
      final capability = FeatureCapability.tryParse(entry.value);
      if (capability != null) map['${entry.key}'] = capability;
    }
    return FeatureCapabilities._(map, known: true);
  }

  final Map<String, FeatureCapability> _map;

  /// Server mengirim blok `features`.
  final bool known;

  FeatureCapability? operator [](String name) => _map[name];

  /// False hanya bila server menyatakan tidak tersedia. Tanpa informasi
  /// (server lama atau kemampuan tak dikenal) fitur boleh dicoba.
  bool isAvailable(String name) => _map[name]?.available ?? true;

  /// Alasan fitur belum tersedia (null bila boleh dipakai atau tidak ada info).
  String? reasonFor(String name) => _map[name]?.reason;
}
