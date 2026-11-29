import 'dart:io';

import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:mobile/app/app_scope.dart';
import 'package:mobile/core/location/location_service.dart';
import 'package:mobile/core/media/photo_capture.dart';
import 'package:mobile/core/media/photo_store.dart';
import 'package:mobile/core/storage/session_store.dart';
import 'package:mobile/core/theme/app_theme.dart';
import 'package:mobile/features/reports/screens/work_report_screen.dart';
import 'package:mobile/features/work_orders/models/work_order.dart';
import 'package:mobile/shared/widgets/photo_attachment_field.dart';
import 'package:mobile/shared/widgets/wo_status_chip.dart';

import '../../support/fake_location.dart';
import '../../support/fake_photo_capture.dart';
import '../../support/fake_posko_auth.dart';
import '../../support/fake_work_orders.dart';

final _apkuk = sampleActive.first; // PEMASANGAN_SELESAI + TEMUAN_SUDAH_LENGKAP

const _rowWo = WorkOrderItem(
  id: '00000000-0000-4000-8000-0000000000aa',
  code: 'WO-ROW-20261129-0001',
  status: WoStatus.ditugaskan,
  workType: 'RABAS',
  targetLabel: 'Titik vegetasi JP-100',
  feeder: 'JAIPONG',
  section: 'REC JABO',
  reportTypes: ['PEKERJAAN_SELESAI'],
);

void main() {
  late Directory root;
  late PhotoStore photos;

  setUp(() {
    root = Directory.systemTemp.createTempSync('ulp_form_');
    photos = PhotoStore(rootDir: () async => root);
  });
  tearDown(() {
    try {
      root.deleteSync(recursive: true);
    } on FileSystemException {
      // Windows mengunci file yang masih ditampilkan Image.file.
    }
  });

  /// Selesaikan IO file dan isolate kompresi (tidak jalan di fake async):
  /// tunggu sampai tidak ada indikator memuat/memproses.
  Future<void> settle(WidgetTester tester) async {
    for (var i = 0; i < 60; i++) {
      await tester.runAsync(
        () => Future<void>.delayed(const Duration(milliseconds: 50)),
      );
      // Majukan jam palsu juga, agar animasi pindah halaman selesai.
      await tester.pump(const Duration(milliseconds: 50));
      if (i >= 3 && find.byType(CircularProgressIndicator).evaluate().isEmpty) {
        // Satu putaran lagi untuk navigasi/snackbar yang menyusul.
        await tester.runAsync(
          () => Future<void>.delayed(const Duration(milliseconds: 50)),
        );
        await tester.pump();
        return;
      }
    }
  }

  Future<void> pumpForm(
    WidgetTester tester, {
    WorkOrderItem? item,
    String reportType = 'PEMASANGAN_SELESAI',
    FakePhotoCapture? camera,
    FakeLocationService? location,
  }) async {
    tester.view.devicePixelRatio = 1;
    tester.view.physicalSize = const Size(400, 1400);
    addTearDown(tester.view.reset);
    final sessions = MemorySessionStore();
    await tester.runAsync(() => sessions.save(fakeSession().toJson()));
    await tester.pumpWidget(
      AppScope(
        services: AppServices(
          auth: FakePoskoAuth(),
          sessions: sessions,
          workOrdersFor: (_) => FakeWorkOrderSource(),
          photos: photos,
          camera: camera ?? FakePhotoCapture(),
          location: location ?? FakeLocationService(),
        ),
        child: MaterialApp(
          theme: AppTheme.light(),
          home: WorkReportScreen(item: item ?? _apkuk, reportType: reportType),
        ),
      ),
    );
    await settle(tester);
  }

  Finder field(String label) => find.ancestor(
    of: find.text(label),
    matching: find.byType(PhotoAttachmentField),
  );

  Future<void> takePhoto(WidgetTester tester, String label) async {
    await tester.tap(
      find.descendant(of: field(label), matching: find.text('Ambil foto')),
    );
    await settle(tester);
  }

  testWidgets('laporan selesai APKUK: Foto Before dan After wajib', (
    tester,
  ) async {
    await pumpForm(tester);

    expect(find.text('Laporan selesai'), findsOneWidget);
    expect(find.text('Foto Before *'), findsOneWidget);
    expect(find.text('Foto After *'), findsOneWidget);
    expect(find.text('Foto bukti *'), findsNothing);

    await tester.tap(find.text('Kirim laporan'));
    await tester.pump();
    expect(
      find.text('Foto Before wajib diisi minimal 1 foto.'),
      findsOneWidget,
    );
    expect(find.text('Foto After wajib diisi minimal 1 foto.'), findsOneWidget);
  });

  testWidgets('galat hilang saat foto diambil; lengkap = boleh kirim', (
    tester,
  ) async {
    await pumpForm(tester);
    await tester.tap(find.text('Kirim laporan'));
    await tester.pump();

    await takePhoto(tester, 'Foto Before *');
    expect(find.text('Foto Before wajib diisi minimal 1 foto.'), findsNothing);
    expect(find.text('Foto After wajib diisi minimal 1 foto.'), findsOneWidget);
    expect(find.bySemanticsLabel('Foto Before 1'), findsOneWidget);

    await takePhoto(tester, 'Foto After *');
    await tester.tap(find.text('Ambil lokasi saya'));
    await tester.pump();
    await tester.tap(find.text('Kirim laporan'));
    await tester.pump();
    expect(find.textContaining('Foto dan lokasi lengkap'), findsOneWidget);
  });

  testWidgets('APKUK sudah lengkap: hanya foto bukti wajib', (tester) async {
    await pumpForm(tester, reportType: 'TEMUAN_SUDAH_LENGKAP');

    expect(find.text('APKUK sudah lengkap'), findsOneWidget);
    expect(find.text('Foto bukti *'), findsOneWidget);
    expect(find.text('Foto Before *'), findsNothing);

    await tester.tap(find.text('Kirim laporan'));
    await tester.pump();
    expect(find.text('Foto bukti wajib diisi minimal 1 foto.'), findsOneWidget);
  });

  testWidgets('WO ROW (PEKERJAAN_SELESAI): Before dan After wajib', (
    tester,
  ) async {
    await pumpForm(tester, item: _rowWo, reportType: 'PEKERJAAN_SELESAI');
    expect(find.text('Foto Before *'), findsOneWidget);
    expect(find.text('Foto After *'), findsOneWidget);
  });

  testWidgets('jenis laporan yang tidak berlaku untuk WO ditolak', (
    tester,
  ) async {
    await pumpForm(tester, item: _rowWo, reportType: 'TEMUAN_SUDAH_LENGKAP');
    expect(
      find.text('Jenis laporan ini tidak berlaku untuk WO ini.'),
      findsOneWidget,
    );
    expect(find.text('Kirim laporan'), findsNothing);
  });

  testWidgets('foto tetap ada setelah form ditutup dan dibuka lagi', (
    tester,
  ) async {
    await pumpForm(tester);
    await takePhoto(tester, 'Foto Before *');
    expect(find.text('1/10'), findsOneWidget);

    await tester.pumpWidget(const SizedBox());
    await pumpForm(tester);

    expect(find.bySemanticsLabel('Foto Before 1'), findsOneWidget);
  });

  testWidgets('izin kamera ditolak menampilkan petunjuk', (tester) async {
    await pumpForm(
      tester,
      camera: FakePhotoCapture(
        results: [
          const CaptureFailed(
            CameraPhotoCapture.permissionMessage,
            permissionDenied: true,
          ),
        ],
      ),
    );
    await takePhoto(tester, 'Foto Before *');

    expect(find.text(CameraPhotoCapture.permissionMessage), findsOneWidget);
    expect(find.bySemanticsLabel('Foto Before 1'), findsNothing);
  });

  testWidgets('pratinjau: ambil ulang mengganti, hapus perlu konfirmasi', (
    tester,
  ) async {
    await pumpForm(tester);
    await takePhoto(tester, 'Foto Before *');
    final firstId = (await tester.runAsync(
      () => photos.list('account:1', 'wo-${_apkuk.id}-PEMASANGAN_SELESAI'),
    ))!.single.id;

    await tester.tap(find.bySemanticsLabel('Foto Before 1'));
    await settle(tester);
    expect(find.byType(PhotoPreviewScreen), findsOneWidget);

    await tester.tap(find.text('Ambil ulang'));
    await settle(tester);
    final afterRetake = (await tester.runAsync(
      () => photos.list('account:1', 'wo-${_apkuk.id}-PEMASANGAN_SELESAI'),
    ))!;
    expect(afterRetake, hasLength(1));
    expect(afterRetake.single.id, isNot(firstId));

    await tester.tap(find.bySemanticsLabel('Foto Before 1'));
    await settle(tester);
    await tester.tap(find.text('Hapus'));
    await tester.pumpAndSettle();
    expect(find.text('Hapus foto?'), findsOneWidget);
    await tester.tap(find.widgetWithText(FilledButton, 'Hapus'));
    // Hapus file berjalan di IO sungguhan: tunggu sampai pratinjau tertutup.
    for (var i = 0; i < 60; i++) {
      await tester.runAsync(
        () => Future<void>.delayed(const Duration(milliseconds: 50)),
      );
      await tester.pump(const Duration(milliseconds: 50));
      if (find.byType(PhotoPreviewScreen).evaluate().isEmpty) break;
    }
    await tester.pumpAndSettle();

    expect(find.byType(PhotoPreviewScreen), findsNothing);
    expect(find.bySemanticsLabel('Foto Before 1'), findsNothing);
  });

  group('lokasi pelaksanaan', () {
    testWidgets('wajib diambil dari GPS sebelum kirim', (tester) async {
      await pumpForm(tester);
      await tester.tap(find.text('Kirim laporan'));
      await tester.pump();

      expect(
        find.text('Lokasi pelaksanaan wajib diambil dari GPS HP.'),
        findsOneWidget,
      );
    });

    testWidgets('menampilkan koordinat aktual, akurasi, jarak ke target', (
      tester,
    ) async {
      await pumpForm(tester);
      await tester.tap(find.text('Ambil lokasi saya'));
      await tester.pump();

      expect(find.text('-5.21110, 105.46020'), findsOneWidget);
      expect(find.textContaining('Akurasi ±8 m'), findsOneWidget);
      expect(find.textContaining('29 Nov · 09:41 WIB'), findsOneWidget);
      expect(find.textContaining('Jarak ke titik target:'), findsOneWidget);
      expect(find.text('Perbarui lokasi'), findsOneWidget);
      // Koordinat aktual berbeda dari target WO.
      expect(find.text(_apkuk.coordinates), findsNothing);
    });

    testWidgets('GPS mati: tanpa koordinat, tombol pengaturan lokasi', (
      tester,
    ) async {
      final gps = FakeLocationService(
        results: [const LocationFailure(LocationFailureKind.serviceDisabled)],
      );
      await pumpForm(tester, location: gps);
      await tester.tap(find.text('Ambil lokasi saya'));
      await tester.pump();

      expect(
        find.text('GPS HP mati. Nyalakan lokasi lalu coba lagi.'),
        findsOneWidget,
      );
      expect(find.textContaining('Akurasi'), findsNothing);

      await tester.tap(find.text('Buka pengaturan lokasi'));
      await tester.pump();
      expect(gps.locationSettingsOpened, 1);

      await tester.tap(find.text('Kirim laporan'));
      await tester.pump();
      expect(find.textContaining('Foto dan lokasi lengkap'), findsNothing);
    });

    testWidgets('izin diblokir: tombol pengaturan aplikasi', (tester) async {
      final gps = FakeLocationService(
        results: [
          const LocationFailure(LocationFailureKind.permissionDeniedForever),
        ],
      );
      await pumpForm(tester, location: gps);
      await tester.tap(find.text('Ambil lokasi saya'));
      await tester.pump();

      await tester.tap(find.text('Buka pengaturan aplikasi'));
      await tester.pump();
      expect(gps.appSettingsOpened, 1);
    });
  });
}
