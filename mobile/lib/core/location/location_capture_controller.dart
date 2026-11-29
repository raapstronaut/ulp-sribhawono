import 'package:flutter/foundation.dart';

import 'package:mobile/core/location/geo_point.dart';
import 'package:mobile/core/location/location_service.dart';

/// State lokasi aktual untuk satu form laporan/temuan.
///
/// [location] hanya berisi hasil GPS sungguhan. Bila pembacaan gagal,
/// [failure] diisi dan [location] tetap seperti sebelumnya (hasil GPS
/// terdahulu dengan waktunya sendiri, atau null); tidak pernah diisi
/// koordinat target WO atau angka buatan.
class LocationCaptureController extends ChangeNotifier {
  LocationCaptureController({required this.service, this.target});

  final LocationService service;

  /// Titik target pekerjaan, untuk menghitung jarak (opsional).
  final TargetLocation? target;

  ActualLocation? _location;
  LocationFailure? _failure;
  bool _busy = false;
  bool _disposed = false;

  ActualLocation? get location => _location;
  LocationFailure? get failure => _failure;
  bool get busy => _busy;

  /// Jarak lokasi aktual ke target, meter.
  double? get distanceToTarget {
    final actual = _location;
    final t = target;
    if (actual == null || t == null) return null;
    return actual.point.distanceTo(t.point);
  }

  void _notify() {
    if (!_disposed) notifyListeners();
  }

  Future<void> capture() async {
    if (_busy) return;
    _busy = true;
    _failure = null;
    _notify();
    try {
      switch (await service.current()) {
        case LocationFound(:final location):
          _location = location;
        case final LocationFailure failure:
          _failure = failure;
      }
    } finally {
      _busy = false;
      _notify();
    }
  }

  /// Tindakan lanjutan sesuai penyebab gagal.
  Future<void> openSettings() async {
    switch (_failure?.kind) {
      case LocationFailureKind.serviceDisabled:
        await service.openLocationSettings();
      case LocationFailureKind.permissionDeniedForever:
        await service.openAppSettings();
      default:
        break;
    }
  }

  @override
  void dispose() {
    _disposed = true;
    super.dispose();
  }
}
