import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:mobile/core/location/geo_point.dart';
import 'package:mobile/core/media/photo_group.dart';
import 'package:mobile/core/media/photo_store.dart';
import 'package:mobile/core/storage/local_database.dart';
import 'package:mobile/core/storage/outbox_repository.dart';
import 'package:mobile/features/pasila/data/pasila_api.dart';
import 'package:mobile/features/pasila/data/pasila_submitter.dart';
import 'package:mobile/features/work_orders/data/work_order_read_api.dart';
import 'package:sqflite_common_ffi/sqflite_ffi.dart';

import '../../support/fake_pasila_server.dart';
import '../../support/fake_posko_auth.dart';

final _now = DateTime.utc(2026, 11, 30, 3); // 10:00 WIB

FakePasilaServer _server() =>
    FakePasilaServer(token: fakeSession().token, now: _now);

PasilaSessionDetail _detail(FakePasilaServer server) =>
    PasilaSessionDetail.fromJson({
      ...server.summary(),
      'sections': [
        {'section': 'LBSM GUNUNG MAS', 'penyulang': 'REOG'},
        {'section': 'REC JABO', 'penyulang': 'JAIPONG'},
      ],
      'finding_codes': [
        {'code': 'POHON_DEKAT_JTM', 'label': 'Pohon dekat JTM'},
      ],
      'findings': server.findings,
      'nil_report': server.nil,
    });

ActualLocation _gps([double lat = -5.2, double lng = 105.7]) =>
    ActualLocation(point: GeoPoint(lat, lng), accuracyM: 6, capturedAt: _now);

StoredPhoto _photo(int i) => StoredPhoto(
  id: 'p$i',
  path: 'p$i.jpg',
  group: PhotoGroup.finding,
  sizeBytes: 1000,
  capturedAt: _now,
);

OutboxEntry _pending(String kind) => OutboxEntry(
  id: 1,
  clientRequestId: 'k',
  kind: kind,
  path: 'pasila/x',
  payload: const {},
  formVersion: 1,
  state: OutboxState.queued,
  attempts: 0,
  createdAt: _now,
  media: const [],
);

void main() {
  group('parsing GET /pasila/{id}', () {
    test('Section, kode, temuan, nihil, penutupan + flags', () {
      final server = _server()
        ..nil = {
          'id': 'n1',
          'status': 'DIGANTIKAN_TEMUAN',
          'note': 'Rute REOG',
          'occurred_at': _now.toIso8601String(),
          'personnel': [
            {'id': 'p', 'name': 'Budi'},
          ],
        }
        ..findings.add({
          'id': 'f1',
          'sequence': 1,
          'finding_code': 'POHON_DEKAT_JTM',
          'description': 'Bambu',
          'section': 'REC JABO',
          'latitude': -5.2,
          'longitude': 105.7,
          'occurred_at': _now.toIso8601String(),
          'received_at': '2026-11-30T02:00:09Z',
          'photo_count': 2,
          'personnel': [
            {'id': 'p', 'name': 'Budi'},
          ],
        })
        ..status = 'DITUTUP'
        ..closure = {
          'outcome': 'NIHIL',
          'occurred_at': _now.toIso8601String(),
          'received_at': '2026-11-30T02:00:01Z',
        };
      final d = _detail(server);
      expect(d.session.isClosed, isTrue);
      expect(d.session.section!.label, 'LBSM GUNUNG MAS · REOG');
      expect(d.session.patrolStatus, PatrolStatus.adaTemuan);
      expect(d.sections.map((s) => s.section), ['LBSM GUNUNG MAS', 'REC JABO']);
      expect(d.findingCodes['POHON_DEKAT_JTM'], 'Pohon dekat JTM');
      expect(d.findings.single.photoCount, 2);
      expect(d.nilReport!.isActive, isFalse);
      expect(d.session.closure!.flags, [
        'TEMUAN_SETELAH_DITUTUP',
        'NIHIL_TERBANTAH',
      ]);
    });

    test('daftar temuan kosong BUKAN nihil', () {
      final d = _detail(_server());
      expect(d.findings, isEmpty);
      expect(d.nilReport, isNull);
      expect(d.session.patrolStatus, PatrolStatus.belumAdaLaporan);
      expect(d.session.patrolStatus, isNot(PatrolStatus.nihil));
    });
  });

  group('aturan temuan (sama dengan server)', () {
    FindingInput valid({
      String? code = 'POHON_DEKAT_JTM',
      String description = 'Dahan bambu',
      String? section,
      ActualLocation? location,
      List<StoredPhoto>? photos,
      List<String> people = const ['p1'],
      DateTime? at,
    }) => FindingInput(
      findingCode: code,
      description: description,
      section: section,
      location: location ?? _gps(),
      photos: photos ?? [_photo(1)],
      personnelIds: people,
      occurredAt: at ?? _now,
    );

    test('lengkap: lolos', () {
      expect(
        PasilaRules.finding(valid(), detail: _detail(_server()), now: _now),
        isEmpty,
      );
    });

    test('kode, uraian, foto, GPS 0,0, petugas', () {
      final errors = PasilaRules.finding(
        valid(
          code: 'KARANGAN',
          description: 'abc',
          photos: const [],
          location: _gps(0, 0),
          people: const [],
        ),
        detail: _detail(_server()),
        now: _now,
      );
      expect(
        errors.keys,
        containsAll([
          'finding_code',
          'description',
          'photos',
          'latitude',
          'personnel_ids',
        ]),
      );
      expect(errors['latitude'], contains('0,0'));
    });

    test('maksimal 10 foto', () {
      final errors = PasilaRules.finding(
        valid(photos: [for (var i = 0; i < 11; i++) _photo(i)]),
        detail: _detail(_server()),
        now: _now,
      );
      expect(errors['photos'], contains('Maksimal 10'));
    });

    test('waktu harus di dalam shift sesi dan tidak di masa depan', () {
      final detail = _detail(_server());
      expect(
        PasilaRules.finding(
          valid(at: _now.subtract(const Duration(hours: 2))),
          detail: detail,
          now: _now,
        )['occurred_at'],
        contains('di dalam Shift A'),
      );
      expect(
        PasilaRules.finding(
          valid(at: _now.add(const Duration(minutes: 30))),
          detail: detail,
          now: _now,
        )['occurred_at'],
        'Waktu kejadian tidak boleh di masa depan.',
      );
    });

    test('Section: wajib bila sesi belum punya; harus milik Posko', () {
      final noSection = _server()..section = null;
      expect(
        PasilaRules.finding(
          valid(),
          detail: _detail(noSection),
          now: _now,
        )['section'],
        contains('Pilih Section'),
      );
      expect(
        PasilaRules.finding(
          valid(section: 'SECTION LAIN'),
          detail: _detail(_server()),
          now: _now,
        )['section'],
        'Pilih Section dari daftar milik Posko ini.',
      );
    });
  });

  test('nihil: pernyataan eksplisit dan catatan ≥10 wajib', () {
    final errors = PasilaRules.nil(
      NilInput(
        note: 'aman',
        location: _gps(),
        personnelIds: const ['p1'],
        occurredAt: _now,
        confirmed: false,
      ),
      detail: _detail(_server()),
      now: _now,
    );
    expect(errors.keys, containsAll(['confirmed', 'note']));
  });

  test('tutup: boleh setelah shift berakhir, tidak sebelum mulai', () {
    final server = _server();
    final detail = _detail(server);
    CloseInput at(DateTime t) =>
        CloseInput(personnelIds: const ['p1'], occurredAt: t);
    final later = server.endsAt.add(const Duration(hours: 1));
    expect(PasilaRules.close(at(later), detail: detail, now: later), isEmpty);
    expect(
      PasilaRules.close(
        at(server.startsAt.subtract(const Duration(minutes: 1))),
        detail: detail,
        now: _now,
      )['occurred_at'],
      'Waktu penutupan tidak boleh sebelum shift sesi dimulai.',
    );
  });

  group('PasilaActions', () {
    test('sesi kosong: nihil boleh, tutup ditahan sampai ada laporan', () {
      final a = PasilaActions.of(_detail(_server()), const PasilaPending());
      expect(a.canReportNil, isTrue);
      expect(a.canClose, isFalse);
      expect(
        a.closeBlocked,
        contains('minimal satu temuan atau laporan nihil'),
      );
    });

    test('temuan di HP: nihil ditahan, tutup boleh (antre setelahnya)', () {
      final a = PasilaActions.of(
        _detail(_server()),
        PasilaPending(entries: [_pending(pasilaFindingKind)]),
      );
      expect(a.canReportNil, isFalse);
      expect(a.nilBlocked, contains('sudah memiliki temuan'));
      expect(a.canClose, isTrue);
    });

    test('nihil di server: nihil kedua ditahan, tutup boleh', () {
      final server = _server()
        ..nil = {'id': 'n', 'status': 'AKTIF', 'note': 'Rute REOG'};
      final a = PasilaActions.of(_detail(server), const PasilaPending());
      expect(a.nilBlocked, 'Sesi ini sudah memiliki laporan nihil.');
      expect(a.canClose, isTrue);
    });

    test('penutupan di HP / sesi ditutup: temuan tetap boleh (terlambat)', () {
      final queued = PasilaActions.of(
        _detail(_server()),
        PasilaPending(
          entries: [_pending(pasilaFindingKind), _pending(pasilaCloseKind)],
        ),
      );
      expect(queued.canClose, isFalse);
      expect(queued.canAddFinding, isTrue);
      expect(queued.lateFinding, isTrue);
    });
  });

  group('SQLite', () {
    late Directory dir;
    late LocalDatabase local;
    setUpAll(sqfliteFfiInit);
    setUp(() {
      dir = Directory.systemTemp.createTempSync('ulp_pasila_');
      local = LocalDatabase(
        dbFactory: databaseFactoryFfi,
        dbPath: '${dir.path}${Platform.pathSeparator}p.db',
      );
    });
    tearDown(() async {
      await local.close();
      try {
        dir.deleteSync(recursive: true);
      } on FileSystemException {
        // Windows bisa masih memegang file sesaat.
      }
    });

    test(
      'ACK menyimpan warnings; pending membaca dan memisahkan grup',
      () async {
        final outbox = OutboxRepository(local, 'account:1');
        final id = await outbox.enqueue(
          NewSubmission(
            kind: pasilaCloseKind,
            path: 'pasila/s/close',
            payload: const {},
            formVersion: 1,
            groupKey: pasilaGroupKey('s'),
          ),
        );
        await outbox.markAcknowledged(
          id,
          responseMeta: {
            'warnings': {'APKUK_BELUM_SELESAI': '1 WO APKUK belum selesai.'},
          },
        );
        final acked = await outbox.acknowledgedInGroup(pasilaGroupKey('s'));
        expect(acked.single.responseMeta['warnings'], {
          'APKUK_BELUM_SELESAI': '1 WO APKUK belum selesai.',
        });
        expect(
          await outbox.acknowledgedInGroup(pasilaGroupKey('lain')),
          isEmpty,
        );
      },
    );

    test('ApiPasilaSource: cache offline per akun, 404 pesan server', () async {
      final server = _server();
      ApiPasilaSource source(String owner) => ApiPasilaSource(
        server.token,
        api: server.api(),
        local: local,
        ownerKey: owner,
        clock: () => _now,
      );
      await source('account:1').sessions();
      await source('account:1').detail(FakePasilaServer.sessionId);

      server.online = false;
      final page = await source('account:1').sessions();
      expect(page.cachedAt, _now);
      expect(page.sessions.single.id, FakePasilaServer.sessionId);
      final detail = await source('account:1')
          .detail(FakePasilaServer.sessionId);
      expect(detail.cachedAt, _now);
      // Akun lain tidak membaca cache akun ini.
      await expectLater(
        source('account:2').sessions(),
        throwsA(isA<WorkOrderReadError>()),
      );

      server.online = true;
      await expectLater(
        source('account:1').detail(FakePasilaServer.otherPoskoSession),
        throwsA(
          isA<WorkOrderReadError>().having(
            (e) => e.message,
            'message',
            'Sesi PASILA tidak ditemukan untuk Posko tim ini.',
          ),
        ),
      );
    });
  });
}
