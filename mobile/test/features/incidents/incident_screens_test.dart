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
import 'package:mobile/core/storage/outbox_repository.dart';
import 'package:mobile/core/storage/session_store.dart';
import 'package:mobile/core/sync/outbox_media_store.dart';
import 'package:mobile/core/theme/app_theme.dart';
import 'package:mobile/features/auth/data/field_auth.dart';
import 'package:mobile/features/incidents/data/incident_api.dart';
import 'package:mobile/features/incidents/data/incident_models.dart';
import 'package:mobile/features/incidents/screens/incident_detail_screen.dart';
import 'package:mobile/features/incidents/screens/incident_form_screen.dart';
import 'package:mobile/features/incidents/screens/incident_list_screen.dart';
import 'package:sqflite_common_ffi/sqflite_ffi.dart';

import '../../support/fake_location.dart';
import '../../support/fake_photo_capture.dart';
import '../../support/fake_posko_auth.dart';

const _id = '01a26166-0000-7000-8000-000000000001';

Map<String, dynamic> _row({
  String recovery = 'BELUM_PULIH',
  String validation = 'MENUNGGU',
  bool detail = false,
}) => {
  'id': _id,
  'code': 'GGI-20261215-0001',
  'penyulang': 'PUGUNG',
  'penyulang_id': 'pen-1',
  'occurred_at': '2026-12-15T01:00:00+00:00',
  'recovered_at': recovery == 'PULIH' ? '2026-12-15T02:00:00+00:00' : null,
  'duration_minutes': recovery == 'PULIH' ? 60 : null,
  'recovery_status': recovery,
  'validation_status': validation,
  'validation_label': switch (validation) {
    'DISETUJUI' => 'Tervalidasi TL',
    'PERLU_KOREKSI' => 'Perlu koreksi',
    'DITOLAK' => 'Ditolak TL',
    _ => 'Menunggu validasi TL',
  },
  'received_at': '2026-12-15T01:05:00+00:00',
  if (detail) ...{
    'description': 'Trip akibat pohon',
    'validation_note': 'Lengkapi penyebab',
    'history': [
      {
        'event_type': 'DILAPORKAN',
        'label': 'Dilaporkan',
        'note': null,
        'created_at': '2026-12-15T01:05:00+00:00',
      },
    ],
    'media': [],
  },
};

void main() {
  late Directory dir;
  late LocalDatabase local;
  final session = FieldSession(
    token: 'tok',
    account: const {
      'id': 9,
      'role': 'POSKO',
      'team': {'id': 't', 'name': 'POSKO JABUNG'},
    },
    bootstrap: const {
      'penyulangs': [
        {'id': 'pen-1', 'code': 'PGG', 'name': 'PUGUNG'},
      ],
      'reference_codes': {'INCIDENT_CAUSE': <Object>[]},
    },
  );

  setUpAll(sqfliteFfiInit);
  setUp(() {
    dir = Directory.systemTemp.createTempSync('ulp_incident_ui_');
    local = LocalDatabase(
      dbFactory: databaseFactoryFfi,
      dbPath: '${dir.path}${Platform.pathSeparator}u.db',
    );
  });
  tearDown(() async {
    try {
      dir.deleteSync(recursive: true);
    } on FileSystemException {
      // Windows bisa masih memegang berkas sesaat.
    }
  });

  IncidentApi api(Map<String, http.Response Function(http.Request)> routes) =>
      IncidentApi(
        api: ApiClient(
          baseUrl: 'https://x.test/api/v1/mobile',
          client: MockClient((r) async {
            for (final entry in routes.entries) {
              if (r.url.path.endsWith(entry.key)) return entry.value(r);
            }
            return http.Response('{}', 404);
          }),
        ),
        token: 'tok',
      );

  http.Response ok(Object data, [Map<String, dynamic>? meta]) => http.Response(
    jsonEncode({
      'data': data,
      'meta': {'server_time': '2026-12-15T01:06:00+00:00', ...?meta},
    }),
    200,
    headers: {'content-type': 'application/json'},
  );

  Future<void> pump(WidgetTester tester, Widget home, {Size? size}) async {
    tester.view.devicePixelRatio = 1;
    tester.view.physicalSize = size ?? const Size(360, 1200);
    addTearDown(tester.view.reset);
    final sessions = MemorySessionStore();
    final services = AppServices(
      auth: FakePoskoAuth(),
      sessions: sessions,
      workOrdersFor: (_) => throw UnimplementedError(),
      photos: PhotoStore(rootDir: () async => dir),
      camera: FakePhotoCapture(),
      location: FakeLocationService(),
      local: local,
      outboxMedia: OutboxMediaStore(rootDir: () async => dir),
    );
    await tester.pumpWidget(
      AppScope(
        services: services,
        child: MaterialApp(theme: AppTheme.light(), home: home),
      ),
    );
    // Beri waktu SQLite ffi (async nyata) dan permintaan palsu.
    for (var i = 0; i < 6; i++) {
      await tester.runAsync(
        () => Future<void>.delayed(const Duration(milliseconds: 40)),
      );
      await tester.pump(const Duration(milliseconds: 50));
    }
  }

  testWidgets('daftar: dua status ditampilkan terpisah', (tester) async {
    await pump(
      tester,
      IncidentListScreen(
        session: session,
        api: api({
          '/incidents': (_) => ok(
            [_row(recovery: 'PULIH', validation: 'MENUNGGU')],
            {'available': true, 'page': 1, 'last_page': 1},
          ),
        }),
      ),
    );
    expect(find.text('GGI-20261215-0001'), findsOneWidget);
    expect(find.text('Sudah pulih'), findsWidgets);
    expect(find.text('Menunggu validasi TL'), findsOneWidget);
    expect(find.text('Lapor gangguan'), findsOneWidget);
    expect(tester.takeException(), isNull);
  });

  testWidgets('daftar: modul belum tersedia di server dijelaskan', (
    tester,
  ) async {
    await pump(
      tester,
      IncidentListScreen(
        session: session,
        api: api({
          '/incidents': (_) => ok(const [], {'available': false}),
        }),
      ),
    );
    expect(find.textContaining('belum tersedia di server'), findsOneWidget);
    expect(tester.takeException(), isNull);
  });

  testWidgets('daftar: offline menampilkan pesan, form tetap bisa dibuka', (
    tester,
  ) async {
    final offline = IncidentApi(
      api: ApiClient(
        baseUrl: 'https://x.test/api/v1/mobile',
        client: MockClient((_) async => throw http.ClientException('putus')),
      ),
      token: 'tok',
    );
    await pump(tester, IncidentListScreen(session: session, api: offline));
    expect(find.textContaining('offline'), findsOneWidget);
    expect(find.text('Lapor gangguan'), findsOneWidget);
  });

  testWidgets('daftar: 403 INCIDENT_POSKO_ONLY dijelaskan', (tester) async {
    await pump(
      tester,
      IncidentListScreen(
        session: session,
        api: api({
          '/incidents': (_) => http.Response(
            jsonEncode({
              'message': 'Hanya POSKO',
              'errors': {
                'code': ['INCIDENT_POSKO_ONLY'],
              },
            }),
            403,
            headers: {'content-type': 'application/json'},
          ),
        }),
      ),
    );
    expect(find.textContaining('hanya untuk akun POSKO'), findsOneWidget);
  });

  testWidgets('detail: perlu koreksi menampilkan catatan TL dan aksi koreksi', (
    tester,
  ) async {
    final report = IncidentReport.tryParse(
      _row(validation: 'PERLU_KOREKSI', detail: true),
    )!;
    await pump(
      tester,
      IncidentDetailScreen(
        session: session,
        initial: report,
        api: api({
          '/incidents/$_id': (_) =>
              ok(_row(validation: 'PERLU_KOREKSI', detail: true)),
        }),
      ),
    );
    expect(find.textContaining('TL meminta koreksi'), findsOneWidget);
    expect(find.textContaining('Lengkapi penyebab'), findsWidgets);
    expect(find.text('Kirim koreksi'), findsOneWidget);
    expect(find.text('Laporkan pemulihan'), findsOneWidget);
    expect(find.textContaining('Pulih belum tentu'), findsOneWidget);
  });

  testWidgets('detail: laporan pulih tidak menawarkan pemulihan lagi', (
    tester,
  ) async {
    final report = IncidentReport.tryParse(
      _row(recovery: 'PULIH', validation: 'DISETUJUI', detail: true),
    )!;
    await pump(
      tester,
      IncidentDetailScreen(
        session: session,
        initial: report,
        api: api({
          '/incidents/$_id': (_) => ok(
            _row(recovery: 'PULIH', validation: 'DISETUJUI', detail: true),
          ),
        }),
      ),
    );
    expect(find.text('Tervalidasi TL'), findsOneWidget);
    expect(find.text('Laporkan pemulihan'), findsNothing);
    expect(find.text('Kirim koreksi'), findsNothing);
    expect(find.textContaining('60 menit'), findsOneWidget);
  });

  testWidgets('form di layar 320 px: validasi, lalu tersimpan ke outbox', (
    tester,
  ) async {
    await pump(
      tester,
      IncidentFormScreen(
        session: session,
        clock: () => DateTime.utc(2026, 12, 15, 3),
      ),
      size: const Size(320, 900),
    );
    final send = find.text('Simpan & kirim laporan');
    // Draf dibaca dari SQLite (I/O nyata) sebelum form tampil.
    final ready = find.text('Penyulang *');
    for (var i = 0; i < 40 && ready.evaluate().isEmpty; i++) {
      await tester.runAsync(
        () => Future<void>.delayed(const Duration(milliseconds: 50)),
      );
      await tester.pump(const Duration(milliseconds: 50));
    }
    expect(find.text('Lapor gangguan'), findsOneWidget);

    // Kirim kosong: galat tampil, tidak ada kiriman.
    await tester.scrollUntilVisible(
      send,
      300,
      scrollable: find.byType(Scrollable).first,
    );
    await tester.tap(send);
    await tester.pump();
    await tester.drag(find.byType(Scrollable).first, const Offset(0, 3000));
    await tester.pump();
    expect(
      find.textContaining('Pilih penyulang dari daftar', skipOffstage: false),
      findsOneWidget,
    );
    expect(
      find.textContaining('Uraian kejadian wajib', skipOffstage: false),
      findsOneWidget,
    );

    final dropdown = find.byType(DropdownButtonFormField<String>);
    await tester.ensureVisible(dropdown);
    await tester.pump();
    await tester.tap(dropdown);
    await tester.pumpAndSettle();
    await tester.tap(find.text('PUGUNG').last);
    await tester.pumpAndSettle();
    await tester.enterText(
      find.widgetWithText(TextField, 'Uraian kejadian *'),
      'Penyulang trip akibat pohon tumbang',
    );
    await tester.scrollUntilVisible(
      send,
      300,
      scrollable: find.byType(Scrollable).first,
    );
    await tester.tap(send);
    await tester.pump();
    // Penyimpanan SQLite + salinan berkas berjalan di I/O nyata.
    var pending = <OutboxEntry>[];
    for (var i = 0; i < 60 && pending.isEmpty; i++) {
      await tester.runAsync(
        () => Future<void>.delayed(const Duration(milliseconds: 50)),
      );
      await tester.pump(const Duration(milliseconds: 50));
      pending =
          await tester.runAsync(
            () => OutboxRepository(local, session.accountKey).pending(),
          ) ??
          [];
    }
    expect(pending, hasLength(1));
    expect(pending.single.kind, 'INCIDENT_CREATE');
    expect(pending.single.payload['penyulang_id'], 'pen-1');
    expect(pending.single.payload['description'], contains('pohon tumbang'));
    expect(pending.single.payload.containsKey('apkt_number'), isFalse);
    expect(tester.takeException(), isNull);
    await tester.runAsync(local.close);
  });
}
