import 'package:mobile/core/location/geo_point.dart';
import 'package:mobile/core/location/location_service.dart';

/// Lokasi aktual contoh (dekat tiang contoh JP-045).
ActualLocation sampleActual({
  double lat = -5.21110,
  double lng = 105.46020,
  double accuracy = 8,
  bool mocked = false,
}) => ActualLocation(
  point: GeoPoint(lat, lng),
  accuracyM: accuracy,
  capturedAt: DateTime.utc(2026, 11, 29, 2, 41),
  isMocked: mocked,
);

/// GPS palsu: mengembalikan [results] berurutan, lalu [sampleActual].
class FakeLocationService implements LocationService {
  FakeLocationService({List<LocationResult>? results})
    : results = [...?results];

  final List<LocationResult> results;
  int calls = 0;
  int locationSettingsOpened = 0;
  int appSettingsOpened = 0;

  @override
  Future<LocationResult> current({Duration timeout = Duration.zero}) async {
    calls++;
    if (results.isNotEmpty) return results.removeAt(0);
    return LocationFound(sampleActual());
  }

  @override
  Future<bool> openLocationSettings() async {
    locationSettingsOpened++;
    return true;
  }

  @override
  Future<bool> openAppSettings() async {
    appSettingsOpened++;
    return true;
  }
}
