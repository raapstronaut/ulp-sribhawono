import 'dart:async';

import 'package:flutter_test/flutter_test.dart';
import 'package:geolocator/geolocator.dart';
import 'package:mobile/core/location/geo_point.dart';
import 'package:mobile/core/location/location_service.dart';

Position _position({
  double lat = -5.2101,
  double lng = 105.7202,
  double accuracy = 6.5,
  bool mocked = false,
}) => Position(
  latitude: lat,
  longitude: lng,
  timestamp: DateTime.utc(2026, 11, 29, 2, 40, 12),
  accuracy: accuracy,
  altitude: 0,
  altitudeAccuracy: 0,
  heading: 0,
  headingAccuracy: 0,
  speed: 0,
  speedAccuracy: 0,
  isMocked: mocked,
);

/// Geolocator palsu yang mencatat panggilan.
class _FakeGeo extends GeolocatorAdapter {
  _FakeGeo({
    this.serviceEnabled = true,
    this.permission = LocationPermission.whileInUse,
    this.afterRequest,
    this.position,
    this.error,
    this.accuracyStatus = LocationAccuracyStatus.precise,
    this.hang = false,
  });

  final bool serviceEnabled;
  final LocationPermission permission;
  final LocationPermission? afterRequest;
  final Position? position;
  final Exception? error;
  final LocationAccuracyStatus accuracyStatus;
  final bool hang;
  int requestCalls = 0;
  int positionCalls = 0;
  LocationSettings? lastSettings;

  @override
  Future<bool> isLocationServiceEnabled() async => serviceEnabled;
  @override
  Future<LocationPermission> checkPermission() async => permission;
  @override
  Future<LocationPermission> requestPermission() async {
    requestCalls++;
    return afterRequest ?? permission;
  }

  @override
  Future<LocationAccuracyStatus> getLocationAccuracy() async => accuracyStatus;

  @override
  Future<Position> getCurrentPosition(LocationSettings settings) async {
    positionCalls++;
    lastSettings = settings;
    if (hang) return Completer<Position>().future;
    if (error != null) throw error!;
    return position ?? _position();
  }
}

Future<LocationResult> _read(_FakeGeo geo, {Duration? timeout}) =>
    GeolocatorLocationService(adapter: geo)
        .current(timeout: timeout ?? const Duration(seconds: 5));

Matcher _failsWith(LocationFailureKind kind) =>
    isA<LocationFailure>().having((f) => f.kind, 'kind', kind);

void main() {
  test('GPS berhasil: koordinat, akurasi, dan waktu dari HP', () async {
    final geo = _FakeGeo();
    final result = await _read(geo);

    expect(result, isA<LocationFound>());
    final location = (result as LocationFound).location;
    expect(location.point, const GeoPoint(-5.2101, 105.7202));
    expect(location.accuracyM, 6.5);
    expect(location.capturedAt, DateTime.utc(2026, 11, 29, 2, 40, 12));
    expect(location.isMocked, isFalse);
    expect(location.reducedAccuracy, isFalse);
    expect(geo.lastSettings?.accuracy, LocationAccuracy.high);
    expect(location.toApiFields(), {
      'latitude': -5.2101,
      'longitude': 105.7202,
      'gps_accuracy_m': 6.5,
    });
  });

  test('GPS HP mati → serviceDisabled, posisi tidak dibaca', () async {
    final geo = _FakeGeo(serviceEnabled: false);
    expect(await _read(geo), _failsWith(LocationFailureKind.serviceDisabled));
    expect(geo.positionCalls, 0);
  });

  test('izin belum ada → diminta; ditolak → permissionDenied', () async {
    final geo = _FakeGeo(
      permission: LocationPermission.denied,
      afterRequest: LocationPermission.denied,
    );
    expect(await _read(geo), _failsWith(LocationFailureKind.permissionDenied));
    expect(geo.requestCalls, 1);
    expect(geo.positionCalls, 0);
  });

  test('izin diminta lalu diberi → lokasi terbaca', () async {
    final geo = _FakeGeo(
      permission: LocationPermission.denied,
      afterRequest: LocationPermission.whileInUse,
    );
    expect(await _read(geo), isA<LocationFound>());
  });

  test('izin diblokir permanen → tidak meminta ulang', () async {
    final geo = _FakeGeo(permission: LocationPermission.deniedForever);
    expect(
      await _read(geo),
      _failsWith(LocationFailureKind.permissionDeniedForever),
    );
    expect(geo.requestCalls, 0);
  });

  test('tanpa sinyal dalam batas waktu → timeout, tanpa koordinat', () async {
    expect(
      await _read(
        _FakeGeo(error: TimeoutException('gps')),
        timeout: const Duration(seconds: 1),
      ),
      _failsWith(LocationFailureKind.timeout),
    );
  });

  test('plugin tidak menjawab sama sekali → tetap timeout', () async {
    final result = await _read(
      _FakeGeo(hang: true),
      timeout: const Duration(milliseconds: 10),
    ).timeout(const Duration(seconds: 5));
    expect(result, _failsWith(LocationFailureKind.timeout));
  });

  test('GPS dimatikan saat membaca → serviceDisabled', () async {
    expect(
      await _read(_FakeGeo(error: const LocationServiceDisabledException())),
      _failsWith(LocationFailureKind.serviceDisabled),
    );
  });

  test('galat lain → unavailable', () async {
    expect(
      await _read(_FakeGeo(error: Exception('rusak'))),
      _failsWith(LocationFailureKind.unavailable),
    );
  });

  test('koordinat 0,0 atau tidak sah tidak pernah dikembalikan', () async {
    for (final position in [
      _position(lat: 0, lng: 0),
      _position(lat: double.nan),
      _position(lat: 200),
      _position(accuracy: double.infinity),
    ]) {
      expect(
        await _read(_FakeGeo(position: position)),
        _failsWith(LocationFailureKind.unavailable),
      );
    }
  });

  test('izin lokasi perkiraan dan lokasi palsu ditandai', () async {
    final result = await _read(
      _FakeGeo(
        accuracyStatus: LocationAccuracyStatus.reduced,
        position: _position(accuracy: 1200, mocked: true),
      ),
    );
    final location = (result as LocationFound).location;
    expect(location.reducedAccuracy, isTrue);
    expect(location.isMocked, isTrue);
    expect(location.isPoorAccuracy, isTrue);
  });

  test('setiap kegagalan punya pesan untuk petugas', () {
    for (final kind in LocationFailureKind.values) {
      expect(LocationFailure(kind).message, isNotEmpty);
    }
  });
}
