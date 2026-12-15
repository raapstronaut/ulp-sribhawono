import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:mobile/core/storage/local_database.dart';
import 'package:mobile/core/storage/outbox_repository.dart';
import 'package:mobile/features/work_orders/data/wo_request_submitter.dart';
import 'package:mobile/features/work_orders/models/wo_request.dart';
import 'package:sqflite_common_ffi/sqflite_ffi.dart';

import '../../support/fake_work_orders.dart';

void main() {
  group('reschedule langsung efektif (WP-02)', () {
    Map<String, dynamic> detail(String status) => {
      'reschedules': [
        {
          'id': 'r1',
          'status': status,
          'reason_code': 'CUACA',
          'proposed_work_date': '2026-12-16',
          'proposed_shift_code': 'B',
          'review_note': null,
        },
      ],
    };

    test('EFEKTIF tampil "Berlaku langsung", bukan menunggu ACC', () {
      final request = WoRequest.fromDetail(detail('EFEKTIF')).single;
      expect(request.decision, WoRequestDecision.effective);
      expect(request.decisionLabel, 'Berlaku langsung');
      expect(request.detail, contains('Shift B'));
    });

    test('status legacy tetap terbaca apa adanya', () {
      expect(
        WoRequest.fromDetail(detail('MENUNGGU_ACC')).single.decisionLabel,
        'Menunggu ACC',
      );
      expect(
        WoRequest.fromDetail(detail('DITOLAK')).single.decision,
        WoRequestDecision.rejected,
      );
      expect(
        WoRequest.fromDetail(detail('DISETUJUI')).single.decision,
        WoRequestDecision.approved,
      );
    });

    test('status yang belum dikenal tidak dianggap efektif', () {
      final request = WoRequest.fromDetail(detail('STATUS_BARU')).single;
      expect(request.decision, WoRequestDecision.unknown);
      expect(request.decisionLabel, 'STATUS_BARU');
    });
  });

  group('jenis limpahan UTAMA/INDEPENDEN (WP-03)', () {
    late Directory dir;
    late LocalDatabase local;

    setUpAll(sqfliteFfiInit);
    setUp(() {
      dir = Directory.systemTemp.createTempSync('ulp_esc_');
      local = LocalDatabase(
        dbFactory: databaseFactoryFfi,
        dbPath: '${dir.path}${Platform.pathSeparator}e.db',
      );
    });
    tearDown(() async {
      await local.close();
      try {
        dir.deleteSync(recursive: true);
      } on FileSystemException {
        // Windows bisa masih memegang berkas sesaat.
      }
    });

    Future<Map<String, dynamic>> submit(String? kind) async {
      final id = await WoRequestSubmitter(local).escalation(
        ownerKey: 'account:1',
        item: sampleActive.first,
        input: EscalationInput(
          targetTeam: 'ROW',
          targetWorkType: 'RABAS',
          reasonCode: 'VEGETASI_PERLU_ROW',
          note: 'Pohon dekat JTM',
          kind: kind,
        ),
      );
      return (await OutboxRepository(local, 'account:1').get(id))!.payload;
    }

    test(
      'tanpa pilihan: escalation_kind tidak dikirim (aman flag mati)',
      () async {
        expect((await submit(null)).containsKey('escalation_kind'), isFalse);
      },
    );

    test('kategori dikirim persis sesuai pilihan petugas', () async {
      expect((await submit('UTAMA'))['escalation_kind'], 'UTAMA');
      expect((await submit('INDEPENDEN'))['escalation_kind'], 'INDEPENDEN');
    });

    test('kategori selain UTAMA/INDEPENDEN ditolak validasi lokal', () {
      final errors = WoRequestRules.escalation(
        const EscalationInput(
          targetTeam: 'ROW',
          targetWorkType: 'RABAS',
          reasonCode: 'VEGETASI_PERLU_ROW',
          note: 'Pohon dekat JTM',
          kind: 'LAINNYA',
        ),
        item: sampleActive.first.copyWith(),
        reasonCodes: {'VEGETASI_PERLU_ROW'},
      );
      expect(errors.keys, contains('escalation_kind'));
    });
  });
}
