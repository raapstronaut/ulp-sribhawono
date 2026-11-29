import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:mobile/core/location/geo_point.dart';
import 'package:mobile/core/location/location_capture_controller.dart';
import 'package:mobile/core/location/location_service.dart';
import 'package:mobile/core/theme/app_theme.dart';
import 'package:mobile/shared/widgets/actual_location_field.dart';

import '../support/fake_location.dart';

Future<void> _pump(
  WidgetTester tester,
  LocationCaptureController controller, {
  Future<bool> Function(Uri uri)? openUrl,
}) async {
  await tester.pumpWidget(
    MaterialApp(
      theme: AppTheme.light(),
      home: Scaffold(
        body: SingleChildScrollView(
          child: ActualLocationField(
            controller: controller,
            openUrl: openUrl ?? (_) async => true,
          ),
        ),
      ),
    ),
  );
}

void main() {
  testWidgets('Lihat di Google Maps memakai koordinat AKTUAL', (tester) async {
    Uri? opened;
    final controller = LocationCaptureController(
      service: FakeLocationService(),
      target: const TargetLocation(GeoPoint(-5.21099, 105.46007)),
    );
    await _pump(
      tester,
      controller,
      openUrl: (uri) async {
        opened = uri;
        return true;
      },
    );

    expect(find.text('Lihat di Google Maps'), findsNothing);
    await tester.tap(find.text('Ambil lokasi saya'));
    await tester.pump();
    await tester.tap(find.text('Lihat di Google Maps'));
    await tester.pump();

    expect(opened?.queryParameters['query'], '-5.2111,105.4602');
  });

  testWidgets('akurasi rendah dan lokasi palsu diberi catatan', (tester) async {
    final controller = LocationCaptureController(
      service: FakeLocationService(
        results: [LocationFound(sampleActual(accuracy: 120, mocked: true))],
      ),
    );
    await _pump(tester, controller);
    await tester.tap(find.text('Ambil lokasi saya'));
    await tester.pump();

    expect(find.textContaining('Akurasi GPS rendah'), findsOneWidget);
    expect(find.textContaining('aplikasi lokasi palsu'), findsOneWidget);
  });

  testWidgets('timeout dan izin ditolak: pesan jelas, tanpa koordinat', (
    tester,
  ) async {
    final controller = LocationCaptureController(
      service: FakeLocationService(
        results: [
          const LocationFailure(LocationFailureKind.timeout),
          const LocationFailure(LocationFailureKind.permissionDenied),
        ],
      ),
    );
    await _pump(tester, controller);

    await tester.tap(find.text('Ambil lokasi saya'));
    await tester.pump();
    expect(find.textContaining('Sinyal GPS belum didapat'), findsOneWidget);
    expect(find.textContaining('Akurasi'), findsNothing);

    await tester.tap(find.text('Ambil lokasi saya'));
    await tester.pump();
    expect(find.textContaining('Izin lokasi ditolak'), findsOneWidget);
    expect(find.text('Buka pengaturan aplikasi'), findsNothing);
  });
}
