import 'package:flutter_test/flutter_test.dart';
import 'package:mobile/core/storage/outbox_repository.dart';
import 'package:mobile/features/work_orders/data/wo_request_submitter.dart';
import 'package:mobile/features/work_orders/data/work_order_actions.dart';
import 'package:mobile/features/work_orders/data/work_order_read_api.dart';
import 'package:mobile/features/work_orders/models/wo_request.dart';
import 'package:mobile/features/work_orders/models/work_order.dart';

import '../../support/fake_wo_server.dart';

WorkOrderItem _wo({
  String status = 'DIKERJAKAN',
  String workType = 'PEMASANGAN_APKUK',
  Map<String, dynamic> extra = const {},
}) => WorkOrderItem.fromLive(
  LiveWorkOrder.fromJson({
    ...serverWo(1, status: status, workType: workType),
    ...extra,
  }),
);

OutboxEntry _pending(String kind) => OutboxEntry(
  id: 1,
  clientRequestId: 'k',
  kind: kind,
  path: 'work-orders/x',
  payload: const {},
  formVersion: 1,
  state: OutboxState.queued,
  attempts: 0,
  createdAt: DateTime.utc(2026),
  media: const [],
);

const _shifts = [
  ShiftOption(code: 'A', name: 'Pagi', time: '08:00–16:00 WIB'),
  ShiftOption(code: 'B', name: 'Sore', time: '16:00–00:00 WIB'),
  ShiftOption(code: 'C', name: 'Malam', time: '00:00–08:00 WIB'),
];

void main() {
  group('jendela shift (sama dengan ShiftService)', () {
    test('A, B, dan C (C = tanggal kalender berikutnya)', () {
      // Jam WIB → UTC (−7).
      expect(_shifts[0].endUtc('2026-11-30'), DateTime.utc(2026, 11, 30, 9));
      expect(_shifts[1].endUtc('2026-11-30'), DateTime.utc(2026, 11, 30, 17));
      expect(_shifts[2].endUtc('2026-11-30'), DateTime.utc(2026, 12, 1, 1));
    });
  });

  group('reschedule', () {
    // 30 Nov 2026 10:00 WIB.
    final now = DateTime.utc(2026, 11, 30, 3);
    Map<String, String> check(RescheduleInput input, {WorkOrderItem? item}) =>
        WoRequestRules.reschedule(
          input,
          item: item ?? _wo(),
          reasonCodes: {'CUACA'},
          shifts: _shifts,
          now: now,
        );

    test('lengkap dan jadwal tujuan belum lewat: lolos', () {
      expect(
        check(
          const RescheduleInput(
            reasonCode: 'CUACA',
            note: 'Hujan deras',
            proposedDate: '2026-11-30',
            proposedShift: 'B',
          ),
        ),
        isEmpty,
      );
    });

    test('alasan di luar daftar server, catatan < 5, tanpa shift', () {
      final errors = check(
        const RescheduleInput(
          reasonCode: 'KARANGAN',
          note: ' abc ',
          proposedDate: '2026-11-30',
        ),
      );
      expect(errors.keys, containsAll(['reason_code', 'note']));
      expect(errors['proposed_shift_code'], 'Pilih shift tujuan.');
    });

    test('shift tujuan yang sudah berakhir ditolak seperti server', () {
      final errors = check(
        const RescheduleInput(
          reasonCode: 'CUACA',
          note: 'Hujan deras',
          proposedDate: '2026-11-30',
          proposedShift: 'C', // 1 Des 00.00–08.00: belum lewat
        ),
      );
      expect(errors, isEmpty);
      final past = check(
        const RescheduleInput(
          reasonCode: 'CUACA',
          note: 'Hujan deras',
          proposedDate: '2026-11-29',
          proposedShift: 'C', // 30 Nov 00.00–08.00: sudah lewat
        ),
      );
      expect(past['proposed_work_date'], 'Jadwal tujuan sudah lewat.');
    });

    test('WO tanpa shift: tanggal tidak boleh sebelum hari ini', () {
      final noShift = _wo(extra: {'shift_code': null});
      expect(
        check(
          const RescheduleInput(
            reasonCode: 'CUACA',
            note: 'Hujan deras',
            proposedDate: '2026-11-29',
          ),
          item: noShift,
        )['proposed_work_date'],
        'Tanggal tujuan tidak boleh sebelum hari ini.',
      );
    });
  });

  group('limpahan', () {
    Map<String, String> check(EscalationInput input, {WorkOrderItem? item}) =>
        WoRequestRules.escalation(
          input,
          item: item ?? _wo(),
          reasonCodes: {'BUTUH_ALAT_BERAT'},
        );

    test('tim tujuan hanya HARSUS/ROW dan bukan tim sendiri', () {
      expect(escalationTargets('POSKO').keys, ['HARSUS', 'ROW']);
      expect(escalationTargets('HARSUS').keys, ['ROW']);
      expect(escalationTargets('ROW').keys, ['HARSUS']);
    });

    test('jenis pekerjaan harus sesuai tim tujuan', () {
      final errors = check(
        const EscalationInput(
          targetTeam: 'HARSUS',
          targetWorkType: 'RABAS',
          reasonCode: 'BUTUH_ALAT_BERAT',
          note: 'Perlu crane',
        ),
      );
      expect(errors.keys, ['target_work_type']);
      expect(
        check(
          const EscalationInput(
            targetTeam: 'ROW',
            targetWorkType: 'PANGKAS',
            reasonCode: 'BUTUH_ALAT_BERAT',
            note: 'Perlu crane',
          ),
        ),
        isEmpty,
      );
    });

    test('alasan wajib dari daftar, catatan minimal 5', () {
      final errors = check(
        const EscalationInput(
          targetTeam: 'ROW',
          targetWorkType: 'TEBANG',
          reasonCode: null,
          note: 'ok',
        ),
      );
      expect(errors.keys, containsAll(['reason_code', 'note']));
    });
  });

  test('kendala: jenis dari issue_types, uraian minimal 10', () {
    final errors = WoRequestRules.issue(
      const IssueInput(issueType: 'LAIN', description: 'pendek'),
      issueTypes: {'KENDALA_LAPANGAN'},
    );
    expect(errors['issue_type'], 'Pilih jenis kendala.');
    expect(errors['description'], 'Uraikan kendala (minimal 10 karakter).');
  });

  group('WoActions: pengajuan', () {
    test('DIKERJAKAN: reschedule, limpahan, kendala tersedia', () {
      final a = WoActions.of(_wo(), const WoPendingWork());
      expect(a.canReschedule && a.canEscalate && a.canReportIssue, isTrue);
    });

    test('P0 boleh dilimpahkan ke HARSUS atau ROW', () {
      final a = WoActions.of(_wo(workType: 'P0'), const WoPendingWork());
      expect(a.canEscalate, isTrue);
      expect(a.escalationBlocked, isNull);
      expect(a.canReschedule, isTrue);
      expect(escalationTargets('POSKO').keys, ['HARSUS', 'ROW']);
    });

    test(
      'limpahan menunggu ACC (server atau HP): tidak boleh limpahan lagi',
      () {
        final serverPending = _wo().copyWith(
          requestRows: {
            'escalations': [
              {'id': 'e1', 'status': 'MENUNGGU_ACC'},
            ],
          },
        );
        expect(
          WoActions.of(serverPending, const WoPendingWork()).escalationBlocked,
          contains('menunggu ACC'),
        );
        expect(
          WoActions.of(
            _wo(),
            WoPendingWork(entries: [_pending(woEscalationKind)]),
          ).canEscalate,
          isFalse,
        );
      },
    );

    test('reschedule di antrean: aksi lain ditahan, kendala tetap boleh', () {
      final a = WoActions.of(
        _wo(),
        WoPendingWork(entries: [_pending(woRescheduleKind)]),
      );
      expect(a.canReport || a.canReschedule || a.canEscalate, isFalse);
      expect(a.canReportIssue, isTrue);
      expect(a.notice, contains('Pengajuan reschedule WO ini tersimpan di HP'));
    });

    test('RESCHEDULE_DIAJUKAN di server: hanya kendala', () {
      final a = WoActions.of(
        _wo(status: 'RESCHEDULE_DIAJUKAN'),
        const WoPendingWork(),
      );
      expect(a.canReschedule || a.canEscalate || a.canReport, isFalse);
      expect(a.canReportIssue, isTrue);
    });
  });

  test('keputusan Admin dibaca dari status server dengan label master', () {
    final requests = WoRequest.fromDetail(
      {
        'reschedules': [
          {
            'id': 'r1',
            'status': 'DITOLAK',
            'reason_code': 'CUACA',
            'proposed_work_date': '2026-12-01',
            'proposed_shift_code': 'A',
            'review_note': 'Kerjakan hari ini',
          },
        ],
        'escalations': [
          {
            'id': 'e1',
            'status': 'DISETUJUI',
            'target_team_type': 'ROW',
            'target_work_type': 'PANGKAS',
          },
        ],
        'issues': [
          {'id': 'i1', 'issue_type': 'KENDALA_LAPANGAN', 'status': 'TERBUKA'},
          {
            'id': 'i2',
            'issue_type': 'KODE_BARU',
            'status': 'SELESAI',
            'resolution_note': 'Data dikoreksi',
          },
        ],
      },
      labels: const WoLabels(
        rescheduleReasons: {'CUACA': 'Cuaca buruk'},
        issueTypes: {'KENDALA_LAPANGAN': 'Kendala lapangan'},
      ),
    );
    expect(requests.map((r) => r.decisionLabel), [
      'Ditolak',
      'Disetujui',
      'Ditindaklanjuti',
      'Menunggu tindak lanjut',
    ]);
    expect(requests[0].title, 'Reschedule: Cuaca buruk');
    expect(requests[0].adminNote, 'Kerjakan hari ini');
    expect(requests[1].title, 'Limpahan ke ROW');
    expect(requests[1].detail, 'Pangkas');
    // Kode yang tidak ada di master tampil apa adanya, tidak dikarang.
    expect(requests[2].title, 'Kendala: KODE_BARU');
  });
}
