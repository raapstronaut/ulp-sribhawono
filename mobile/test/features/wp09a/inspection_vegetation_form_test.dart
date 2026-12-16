import 'dart:convert';
import 'dart:io';

import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:mobile/app/app_scope.dart';
import 'package:mobile/core/api/api_client.dart';
import 'package:mobile/core/media/photo_store.dart';
import 'package:mobile/core/storage/local_database.dart';
import 'package:mobile/core/storage/session_store.dart';
import 'package:mobile/core/sync/outbox_media_store.dart';
import 'package:mobile/core/theme/app_theme.dart';
import 'package:mobile/features/auth/data/field_auth.dart';
import 'package:mobile/features/inspection/inspection_screen.dart';
import 'package:sqflite_common_ffi/sqflite_ffi.dart';

import '../../support/fake_location.dart';
import '../../support/fake_photo_capture.dart';
import '../../support/fake_posko_auth.dart';

FieldSession _session({Map<String, dynamic>? features}) => FieldSession(
  token: 'tok',
  account: const {
    'id': 5,
    'role': 'INSPEKSI',
    'team': {'id': 'ti', 'name': 'Tim INSPEKSI'},
  },
  bootstrap: {
    'team': const {'id': 'ti', 'name': 'Tim INSPEKSI'},
    'penyulangs': const [
      {'id': 'pen-1', 'name': 'PUGUNG'},
    ],
    'personnel': const [
      {'id': 'p-1', 'name': 'Petugas A'},
    ],
    'reference_codes': const {
      'INSPECTION_FINDING': [
        {'code': 'POHON_DEKAT', 'label': 'Pohon dekat jaringan'},
      ],
    },
    'features': ?features,
  },
);

void main() {
  late Directory dir;
  late LocalDatabase local;
  setUpAll(sqfliteFfiInit);
  setUp(() {
    dir = Directory.systemTemp.createTempSync('ulp_ins_veg_');
    local = LocalDatabase(
      dbFactory: databaseFactoryFfi,
      dbPath: '${dir.path}${Platform.pathSeparator}u.db',
    );
  });
  tearDown(() async {
    try {
      dir.deleteSync(recursive: true);
    } on FileSystemException {
      // abaikan
    }
  });

  Future<void> settle(WidgetTester tester) async {
    for (var i = 0; i < 10; i++) {
      await tester.runAsync(
        () => Future<void>.delayed(const Duration(milliseconds: 100)),
      );
      await tester.pump(const Duration(milliseconds: 50));
    }
  }

  /// Mengisi kunjungan dengan satu temuan sampai siap dikirim.
  Future<void> fillVisit(WidgetTester tester) async {
    await tester.tap(find.byType(DropdownButtonFormField<String>).first);
    await tester.pumpAndSettle();
    await tester.tap(find.text('PUGUNG').last);
    await tester.pumpAndSettle();
    await tester.tap(find.text('Petugas A'));
    await tester.pump();
    await tester.tap(find.text('Ambil GPS kunjungan'));
    await settle(tester);
    await tester.ensureVisible(find.text('Tambah temuan (ambil foto)'));
    await tester.tap(find.text('Tambah temuan (ambil foto)'));
    await settle(tester);
    // Kompresi foto berjalan di isolate; beri waktu nyata.
    for (
      var i = 0;
      i < 20 && find.text('Foto tersimpan di perangkat').evaluate().isEmpty;
      i++
    ) {
      await settle(tester);
    }
  }

  Future<void> pump(
    WidgetTester tester,
    FieldSession session,
    List<http.Request> posts,
  ) async {
    tester.view.devicePixelRatio = 1;
    tester.view.physicalSize = const Size(400, 3000);
    addTearDown(tester.view.reset);
    final services = AppServices(
      auth: FakePoskoAuth(role: 'INSPEKSI'),
      sessions: MemorySessionStore(),
      workOrdersFor: (_) => throw UnimplementedError(),
      photos: PhotoStore(rootDir: () async => dir),
      camera: FakePhotoCapture(),
      location: FakeLocationService(),
      local: local,
      outboxMedia: OutboxMediaStore(rootDir: () async => dir),
      fieldApi: ApiClient(
        baseUrl: 'https://x.test/api/v1/mobile',
        client: MockClient((r) async {
          if (r.method == 'POST') posts.add(r);
          return http.Response(
            jsonEncode({
              'data': {
                'id': 'v1',
                'code': 'INS-1',
                'client_request_id': null,
                'has_finding': true,
                'findings': [],
              },
              'meta': {'server_time': '2026-12-16T00:00:00Z'},
            }),
            201,
            headers: {'content-type': 'application/json'},
          );
        }),
      ),
    );
    await tester.pumpWidget(
      AppScope(
        services: services,
        child: MaterialApp(
          theme: AppTheme.light(),
          home: InspectionScreen(session: session),
        ),
      ),
    );
    await settle(tester);
  }

  testWidgets('observasi vegetasi per temuan: tervalidasi dan terkirim', (
    tester,
  ) async {
    final posts = <http.Request>[];
    await pump(tester, _session(), posts);
    await fillVisit(tester);

    // Jenis, deskripsi, GPS temuan.
    await tester.tap(find.text('Jenis temuan'));
    await tester.pumpAndSettle();
    await tester.tap(find.text('Pohon dekat jaringan').last);
    await tester.pumpAndSettle();
    await tester.enterText(
      find.widgetWithText(TextField, 'Deskripsi'),
      'Dahan menyentuh jaringan',
    );
    await tester.ensureVisible(find.text('Ambil GPS temuan'));
    await tester.tap(find.text('Ambil GPS temuan'));
    await settle(tester);

    // Toggle vegetasi; isian kosong tidak boleh terkirim.
    await tester.ensureVisible(find.byKey(const ValueKey('veg_toggle_0')));
    await tester.tap(find.byKey(const ValueKey('veg_toggle_0')));
    await tester.pump();
    expect(find.byKey(const ValueKey('veg_id_0')), findsOneWidget);
    await tester.ensureVisible(find.text('Kirim kunjungan'));
    await tester.tap(find.text('Kirim kunjungan'));
    await settle(tester);
    expect(posts, isEmpty, reason: 'ID POHON wajib bila vegetasi dicatat');
    expect(find.textContaining('Observasi vegetasi temuan 1'), findsOneWidget);

    await tester.enterText(find.byKey(const ValueKey('veg_id_0')), 'PH-001');
    await tester.enterText(
      find.byKey(const ValueKey('veg_condition_0')),
      'Dahan 1 m dari konduktor',
    );
    await tester.enterText(find.byKey(const ValueKey('veg_distance_0')), '2,5');
    await tester.tap(
      find.descendant(
        of: find.byKey(const ValueKey('veg_unit_0')),
        matching: find.text('M'),
      ),
    );
    await tester.pump();
    await tester.tap(find.text('Kirim kunjungan'));
    await settle(tester);

    expect(posts, hasLength(1));
    final body = latin1.decode(posts.single.bodyBytes);
    for (final expected in [
      'findings[0][vegetation_id_pohon]',
      'PH-001',
      'findings[0][vegetation_condition_note]',
      'Dahan 1 m dari konduktor',
      'findings[0][vegetation_distance_value]',
      '2,5',
      'findings[0][vegetation_distance_unit]',
    ]) {
      expect(body, contains(expected));
    }
    expect(body, isNot(contains('vegetation_contract')));
  });

  testWidgets('tanpa toggle: tidak ada field vegetasi di kiriman', (
    tester,
  ) async {
    final posts = <http.Request>[];
    await pump(tester, _session(), posts);
    await fillVisit(tester);
    await tester.tap(find.text('Jenis temuan'));
    await tester.pumpAndSettle();
    await tester.tap(find.text('Pohon dekat jaringan').last);
    await tester.pumpAndSettle();
    await tester.enterText(
      find.widgetWithText(TextField, 'Deskripsi'),
      'Dahan menyentuh jaringan',
    );
    await tester.ensureVisible(find.text('Ambil GPS temuan'));
    await tester.tap(find.text('Ambil GPS temuan'));
    await settle(tester);
    await tester.ensureVisible(find.text('Kirim kunjungan'));
    await tester.tap(find.text('Kirim kunjungan'));
    await settle(tester);
    expect(posts, hasLength(1));
    expect(
      latin1.decode(posts.single.bodyBytes),
      isNot(contains('vegetation_')),
    );
  });

  testWidgets('fitur vegetasi belum tersedia: alasan tampil, tanpa field', (
    tester,
  ) async {
    final posts = <http.Request>[];
    await pump(
      tester,
      _session(
        features: {
          'vegetation_observation': {
            'available': false,
            'role_allowed': true,
            'schema_ready': false,
            'flag_enabled': null,
          },
        },
      ),
      posts,
    );
    await fillVisit(tester);
    expect(find.text('Observasi vegetasi belum tersedia'), findsOneWidget);
    expect(find.byKey(const ValueKey('veg_toggle_0')), findsNothing);
  });
}
