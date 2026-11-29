import 'dart:math' as math;

/// Satu titik koordinat WGS84.
class GeoPoint {
  const GeoPoint(this.latitude, this.longitude);

  final double latitude;
  final double longitude;

  /// Koordinat yang masuk akal untuk dikirim ke server: angka sah, di dalam
  /// rentang, dan bukan `0,0` (server menolak `0,0` sebagai GPS kosong).
  bool get isValid =>
      latitude.isFinite &&
      longitude.isFinite &&
      latitude.abs() <= 90 &&
      longitude.abs() <= 180 &&
      !(latitude == 0 && longitude == 0);

  /// `-5.21099, 105.46007`
  String get label =>
      '${latitude.toStringAsFixed(5)}, ${longitude.toStringAsFixed(5)}';

  /// Jarak permukaan bumi (haversine) dalam meter.
  double distanceTo(GeoPoint other) {
    const earthRadius = 6371000.0;
    double rad(double deg) => deg * math.pi / 180;
    final dLat = rad(other.latitude - latitude);
    final dLng = rad(other.longitude - longitude);
    final a =
        math.pow(math.sin(dLat / 2), 2) +
        math.cos(rad(latitude)) *
            math.cos(rad(other.latitude)) *
            math.pow(math.sin(dLng / 2), 2);
    return 2 * earthRadius * math.asin(math.min(1, math.sqrt(a)));
  }

  @override
  bool operator ==(Object other) =>
      other is GeoPoint &&
      other.latitude == latitude &&
      other.longitude == longitude;

  @override
  int get hashCode => Object.hash(latitude, longitude);
}

/// Koordinat **target** pekerjaan dari server (tiang/titik WO).
/// Dipakai untuk navigasi; tidak pernah dikirim sebagai lokasi pelaksanaan.
class TargetLocation {
  const TargetLocation(this.point, {this.label});

  final GeoPoint point;

  /// Mis. `Tiang JP-045`.
  final String? label;
}

/// Koordinat **aktual** pelaksanaan dari GPS HP saat petugas di lapangan.
/// Hanya dibuat dari pembacaan GPS sungguhan ([LocationService]).
class ActualLocation {
  const ActualLocation({
    required this.point,
    required this.accuracyM,
    required this.capturedAt,
    this.isMocked = false,
    this.reducedAccuracy = false,
  });

  final GeoPoint point;

  /// Radius akurasi dari HP, meter (`gps_accuracy_m`).
  final double accuracyM;

  /// Waktu pembacaan GPS (UTC).
  final DateTime capturedAt;

  /// Android melaporkan lokasi dari aplikasi "mock location".
  final bool isMocked;

  /// Pengguna hanya memberi izin lokasi perkiraan (Android 12+).
  final bool reducedAccuracy;

  /// Di atas ini akurasi dianggap kurang baik (perlu diperhatikan Admin).
  static const poorAccuracyM = 50.0;

  bool get isPoorAccuracy => accuracyM > poorAccuracyM;

  /// Field multipart/JSON sesuai kontrak laporan dan temuan.
  Map<String, Object> toApiFields() => {
    'latitude': point.latitude,
    'longitude': point.longitude,
    'gps_accuracy_m': double.parse(accuracyM.toStringAsFixed(1)),
  };
}
