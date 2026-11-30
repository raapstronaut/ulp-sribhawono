import 'dart:async';

import 'package:mobile/features/posko/data/posko_ops_source.dart';
import 'package:mobile/features/work_orders/data/work_order_read_api.dart';

/// DATA CONTOH khusus tes (bentuk respons `GET /pasila` dan `GET /p0`),
/// bukan data operasional.
PasilaSessionSummary samplePasila({
  bool isCurrent = true,
  String status = 'DIBUKA',
  String patrolStatus = 'BELUM_ADA_LAPORAN',
  int findingCount = 0,
  String date = '2026-10-24',
  String shift = 'A',
  Map<String, dynamic>? section = const {
    'section': 'REC JABO',
    'penyulang': 'JAIPONG',
  },
  String? closureOutcome,
}) => PasilaSessionSummary.fromJson({
  'id': '01a1960e-5050-4000-8000-000000000001',
  'code': 'PSL-20261024-$shift-JABUNG',
  'operational_date': date,
  'shift_code': shift,
  'is_current': isCurrent,
  'status': status,
  'section_status': section == null
      ? 'MENUNGGU_PENENTUAN'
      : 'REKOMENDASI_SISTEM',
  'section': section,
  'patrol_status': patrolStatus,
  'finding_count': findingCount,
  'closure': closureOutcome == null ? null : {'outcome': closureOutcome},
});

P0Summary sampleP0({
  String stage = 'AKTIF',
  String woStatus = 'DITUGASKAN',
  String date = '2026-10-24',
  String shift = 'A',
  int n = 1,
}) => P0Summary.fromJson({
  'id': 'p0-$n',
  'code': 'P0-20261024-$shift-JABUNG-0$n',
  'pasila_session': {
    'id': '01a1960e-5050-4000-8000-000000000001',
    'code': 'PSL-20261024-$shift-JABUNG',
  },
  'section': 'REC JABO',
  'penyulang': 'JAIPONG',
  'description': 'Perbaikan jaringan',
  'stage': stage,
  'work_order': {
    'id': '01a1960e-5397-4000-8000-00000000000$n',
    'code': 'WO-P0-20261024-000$n',
    'status': woStatus,
    'work_date': date,
    'shift_code': shift,
  },
});

class FakePoskoOps implements PoskoOpsSource {
  FakePoskoOps({
    List<PasilaSessionSummary>? sessions,
    List<P0Summary>? p0,
    this.pasilaError,
    this.p0Error,
  }) : sessions = sessions ?? [samplePasila()],
       p0 = p0 ?? const [];

  final List<PasilaSessionSummary> sessions;
  final List<P0Summary> p0;
  final WorkOrderReadError? pasilaError;
  final WorkOrderReadError? p0Error;

  /// Bila diisi, permintaan PASILA menunggu sampai di-complete.
  Completer<void>? hold;
  int calls = 0;

  @override
  Future<List<PasilaSessionSummary>> pasilaSessions() async {
    calls++;
    await hold?.future;
    if (pasilaError != null) throw pasilaError!;
    return sessions;
  }

  @override
  Future<List<P0Summary>> p0Items() async {
    if (p0Error != null) throw p0Error!;
    return p0;
  }
}
