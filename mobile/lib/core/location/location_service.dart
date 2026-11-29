import 'dart:async';

import 'package:geolocator/geolocator.dart';

import 'package:mobile/core/location/geo_point.dart';

/// Penyebab gagal membaca lokasi.
enum LocationFailureKind {
  /// Petugas menolak izin lokasi (masih bisa diminta lagi).
  permissionDenied,

  /// Izin ditolak permanen: hanya bisa diubah di Pengaturan aplikasi.
  permissionDeniedForever,

  /// GPS/lokasi HP dimatikan.
  serviceDisabled,

  /// Sinyal GPS tidak didapat dalam batas waktu.
  timeout,

  /// HP tidak memberi koordinat yang sah.
  unavailable,
}

sealed class LocationResult {
  const LocationResult();
}

class LocationFound extends LocationResult {
  const LocationFound(this.location);
  final ActualLocation location;
}

/// Gagal: **tidak ada koordinat**. Aplikasi tidak boleh mengisi koordinat
/// pengganti (target WO, lokasi terakhir, atau `0,0`).
class LocationFailure extends LocationResult {
  const LocationFailure(this.kind);
  final LocationFailureKind kind;

  String get message => switch (kind) {
    LocationFailureKind.permissionDenied =>
      'Izin lokasi ditolak. Izinkan lokasi agar posisi pelaksanaan tercatat.',
    LocationFailureKind.permissionDeniedForever =>
      'Izin lokasi diblokir. Aktifkan di Pengaturan aplikasi > Izin > Lokasi.',
    LocationFailureKind.serviceDisabled =>
      'GPS HP mati. Nyalakan lokasi lalu coba lagi.',
    LocationFailureKind.timeout =>
      'Sinyal GPS belum didapat. Pindah ke area terbuka lalu coba lagi.',
    LocationFailureKind.unavailable =>
      'Lokasi tidak tersedia dari HP. Coba lagi.',
  };
}

/// Pembaca lokasi aktual. Implementasi palsu dipakai di tes.
abstract class LocationService {
  /// Baca posisi HP sekarang (akurasi tinggi). Tidak memakai lokasi lama.
  Future<LocationResult> current({Duration timeout});

  /// Buka pengaturan lokasi HP (GPS mati).
  Future<bool> openLocationSettings();

  /// Buka pengaturan aplikasi (izin diblokir).
  Future<bool> openAppSettings();
}

/// Akses ke API statis `Geolocator`, dipisah agar logika bisa dites.
class GeolocatorAdapter {
  const GeolocatorAdapter();

  Future<bool> isLocationServiceEnabled() =>
      Geolocator.isLocationServiceEnabled();
  Future<LocationPermission> checkPermission() => Geolocator.checkPermission();
  Future<LocationPermission> requestPermission() =>
      Geolocator.requestPermission();
  Future<LocationAccuracyStatus> getLocationAccuracy() =>
      Geolocator.getLocationAccuracy();
  Future<Position> getCurrentPosition(LocationSettings settings) =>
      Geolocator.getCurrentPosition(locationSettings: settings);
  Future<bool> openLocationSettings() => Geolocator.openLocationSettings();
  Future<bool> openAppSettings() => Geolocator.openAppSettings();
}

/// GPS HP lewat `geolocator`.
class GeolocatorLocationService implements LocationService {
  GeolocatorLocationService({
    GeolocatorAdapter adapter = const GeolocatorAdapter(),
  }) : _geo = adapter;

  final GeolocatorAdapter _geo;

  static const defaultTimeout = Duration(seconds: 20);

  @override
  Future<LocationResult> current({Duration timeout = defaultTimeout}) async {
    try {
      if (!await _geo.isLocationServiceEnabled()) {
        return const LocationFailure(LocationFailureKind.serviceDisabled);
      }

      var permission = await _geo.checkPermission();
      if (permission == LocationPermission.denied) {
        permission = await _geo.requestPermission();
      }
      switch (permission) {
        case LocationPermission.denied:
          return const LocationFailure(LocationFailureKind.permissionDenied);
        case LocationPermission.deniedForever:
          return const LocationFailure(
            LocationFailureKind.permissionDeniedForever,
          );
        case LocationPermission.unableToDetermine:
          return const LocationFailure(LocationFailureKind.unavailable);
        case LocationPermission.whileInUse:
        case LocationPermission.always:
          break;
      }

      final position = await _geo
          .getCurrentPosition(
            LocationSettings(
              accuracy: LocationAccuracy.high,
              timeLimit: timeout,
            ),
          )
          // Pengaman kedua bila plugin tidak menghormati timeLimit.
          .timeout(timeout + const Duration(seconds: 2));

      final point = GeoPoint(position.latitude, position.longitude);
      if (!point.isValid || !position.accuracy.isFinite) {
        return const LocationFailure(LocationFailureKind.unavailable);
      }

      final reduced = await _geo.getLocationAccuracy().then(
        (status) => status == LocationAccuracyStatus.reduced,
        onError: (Object _) => false,
      );
      return LocationFound(
        ActualLocation(
          point: point,
          accuracyM: position.accuracy,
          capturedAt: position.timestamp.toUtc(),
          isMocked: position.isMocked,
          reducedAccuracy: reduced,
        ),
      );
    } on TimeoutException {
      return const LocationFailure(LocationFailureKind.timeout);
    } on LocationServiceDisabledException {
      return const LocationFailure(LocationFailureKind.serviceDisabled);
    } on PermissionDeniedException {
      return const LocationFailure(LocationFailureKind.permissionDenied);
    } on Exception {
      return const LocationFailure(LocationFailureKind.unavailable);
    }
  }

  @override
  Future<bool> openLocationSettings() => _geo.openLocationSettings();

  @override
  Future<bool> openAppSettings() => _geo.openAppSettings();
}
