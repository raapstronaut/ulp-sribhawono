import 'package:flutter/services.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:mobile/core/location/geo_point.dart';
import 'package:mobile/core/location/location_capture_controller.dart';
import 'package:mobile/core/location/location_service.dart';
import 'package:mobile/core/location/maps_launcher.dart';
import 'package:mobile/shared/widgets/wo_status_chip.dart';
import 'package:mobile/features/work_orders/models/work_order.dart';

import '../../support/fake_location.dart';

void main() {
  group('GeoPoint', () {
    test('jarak haversine', () {
      // 0,001° lintang ≈ 111 m.
      const a = GeoPoint(-5.2100, 105.4600);
      const b = GeoPoint(-5.2110, 105.4600);
      expect(a.distanceTo(b), closeTo(111.2, 0.5));
      expect(a.distanceTo(a), 0);
    });

    test('validasi koordinat', () {
      expect(const GeoPoint(-5.2, 105.7).isValid, isTrue);
      expect(const GeoPoint(0, 0).isValid, isFalse);
      expect(const GeoPoint(91, 0).isValid, isFalse);
      expect(const GeoPoint(double.nan, 1).isValid, isFalse);
    });
  });

  group('Google Maps eksternal', () {
    test('URL sama dengan target.google_maps_url dari server', () {
      expect(
        googleMapsUri(const GeoPoint(-5.2, 105.7)).toString(),
        'https://www.google.com/maps/search/?api=1&query=-5.2%2C105.7',
      );
    });

    test('Android menolak membuka → false, bukan crash', () async {
      expect(
        await openInGoogleMaps(
          const GeoPoint(-5.2, 105.7),
          openUrl: (_) async => throw PlatformException(code: 'NO_ACTIVITY'),
        ),
        isFalse,
      );
    });
  });

  group('target vs aktual', () {
    const wo = WorkOrderItem(
      id: 'x',
      code: 'WO-1',
      status: WoStatus.ditugaskan,
      workType: 'PEMASANGAN_APKUK',
      targetLabel: 'JP-045',
      feeder: 'JAIPONG',
      section: 'REC JABO',
      latitude: -5.21099,
      longitude: 105.46007,
    );

    test('WO hanya memberi lokasi TARGET', () {
      final target = wo.targetLocation!;
      expect(target, isA<TargetLocation>());
      expect(target.point, const GeoPoint(-5.21099, 105.46007));
      expect(target.label, 'Tiang JP-045');
    });

    test('WO tanpa koordinat atau 0,0 → tanpa target', () {
      const noCoords = WorkOrderItem(
        id: 'y',
        code: 'WO-2',
        status: WoStatus.ditugaskan,
        workType: 'RABAS',
        targetLabel: 'T',
        feeder: 'F',
        section: 'S',
        latitude: 0,
        longitude: 0,
      );
      expect(noCoords.targetLocation, isNull);
      expect(noCoords.hasCoordinates, isFalse);
    });

    test('controller: jarak aktual ke target', () async {
      final controller = LocationCaptureController(
        service: FakeLocationService(),
        target: wo.targetLocation,
      );
      await controller.capture();
      expect(controller.location?.point, isNot(wo.targetLocation!.point));
      expect(controller.distanceToTarget, closeTo(19, 2));
    });
  });

  group('LocationCaptureController', () {
    test('gagal → tanpa koordinat, tidak memakai target', () async {
      final controller = LocationCaptureController(
        service: FakeLocationService(
          results: [const LocationFailure(LocationFailureKind.timeout)],
        ),
        target: const TargetLocation(GeoPoint(-5.2, 105.7)),
      );
      await controller.capture();
      expect(controller.location, isNull);
      expect(controller.failure?.kind, LocationFailureKind.timeout);
      expect(controller.distanceToTarget, isNull);
    });

    test(
      'perbarui gagal: hasil GPS sebelumnya tetap dengan waktunya',
      () async {
        final service = FakeLocationService(
          results: [
            LocationFound(sampleActual()),
            const LocationFailure(LocationFailureKind.unavailable),
          ],
        );
        final controller = LocationCaptureController(service: service);
        await controller.capture();
        final first = controller.location;
        await controller.capture();

        expect(controller.location, same(first));
        expect(controller.failure?.kind, LocationFailureKind.unavailable);
      },
    );

    test('tombol pengaturan sesuai penyebab', () async {
      final service = FakeLocationService(
        results: [
          const LocationFailure(LocationFailureKind.serviceDisabled),
          const LocationFailure(LocationFailureKind.permissionDeniedForever),
        ],
      );
      final controller = LocationCaptureController(service: service);

      await controller.capture();
      await controller.openSettings();
      expect(service.locationSettingsOpened, 1);

      await controller.capture();
      await controller.openSettings();
      expect(service.appSettingsOpened, 1);
    });
  });
}
