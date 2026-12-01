import 'dart:convert';
import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:mobile/core/api/api_client.dart';
import 'package:mobile/core/storage/local_database.dart';
import 'package:mobile/features/posko/data/p0_source.dart';
import 'package:mobile/features/posko/data/posko_ops_source.dart';
import 'package:mobile/features/work_orders/data/work_order_read_api.dart';
import 'package:mobile/features/work_orders/models/work_order.dart';
import 'package:mobile/shared/widgets/wo_status_chip.dart';
import 'package:sqflite_common_ffi/sqflite_ffi.dart';

const _base = 'http://127.0.0.1:8000/api/v1/mobile';
const _token = 'fake-token-never-used-on-network';

String _woId(int n) =>
    '01a1960d-ed3d-7000-8000-${n.toString().padLeft(12, '0')}';

/// Baris `GET /p0` (P0Controller::index). DATA CONTOH khusus tes.
Map<String, dynamic> _row(
  int n, {
  String stage = 'AKTIF',
  String status = 'DITUGASKAN',
  String? woId,
  String date = '2026-10-24',
  String shift = 'A',
  String source = 'PASILA_FINDING',
}) => {
  'id': 'p0-$n',
  'code': 'P0-20261024-A-PUGUNG-0$n',
  'pasila_session': {
    'id': '01a1960e-5050-4000-8000-000000000001',
    'code': 'PSL-20261024-A-PUGUNG',
  },
  'stage': stage,
  'source_type': source,
  'section': 'LBSM GUNUNG MAS',
  'penyulang': 'REOG',
  'description': 'Isolator retak',
  'work_order': {
    'id': woId ?? _woId(n),
    'code': 'WO-P0-20261024-000$n',
    'status': status,
    'work_date': date,
    'shift_code': shift,
  },
};

void main() {
  group('ApiP0Source', () {
    late Directory root;
    late LocalDatabase local;
    var online = true;
    var forbidden = false;
    final requests = <Uri>[];
    var rows = <Map<String, dynamic>>[];
    var meta = <String, dynamic>{'page': 1, 'last_page': 1};

    setUpAll(sqfliteFfiInit);
    setUp(() {
      root = Directory.systemTemp.createTempSync('ulp_p0_source_');
      local = LocalDatabase(
        dbFactory: databaseFactoryFfi,
        dbPath: '${root.path}${Platform.pathSeparator}p0.db',
      );
      online = true;
      forbidden = false;
      requests.clear();
      rows = [_row(1)];
      meta = {'page': 1, 'last_page': 1};
    });
    tearDown(() async {
      await local.close();
      root.deleteSync(recursive: true);
    });

    ApiP0Source source({String owner = 'posko_jabung@1'}) => ApiP0Source(
      _token,
      api: ApiClient(
        baseUrl: _base,
        client: MockClient((request) async {
          requests.add(request.url);
          if (!online) throw http.ClientException('jaringan putus');
          if (forbidden) {
            return http.Response(
              jsonEncode({
                'message': 'Hanya akun tim POSKO yang dapat melihat P0.',
              }),
              403,
              headers: {'content-type': 'application/json'},
            );
          }
          return http.Response(
            jsonEncode({'data': rows, 'meta': meta}),
            200,
            headers: {'content-type': 'application/json'},
          );
        }),
      ),
      local: local,
      ownerKey: owner,
      clock: () => DateTime.utc(2026, 10, 24, 2, 30),
    );

    test(
      'parsing: kode, WO, sesi PASILA, sumber; baris rusak dibuang',
      () async {
        rows = [
          _row(1, source: 'INSPECTION_FINDING'),
          _row(2, woId: 'bukan-uuid'),
          {..._row(3), 'code': ''},
          {..._row(4), 'work_order': null},
        ];
        final page = await source().page();
        expect(requests.single.path, endsWith('/p0'));
        expect(requests.single.queryParameters['page'], '1');
        expect(page.items, hasLength(1));
        expect(page.skipped, 3);
        final p0 = page.items.single;
        expect(p0.code, 'P0-20261024-A-PUGUNG-01');
        expect(p0.workOrderId, _woId(1));
        expect(p0.workOrderCode, 'WO-P0-20261024-0001');
        expect(p0.sessionCode, 'PSL-20261024-A-PUGUNG');
        expect(p0.sourceLabel, 'Temuan inspeksi tervalidasi');
        expect(p0.stageLabel, 'Aktif (dikerjakan POSKO)');
      },
    );

    test('pagination mengikuti meta server', () async {
      meta = {'page': 2, 'last_page': 3};
      final page = await source().page(page: 2);
      expect(requests.single.queryParameters['page'], '2');
      expect(page.page, 2);
      expect(page.lastPage, 3);
      expect(page.hasMore, isTrue);
    });

    test(
      'offline: halaman 1 dari cache akun yang sama, dengan cachedAt',
      () async {
        await source().page();
        online = false;
        final cached = await source().page();
        expect(cached.cachedAt, DateTime.utc(2026, 10, 24, 2, 30));
        expect(cached.items.single.code, 'P0-20261024-A-PUGUNG-01');
        expect(cached.hasMore, isFalse);

        // Akun lain tidak memakai cache akun sebelumnya.
        await expectLater(
          source(owner: 'posko_lain@2').page(),
          throwsA(
            isA<WorkOrderReadError>().having((e) => e.offline, 'offline', true),
          ),
        );
        // Halaman berikutnya tidak pernah dari cache.
        await expectLater(
          source().page(page: 2),
          throwsA(isA<WorkOrderReadError>()),
        );
      },
    );

    test('403 akun non-POSKO: pesan server, bukan sesi berakhir', () async {
      forbidden = true;
      await expectLater(
        source().page(),
        throwsA(
          isA<WorkOrderReadError>()
              .having(
                (e) => e.message,
                'message',
                'Hanya akun tim POSKO yang dapat melihat P0.',
              )
              .having((e) => e.sessionInvalid, 'sessionInvalid', false),
        ),
      );
    });
  });

  group('P0ShiftCount', () {
    P0Summary p0(int n, String stage, String status, {String shift = 'A'}) =>
        P0Summary.fromJson(_row(n, stage: stage, status: status, shift: shift));

    test(
      'hanya shift berjalan; selesai = SELESAI (sudah diverifikasi Admin)',
      () {
        final count = P0ShiftCount.of(
          [
            p0(1, 'AKTIF', 'DIKERJAKAN'),
            p0(2, 'MENUNGGU_VERIFIKASI', 'MENUNGGU_VERIFIKASI'),
            p0(3, 'SELESAI', 'SELESAI'),
            p0(4, 'TIDAK_DILANJUTKAN', 'DIBATALKAN'),
            p0(5, 'AKTIF', 'DITUGASKAN', shift: 'B'),
          ],
          operationalDate: '2026-10-24',
          shiftCode: 'A',
        );
        expect(count.total, 3);
        expect(count.active, 1);
        expect(count.awaitingVerification, 1);
        expect(count.done, 1);
      },
    );

    test('shift tidak diketahui: kosong, bukan angka karangan', () {
      final count = P0ShiftCount.of(
        [p0(1, 'AKTIF', 'DITUGASKAN')],
        operationalDate: null,
        shiftCode: null,
      );
      expect(count.total, 0);
    });
  });

  test('P0Filter mengelompokkan sesuai tahap server', () {
    P0Summary p0(String stage) => P0Summary.fromJson(_row(1, stage: stage));
    expect(P0Filter.active.matches(p0('AKTIF')), isTrue);
    expect(P0Filter.active.matches(p0('MENUNGGU_VERIFIKASI')), isFalse);
    expect(P0Filter.verification.matches(p0('MENUNGGU_VERIFIKASI')), isTrue);
    expect(P0Filter.done.matches(p0('SELESAI')), isTrue);
    expect(P0Filter.done.matches(p0('TIDAK_DILANJUTKAN')), isTrue);
    expect(P0Filter.all.matches(p0('AKTIF')), isTrue);
  });

  test('workOrderFromP0: WO P0 POSKO awal dari data server', () {
    final item = workOrderFromP0(
      P0Summary.fromJson(_row(1, status: 'DIKERJAKAN')),
    );
    expect(item.id, _woId(1));
    expect(item.code, 'WO-P0-20261024-0001');
    expect(item.status, WoStatus.dikerjakan);
    expect(item.isP0, isTrue);
    expect(item.teamType, 'POSKO');
    expect(item.section, 'LBSM GUNUNG MAS');
    expect(item.p0SessionCode, 'PSL-20261024-A-PUGUNG');
    // Jenis laporan menunggu detail server: tidak ada aksi lapor dari stub.
    expect(item.reportTypes, isEmpty);
  });

  group('WoVerification.latest', () {
    test('laporan terbaru yang perlu verifikasi, dengan catatan Admin', () {
      final v = WoVerification.latest([
        {
          'report_type': 'PEKERJAAN_SELESAI',
          'verification_status': 'DITOLAK',
          'verification_note': 'Foto buram',
          'occurred_at': '2026-10-24T03:00:00+00:00',
          'personnel': ['Budi'],
        },
        {
          'report_type': 'PEKERJAAN_SELESAI',
          'verification_status': 'DISETUJUI',
          'verification_note': '  ',
          'occurred_at': '2026-10-24T05:00:00+00:00',
          'personnel': ['Budi', 'Sari'],
        },
      ])!;
      expect(v.approved, isTrue);
      expect(v.label, 'Diterima Admin');
      expect(v.note, isNull);
      expect(v.personnel, ['Budi', 'Sari']);
    });

    test('laporan TIDAK_PERLU diverifikasi dilewati; tanpa laporan = null', () {
      expect(
        WoVerification.latest([
          {
            'report_type': 'PEMASANGAN_SELESAI',
            'verification_status': 'TIDAK_PERLU',
            'occurred_at': '2026-10-24T05:00:00+00:00',
          },
        ]),
        isNull,
      );
      expect(WoVerification.latest(const []), isNull);
    });
  });
}
