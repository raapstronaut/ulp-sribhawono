/// JSON berbentuk respons `GET /work-feed` dan `GET /work-orders/{id}`
/// (WorkOrderController::summary / detail). DATA CONTOH khusus tes.
library;

const testPoskoId = '01a1960d-eb40-7000-8000-000000000001';
const otherPoskoId = '01a1960d-eb40-7000-8000-000000000999';

String woId(int n) =>
    '01a1960d-ed3d-7000-8000-${n.toString().padLeft(12, '0')}';

Map<String, dynamic> woJson(
  int n, {
  String status = 'DITUGASKAN',
  String teamType = 'POSKO',
  String workType = 'PEMASANGAN_APKUK',
  String poskoId = testPoskoId,
  String workDate = '2026-10-29',
  String shift = 'A',
  bool coordinates = true,
  int? quantity = 3,
  Map<String, dynamic>? p0,
}) => {
  'id': woId(n),
  'code': 'WO-APKUK-20261029-${n.toString().padLeft(4, '0')}',
  'team_type': teamType,
  'work_type': workType,
  'source': 'ADMIN_MANUAL',
  'status': status,
  'status_label': status,
  'is_overdue': false,
  'work_date': workDate,
  'shift_code': shift,
  'scheduled_start_at': '${workDate}T01:00:00+00:00',
  'due_at': '${workDate}T09:00:00+00:00',
  'penyulang': {'id': 'pyl-1', 'name': 'REOG'},
  'posko': {'id': poskoId, 'name': 'PUGUNG'},
  'section_name': 'LBSM GUNUNG MAS',
  'target': {
    'label': 'F.REOG.70000$n',
    'latitude': coordinates ? -5.2 : null,
    'longitude': coordinates ? 105.7 : null,
    'google_maps_url': coordinates
        ? 'https://www.google.com/maps/search/?api=1&query=-5.2,105.7'
        : null,
    'apkuk_target_quantity': quantity,
  },
  // WorkOrderExecutionService::reportTypesFor.
  'report_types': workType == 'PEMASANGAN_APKUK'
      ? ['PEMASANGAN_SELESAI', 'TEMUAN_SUDAH_LENGKAP']
      : ['PEKERJAAN_SELESAI'],
  'notes': null,
  'p0': p0,
};

Map<String, dynamic> woDetailJson(
  int n, {
  String status = 'MENUNGGU_VERIFIKASI',
}) => {
  ...woJson(n, status: status),
  'reports': [
    {
      'id': 'rep-1',
      'report_type': 'PEMASANGAN_SELESAI',
      'verification_status': 'DITOLAK',
      'verification_note': 'Foto AFTER buram',
      'installed_quantity': 2,
      'occurred_at': '2026-10-29T02:00:00+00:00',
      'personnel': ['Budi Posko'],
    },
    {
      'id': 'rep-2',
      'report_type': 'PEMASANGAN_SELESAI',
      'verification_status': 'MENUNGGU_VERIFIKASI',
      'verification_note': null,
      'installed_quantity': 3,
      'occurred_at': '2026-10-29T03:30:00+00:00',
      'personnel': ['Budi Posko', 'Andi Posko'],
    },
  ],
  'reschedules': [
    {
      'id': 'rs-1',
      'status': 'DITOLAK',
      'reason_code': 'CUACA',
      'proposed_work_date': '2026-10-30',
      'proposed_shift_code': 'B',
      'review_note': null,
    },
  ],
  'escalations': [],
  'issues': [],
  'crew_audit': {'status': 'OK'},
};

Map<String, dynamic> feedJson(
  List<Object> items, {
  int page = 1,
  int lastPage = 1,
  int? total,
  String scope = 'active',
}) => {
  'data': items,
  'meta': {
    'scope': scope,
    'page': page,
    'last_page': lastPage,
    'total': total ?? items.length,
    'server_time': '2026-10-29T02:00:00+00:00',
  },
};
