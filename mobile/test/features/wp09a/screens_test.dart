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
import 'package:mobile/features/incidents/data/incident_api.dart';
import 'package:mobile/features/incidents/screens/incident_list_screen.dart';
import 'package:mobile/features/inspection/inspection_api.dart';
import 'package:mobile/features/inspection/inspection_history_screen.dart';
import 'package:mobile/features/work_orders/data/work_order_read_api.dart';
import 'package:mobile/features/work_orders/models/work_order.dart';
import 'package:mobile/features/work_orders/screens/detail_wo_screen.dart';
import 'package:mobile/shared/widgets/server_photos.dart';
import 'package:sqflite_common_ffi/sqflite_ffi.dart';

import '../../support/fake_location.dart';
import '../../support/fake_photo_capture.dart';
import '../../support/fake_posko_auth.dart';

const _woId = '01a27ac1-80ab-700e-85af-7a250b593bab';
const _childId = '01a27ac1-80df-7378-8b80-1bdfff453fed';
const _escId = '01a27ac1-80d2-71c4-b1ba-8222be981073';
const _visitId = '01a27ac1-810b-721f-820c-bd7d5ffe764d';
const _incidentId = '01a27ac1-813d-7010-af48-6489192501ae';

// PNG 1x1 valid.
final _png = base64Decode(
  'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==',
);

http.Response _ok(Object data, [Map<String, dynamic>? meta]) => http.Response(
  jsonEncode({
    'data': data,
    'meta': {'server_time': '2026-12-16T01:00:00+00:00', ...?meta},
  }),
  200,
  headers: {'content-type': 'application/json'},
);

FieldSession _session({
  String role = 'POSKO',
  String teamId = 'team-a',
  Map<String, dynamic>? features,
}) => FieldSession(
  token: 'tok',
  account: {
    'id': 9,
    'role': role,
    'team': {'id': teamId, 'name': 'Tim $role', 'posko_id': 'p1'},
  },
  bootstrap: {
    'team': {'id': teamId, 'name': 'Tim $role'},
    'features': ?features,
  },
);

Map<String, dynamic> _cap(bool available, {bool? flag}) => {
  'available': available,
  'role_allowed': true,
  'schema_ready': true,
  'flag_enabled': flag,
};

void main() {
  late Directory dir;
  late LocalDatabase local;

  setUpAll(sqfliteFfiInit);
  setUp(() {
    dir = Directory.systemTemp.createTempSync('ulp_wp09a_');
    local = LocalDatabase(
      dbFactory: databaseFactoryFfi,
      dbPath: '${dir.path}${Platform.pathSeparator}u.db',
    );
  });
  tearDown(() async {
    try {
      dir.deleteSync(recursive: true);
    } on FileSystemException {
      // Windows dapat menahan berkas sesaat.
    }
  });

  Future<void> pump(
    WidgetTester tester,
    Widget home, {
    ApiClient? fieldApi,
    Size size = const Size(360, 1600),
  }) async {
    tester.view.devicePixelRatio = 1;
    tester.view.physicalSize = size;
    addTearDown(tester.view.reset);
    final services = AppServices(
      auth: FakePoskoAuth(),
      sessions: MemorySessionStore(),
      workOrdersFor: (_) => throw UnimplementedError(),
      photos: PhotoStore(rootDir: () async => dir),
      camera: FakePhotoCapture(),
      location: FakeLocationService(),
      local: local,
      outboxMedia: OutboxMediaStore(rootDir: () async => dir),
      fieldApi: fieldApi,
    );
    await tester.pumpWidget(
      AppScope(
        services: services,
        child: MaterialApp(theme: AppTheme.light(), home: home),
      ),
    );
    for (var i = 0; i < 8; i++) {
      await tester.runAsync(
        () => Future<void>.delayed(const Duration(milliseconds: 40)),
      );
      await tester.pump(const Duration(milliseconds: 50));
    }
  }

  ApiClient client(http.Response Function(http.Request r) handler) => ApiClient(
    baseUrl: 'https://x.test/api/v1/mobile',
    client: MockClient((r) async => handler(r)),
  );

  group('detail WO: relasi limpahan (B1)', () {
    WorkOrderItem item({
      RelatedWorkOrderFixture? child,
      bool childAccessible = false,
      bool withParent = false,
      bool parentAccessible = false,
    }) => WorkOrderItem.fromDetail(
      LiveWorkOrderDetail.fromJson({
        'id': _woId,
        'code': 'WO-APKUK-20261028-0001',
        'status': withParent ? 'DITUGASKAN' : 'SELESAI_DITERUSKAN',
        'status_label': 'x',
        'work_type': withParent ? 'PEKERJAAN_KHUSUS' : 'PEMASANGAN_APKUK',
        'team_type': withParent ? 'HARSUS' : 'POSKO',
        'target': {'label': 'JP-045', 'latitude': -5.2, 'longitude': 105.4},
        'reports': const [],
        'reschedules': const [],
        'issues': const [],
        'escalations': withParent
            ? const []
            : [
                {
                  'id': _escId,
                  'status': 'DISETUJUI',
                  'target_team_type': 'HARSUS',
                  'target_work_type': 'PEKERJAAN_KHUSUS',
                  'review_note': 'Disetujui',
                  'escalation_kind': 'UTAMA',
                  'child_work_order_id': _childId,
                  'child_work_order': {
                    'id': _childId,
                    'code': 'WO-HARSUS-20261028-0001',
                    'team_type': 'HARSUS',
                    'work_type': 'PEKERJAAN_KHUSUS',
                    'status': 'DITUGASKAN',
                    'status_label': 'Ditugaskan',
                    'accessible': childAccessible,
                  },
                },
              ],
        'parent_work_order': withParent
            ? {
                'id': _woId,
                'code': 'WO-APKUK-20261028-0001',
                'team_type': 'POSKO',
                'work_type': 'PEMASANGAN_APKUK',
                'status': 'SELESAI_DITERUSKAN',
                'status_label': 'Selesai Diteruskan',
                'accessible': parentAccessible,
                'escalation_id': _escId,
                'escalation_kind': 'UTAMA',
              }
            : null,
      }),
    );

    testWidgets('induk: jenis UTAMA, WO tindak lanjut tim lain hanya teks', (
      tester,
    ) async {
      await pump(tester, DetailWoScreen(item: item(), source: null));
      expect(find.text('Limpahan ke HARSUS'), findsOneWidget);
      expect(find.textContaining('Limpahan utama'), findsOneWidget);
      expect(
        find.textContaining('WO tindak lanjut: WO-HARSUS-20261028-0001'),
        findsOneWidget,
      );
      expect(find.byKey(const ValueKey('child_wo_open')), findsNothing);
      expect(find.textContaining('tidak dapat dibuka'), findsOneWidget);
      expect(find.byKey(const ValueKey('forwarded_note')), findsOneWidget);
    });

    testWidgets('induk: tombol buka hanya bila accessible=true', (
      tester,
    ) async {
      await pump(
        tester,
        DetailWoScreen(item: item(childAccessible: true), source: null),
      );
      // Tanpa sumber data tidak ada navigasi; tombol tidak ditawarkan.
      expect(find.byKey(const ValueKey('child_wo_open')), findsNothing);
      expect(
        find.textContaining('WO tindak lanjut: WO-HARSUS-20261028-0001'),
        findsOneWidget,
      );
    });

    testWidgets('anak: "Limpahan dari" dengan WO induk tertutup', (
      tester,
    ) async {
      await pump(
        tester,
        DetailWoScreen(item: item(withParent: true), source: null),
      );
      expect(find.byKey(const ValueKey('parent_wo_card')), findsOneWidget);
      expect(find.text('LIMPAHAN DARI'), findsOneWidget);
      expect(find.textContaining('WO-APKUK-20261028-0001'), findsWidgets);
      expect(find.textContaining('bukan berarti'), findsOneWidget);
      expect(find.byKey(const ValueKey('parent_wo_open')), findsNothing);
    });
  });

  group('INSPEKSI (B3)', () {
    Map<String, dynamic> row() => {
      'id': _visitId,
      'code': 'INS-1',
      'visited_at': '2026-10-28T01:00:00+00:00',
      'has_finding': true,
      'finding_count': 3,
      'client_request_id': 'ins-1',
      'submission_status': 'DITERIMA',
      'findings_by_validation_status': {
        'MENUNGGU_VALIDASI': 1,
        'PERLU_KOREKSI': 1,
        'DISETUJUI': 1,
        'DITOLAK': 0,
      },
      'validation_summary': 'PERLU_KOREKSI',
      'findings_with_follow_up': 0,
    };

    testWidgets('daftar: badge validasi dan detail dengan catatan TL', (
      tester,
    ) async {
      final http_ = client((r) {
        if (r.url.path.endsWith('/inspections')) {
          return _ok([row()], {'page': 1, 'last_page': 1});
        }
        if (r.url.path.endsWith('/inspections/$_visitId')) {
          return _ok({
            ...row(),
            'received_at': '2026-10-28T01:05:00+00:00',
            'section_name': 'REC JABO',
            'findings': [
              {
                'id': 'f-1',
                'finding_code': 'POHON_DEKAT',
                'description': 'Temuan 1',
                'asset_label': null,
                'suggested_team_type': 'ROW',
                'photo_count': 0,
                'validation_status': 'PERLU_KOREKSI',
                'validation_label': 'Perlu koreksi',
                'validation_note': 'Lengkapi foto dari sisi jalan',
                'validated_at': null,
                'has_follow_up_work_order': false,
              },
              {
                'id': 'f-2',
                'finding_code': 'POHON_DEKAT',
                'description': 'Temuan 2',
                'photo_count': 1,
                'validation_status': 'DISETUJUI',
                'validation_label': 'Disetujui',
                'validation_note': null,
                'validated_at': '2026-10-28T03:00:00+00:00',
                'has_follow_up_work_order': true,
              },
            ],
          });
        }
        return http.Response('{}', 404);
      });
      await pump(
        tester,
        InspectionHistoryScreen(
          session: _session(role: 'INSPEKSI'),
          api: InspectionApi(api: http_, token: 'tok'),
        ),
      );
      expect(find.text('INS-1'), findsOneWidget);
      expect(find.text('Diterima server'), findsOneWidget);
      expect(find.byKey(const ValueKey('summary_$_visitId')), findsOneWidget);
      expect(find.text('Perlu koreksi'), findsOneWidget);
      expect(find.textContaining('3 temuan'), findsOneWidget);

      await tester.tap(find.byKey(const ValueKey('visit_$_visitId')));
      for (var i = 0; i < 6; i++) {
        await tester.runAsync(
          () => Future<void>.delayed(const Duration(milliseconds: 40)),
        );
        await tester.pump(const Duration(milliseconds: 50));
      }
      expect(find.text('Detail inspeksi'), findsOneWidget);
      expect(find.textContaining('Catatan TL: Lengkapi foto'), findsOneWidget);
      expect(find.text('Disetujui'), findsOneWidget);
      expect(find.text('Tindak lanjut: sudah punya WO'), findsOneWidget);
      expect(find.text('Tindak lanjut: belum ada WO'), findsOneWidget);
      // Gap: tidak ada kiriman koreksi dari petugas.
      expect(
        find.textContaining('belum dapat mengirim koreksi'),
        findsOneWidget,
      );
      expect(find.textContaining('Kirim koreksi'), findsNothing);
    });

    testWidgets('server lama tanpa field validasi: tidak dikarang', (
      tester,
    ) async {
      final http_ = client(
        (r) => _ok(
          [
            {
              'id': _visitId,
              'code': 'INS-0',
              'visited_at': '2026-10-28T01:00:00+00:00',
              'has_finding': false,
              'finding_count': 0,
            },
          ],
          {'page': 1, 'last_page': 1},
        ),
      );
      await pump(
        tester,
        InspectionHistoryScreen(
          session: _session(role: 'INSPEKSI'),
          api: InspectionApi(api: http_, token: 'tok'),
        ),
      );
      expect(find.textContaining('belum tersedia dari server'), findsOneWidget);
      expect(find.text('Diterima server'), findsNothing);
    });

    testWidgets('kosong dan galat tampil jelas', (tester) async {
      await pump(
        tester,
        InspectionHistoryScreen(
          session: _session(role: 'INSPEKSI'),
          api: InspectionApi(
            api: client((_) => _ok(const [], {'page': 1, 'last_page': 1})),
            token: 'tok',
          ),
        ),
      );
      expect(find.text('Belum ada kunjungan inspeksi.'), findsOneWidget);
    });
  });

  group('layar sempit 320 px', () {
    testWidgets('riwayat dan detail INSPEKSI tidak meluber', (tester) async {
      final long = 'Uraian temuan yang sangat panjang ' * 6;
      final api = client((r) {
        if (r.url.path.endsWith('/inspections/$_visitId')) {
          return _ok({
            'id': _visitId,
            'code': 'INS-20261028-0001-PANJANG-SEKALI',
            'visited_at': '2026-10-28T01:00:00+00:00',
            'has_finding': true,
            'finding_count': 1,
            'validation_summary': 'PERLU_KOREKSI',
            'section_name': 'REC JABO ' * 8,
            'findings': [
              {
                'id': 'f-1',
                'finding_code': 'POHON_DEKAT_JTM_SANGAT_PANJANG',
                'description': long,
                'asset_label': 'Aset ' * 20,
                'suggested_team_type': 'ROW',
                'photo_count': 2,
                'validation_status': 'PERLU_KOREKSI',
                'validation_label': 'Perlu koreksi',
                'validation_note': long,
                'validated_at': null,
                'has_follow_up_work_order': false,
              },
            ],
          });
        }
        return _ok(
          [
            {
              'id': _visitId,
              'code': 'INS-20261028-0001-PANJANG-SEKALI',
              'visited_at': '2026-10-28T01:00:00+00:00',
              'has_finding': true,
              'finding_count': 12,
              'client_request_id': 'ins-1',
              'submission_status': 'DITERIMA',
              'findings_by_validation_status': {
                'MENUNGGU_VALIDASI': 4,
                'PERLU_KOREKSI': 3,
                'DISETUJUI': 3,
                'DITOLAK': 2,
              },
              'validation_summary': 'PERLU_KOREKSI',
              'findings_with_follow_up': 3,
            },
          ],
          {'page': 1, 'last_page': 2},
        );
      });
      await pump(
        tester,
        InspectionHistoryScreen(
          session: _session(role: 'INSPEKSI'),
          api: InspectionApi(api: api, token: 'tok'),
        ),
        size: const Size(320, 900),
      );
      expect(tester.takeException(), isNull);
      await tester.tap(find.byKey(const ValueKey('visit_$_visitId')));
      for (var i = 0; i < 6; i++) {
        await tester.runAsync(
          () => Future<void>.delayed(const Duration(milliseconds: 40)),
        );
        await tester.pump(const Duration(milliseconds: 50));
      }
      expect(find.text('Detail inspeksi'), findsOneWidget);
      expect(tester.takeException(), isNull);
    });
  });

  group('foto server (autentikasi)', () {
    testWidgets('mengambil dengan Bearer ke endpoint media yang sah', (
      tester,
    ) async {
      final requests = <http.Request>[];
      final api = client((r) {
        requests.add(r);
        return http.Response.bytes(
          _png,
          200,
          headers: {'content-type': 'image/png'},
        );
      });
      final photos = ServerPhotoRef.workOrderPhotos(_woId, [
        {'id': _childId, 'type': 'BEFORE', 'url': 'https://evil.test/x'},
        {'id': 'bukan-uuid', 'type': 'AFTER'},
      ]);
      expect(photos, hasLength(1), reason: 'ID rusak dibuang');
      await pump(
        tester,
        Scaffold(
          body: ServerPhotoStrip(photos: photos, token: 'tok'),
        ),
        fieldApi: api,
      );
      expect(requests, hasLength(1));
      expect(
        requests.single.url.toString(),
        'https://x.test/api/v1/mobile/work-orders/$_woId/media/$_childId',
        reason: 'URL dari respons tidak dipakai',
      );
      expect(requests.single.headers['Authorization'], 'Bearer tok');
      expect(find.text('Sebelum'), findsOneWidget);
    });

    testWidgets('404 dan non-gambar tidak menjatuhkan layar', (tester) async {
      final api = client((r) => http.Response('{"message":"x"}', 404));
      await pump(
        tester,
        Scaffold(
          body: ServerPhotoStrip(
            token: 'tok',
            photos: ServerPhotoRef.incidentPhotos(_incidentId, [
              {'id': _childId, 'photo_type': 'BEFORE'},
            ]),
          ),
        ),
        fieldApi: api,
      );
      expect(find.text('Tidak ada'), findsOneWidget);
      expect(tester.takeException(), isNull);
    });

    test('getBytes menolak respons yang bukan gambar', () async {
      final api = client(
        (_) => http.Response(
          '<html>',
          200,
          headers: {'content-type': 'text/html'},
        ),
      );
      expect(
        () => api.getBytes('work-orders/x/media/y', token: 't'),
        throwsA(isA<ApiFormatException>()),
      );
    });
  });

  group('cache offline daftar gangguan', () {
    Map<String, dynamic> row() => {
      'id': _incidentId,
      'code': 'GGI-20261215-0001',
      'penyulang': 'PUGUNG',
      'occurred_at': '2026-12-15T01:00:00+00:00',
      'recovery_status': 'BELUM_PULIH',
      'validation_status': 'MENUNGGU',
      'validation_label': 'Menunggu validasi TL',
      'received_at': '2026-12-15T01:05:00+00:00',
    };
    IncidentApi online() => IncidentApi(
      api: client((_) => _ok([row()], {'available': true, 'page': 1})),
      token: 'tok',
    );
    IncidentApi offline() => IncidentApi(
      api: ApiClient(
        baseUrl: 'https://x.test/api/v1/mobile',
        client: MockClient((_) async => throw http.ClientException('putus')),
      ),
      token: 'tok',
    );

    testWidgets('offline memakai daftar tersimpan dengan waktu unduh', (
      tester,
    ) async {
      final session = _session();
      await pump(tester, IncidentListScreen(session: session, api: online()));
      expect(find.text('GGI-20261215-0001'), findsOneWidget);
      expect(find.textContaining('Offline · daftar tersimpan'), findsNothing);

      await pump(
        tester,
        IncidentListScreen(key: UniqueKey(), session: session, api: offline()),
      );
      expect(find.text('GGI-20261215-0001'), findsOneWidget);
      expect(find.textContaining('Offline · daftar tersimpan'), findsOneWidget);
      expect(find.textContaining('WIB'), findsWidgets);
    });

    testWidgets('tim lain tidak melihat cache akun ini', (tester) async {
      await pump(
        tester,
        IncidentListScreen(
          session: _session(teamId: 'team-a'),
          api: online(),
        ),
      );
      await pump(
        tester,
        IncidentListScreen(
          key: UniqueKey(),
          session: _session(teamId: 'team-b'),
          api: offline(),
        ),
      );
      expect(find.text('GGI-20261215-0001'), findsNothing);
      expect(find.textContaining('offline'), findsWidgets);
    });

    testWidgets('akun lain tidak melihat cache akun ini', (tester) async {
      await pump(
        tester,
        IncidentListScreen(session: _session(), api: online()),
      );
      final other = FieldSession(
        token: 'tok2',
        account: {
          'id': 77,
          'role': 'POSKO',
          'team': {'id': 'team-a', 'name': 'x', 'posko_id': 'p1'},
        },
        bootstrap: const {},
      );
      await pump(
        tester,
        IncidentListScreen(key: UniqueKey(), session: other, api: offline()),
      );
      expect(find.text('GGI-20261215-0001'), findsNothing);
    });
  });

  group('capabilities (B4)', () {
    testWidgets(
      'pelaporan nonaktif: alasan tampil, tombol dimatikan, histori tetap',
      (tester) async {
        final session = _session(
          features: {'incident_reporting': _cap(false, flag: false)},
        );
        await pump(
          tester,
          IncidentListScreen(
            session: session,
            api: IncidentApi(
              api: client(
                (_) => _ok(
                  [
                    {
                      'id': _incidentId,
                      'code': 'GGI-1',
                      'recovery_status': 'PULIH',
                      'validation_status': 'DISETUJUI',
                    },
                  ],
                  {'available': true},
                ),
              ),
              token: 'tok',
            ),
          ),
        );
        expect(find.text('Pelaporan gangguan belum aktif'), findsOneWidget);
        expect(
          find.textContaining('belum diaktifkan di server'),
          findsOneWidget,
        );
        final fab = tester.widget<FloatingActionButton>(
          find.byKey(const ValueKey('incident_create_fab')),
        );
        expect(fab.onPressed, isNull);
        expect(
          find.text('GGI-1'),
          findsOneWidget,
          reason: 'histori tetap terbaca',
        );
      },
    );

    testWidgets('fitur aktif atau tanpa blok features: tombol aktif', (
      tester,
    ) async {
      await pump(
        tester,
        IncidentListScreen(
          session: _session(),
          api: IncidentApi(
            api: client((_) => _ok(const [], {'available': true})),
            token: 'tok',
          ),
        ),
      );
      final fab = tester.widget<FloatingActionButton>(
        find.byKey(const ValueKey('incident_create_fab')),
      );
      expect(fab.onPressed, isNotNull);
      expect(find.byKey(const ValueKey('feature_notice')), findsNothing);
    });
  });
}

/// Penanda tipe agar parameter opsional tes terbaca jelas.
typedef RelatedWorkOrderFixture = Object;
