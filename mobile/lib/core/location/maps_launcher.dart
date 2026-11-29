import 'package:flutter/services.dart';
import 'package:url_launcher/url_launcher.dart';

import 'package:mobile/core/location/geo_point.dart';

/// Membuka URL di aplikasi luar (Google Maps). Bisa diganti di tes.
typedef OpenUrl = Future<bool> Function(Uri uri);

Future<bool> openExternally(Uri uri) =>
    launchUrl(uri, mode: LaunchMode.externalApplication);

/// URL Google Maps yang sama dengan `target.google_maps_url` dari server:
/// `https://www.google.com/maps/search/?api=1&query=lat,lng`.
Uri googleMapsUri(GeoPoint point) => Uri.https(
  'www.google.com',
  '/maps/search/',
  {'api': '1', 'query': '${point.latitude},${point.longitude}'},
);

/// Buka [point] di Google Maps eksternal. `false` bila tidak bisa dibuka
/// (tanpa aplikasi peta/browser, atau Android menolak).
Future<bool> openInGoogleMaps(
  GeoPoint point, {
  OpenUrl openUrl = openExternally,
}) async {
  try {
    return await openUrl(googleMapsUri(point));
  } on PlatformException {
    return false;
  }
}
