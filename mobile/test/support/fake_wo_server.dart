import 'dart:convert';

import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:mobile/core/api/api_client.dart';

import 'work_feed_json.dart';

const fakeBaseUrl = 'http://127.0.0.1:8000/api/v1/mobile';

/// Tiruan `WorkOrderController` + `WorkOrderExecutionService` Laravel untuk
/// tes: status WO hanya berubah di sini (server), sama seperti aslinya.
///
/// - `POST /start`: DITUGASKAN/DIJADWALKAN_ULANG → DIKERJAKAN; DIKERJAKAN
///   lagi = 200 (idempoten); status lain 409.
/// - `POST /reports`: status DITUGASKAN/DIJADWALKAN_ULANG/DIKERJAKAN;
///   `report_type` sesuai work type; PEMASANGAN_SELESAI wajib 1–1000
///   terpasang → SELESAI; jenis lain → MENUNGGU_VERIFIKASI; foto BEFORE +
///   AFTER untuk penyelesaian; minimal satu petugas; `client_request_id`
///   sama = replay.
class FakeWoServer {
  FakeWoServer({this.token = 'fake-token-never-used-on-network'});

  final String token;
  bool online = true;

  /// WO di server: id → JSON ringkasan (status diubah server saja).
  final Map<String, Map<String, dynamic>> workOrders = {};
  final Map<String, List<Map<String, dynamic>>> reports = {};
  final Map<String, Map<String, dynamic>> _byKey = {};

  /// `POST start <id>` / `POST reports <id>` / `GET ...`, berurutan.
  final List<String> log = [];

  void add(Map<String, dynamic> wo) => workOrders[wo['id'] as String] = {...wo};

  String statusOf(String id) => workOrders[id]!['status'] as String;

  ApiClient api() => ApiClient(baseUrl: fakeBaseUrl, client: client);

  late final http.Client client = MockClient(_handle);

  Future<http.Response> _handle(http.Request request) async {
    if (!online) throw http.ClientException('jaringan putus');
    if (request.headers['Authorization'] != 'Bearer $token') {
      return _json({'message': 'Unauthenticated.'}, 401);
    }
    final segments = request.url.pathSegments;
    final tail = segments.sublist(segments.indexOf('mobile') + 1);
    if (request.method == 'GET' && tail.first == 'p0') {
      log.add('GET p0');
      return _p0List(int.tryParse(request.url.queryParameters['page'] ?? ''));
    }
    if (request.method == 'GET' && tail.first == 'work-feed') {
      final query = request.url.queryParameters;
      log.add(
        query['work_date'] == null
            ? 'GET work-feed'
            : 'GET work-feed ${query['scope']} ${query['work_date']}',
      );
      final scope = query['scope'] ?? 'active';
      const closed = {'SELESAI', 'SELESAI_DITERUSKAN', 'DIBATALKAN'};
      // Filter sebelum pagination, seperti WorkOrderController::index.
      final items = workOrders.values
          .where(
            (wo) =>
                scope == 'all' ||
                closed.contains(wo['status']) == (scope == 'history'),
          )
          .where(
            (wo) =>
                query['work_date'] == null ||
                wo['work_date'] == query['work_date'],
          )
          .toList();
      return _json(feedJson(items, scope: scope));
    }
    if (tail.first != 'work-orders' || tail.length < 2) {
      return _json({'message': 'Not found'}, 404);
    }
    final id = tail[1];
    final wo = workOrders[id];
    if (wo == null) return _json({'message': 'WO tidak ditemukan.'}, 404);
    if (request.method == 'GET') {
      log.add('GET detail $id');
      return _json({
        'data': {
          ...wo,
          'reports': reports[id] ?? const [],
          'reschedules': reschedules[id] ?? const [],
          'escalations': escalations[id] ?? const [],
          'issues': issues[id] ?? const [],
        },
        'meta': {},
      });
    }
    if (tail.length == 3 && tail[2] == 'start') {
      log.add('POST start $id');
      if (wo['status'] == 'DIKERJAKAN') return _json({'data': wo, 'meta': {}});
      if (wo['status'] != 'DITUGASKAN' && wo['status'] != 'DIJADWALKAN_ULANG') {
        return _conflict(wo);
      }
      wo['status'] = 'DIKERJAKAN';
      wo['status_label'] = 'Dikerjakan';
      return _json({'data': wo, 'meta': {}});
    }
    if (tail.length == 3 &&
        const {'reschedules', 'escalations', 'issues'}.contains(tail[2])) {
      log.add('POST ${tail[2]} $id');
      final body = jsonDecode(request.body) as Map<String, dynamic>;
      return switch (tail[2]) {
        'reschedules' => _reschedule(id, wo, body),
        'escalations' => _escalation(id, wo, body),
        _ => _issue(id, wo, body),
      };
    }
    if (tail.length == 3 && tail[2] == 'reports') {
      log.add('POST reports $id');
      return _report(id, wo, parseForm(request));
    }
    return _json({'message': 'Not found'}, 404);
  }

  http.Response _report(
    String id,
    Map<String, dynamic> wo,
    ({Map<String, List<String>> fields, Set<String> files}) form,
  ) {
    String? one(String key) => form.fields[key]?.first;
    final key = one('client_request_id');
    if (key == null) {
      return _invalid({'client_request_id': 'client_request_id wajib.'});
    }
    final replay = _byKey[key];
    if (replay != null) {
      return _json({
        'data': replay,
        'meta': {'idempotent_replay': true},
      }, 201);
    }
    const workable = {'DITUGASKAN', 'DIJADWALKAN_ULANG', 'DIKERJAKAN'};
    final type = one('report_type');
    if (!(wo['report_types'] as List).contains(type)) {
      return _invalid({
        'report_type': 'Jenis laporan tidak sesuai dengan jenis WO.',
      });
    }
    if (!workable.contains(wo['status'])) return _conflict(wo);
    final completion = type != 'TEMUAN_SUDAH_LENGKAP';
    final before = form.files.any((f) => f.startsWith('photos_before['));
    final after = form.files.any((f) => f.startsWith('photos_after['));
    if (completion && (!before || !after)) {
      return _invalid({
        'photos':
            'Penyelesaian pekerjaan wajib menyertakan foto BEFORE dan AFTER.',
      });
    }
    final installed = int.tryParse(one('installed_quantity') ?? '');
    if (type == 'PEMASANGAN_SELESAI' &&
        (installed == null || installed < 1 || installed > 1000)) {
      return _invalid({
        'installed_quantity':
            'Isi jumlah APKUK yang benar-benar terpasang (1–1000 bh).',
      });
    }
    if ((form.fields['personnel_ids[]'] ??
            form.fields['personnel_ids[0]'] ??
            [])
        .isEmpty) {
      return _invalid({
        'personnel_ids':
            'Pilih minimal satu petugas yang melaksanakan pekerjaan.',
      });
    }
    final verification = type == 'PEMASANGAN_SELESAI'
        ? 'TIDAK_PERLU'
        : 'MENUNGGU_VERIFIKASI';
    final reportId = 'rep-${(reports[id]?.length ?? 0) + 1}';
    reports.putIfAbsent(id, () => []).add({
      'id': reportId,
      'report_type': type,
      'verification_status': verification,
      'verification_note': null,
      'installed_quantity': installed,
      'notes': one('notes'),
      'occurred_at': one('occurred_at'),
      'personnel': ['Petugas'],
      // Field kontrak WP-04/WP-05 yang diterima apa adanya (untuk asersi tes).
      for (final key in const [
        'target_revision',
        'work_cycle',
        'vegetation_contract',
        'vegetation_id_pohon',
        'vegetation_condition_note',
        'vegetation_distance_value',
        'vegetation_distance_unit',
      ])
        if (one(key) != null) key: one(key),
    });
    wo['status'] = verification == 'TIDAK_PERLU'
        ? 'SELESAI'
        : 'MENUNGGU_VERIFIKASI';
    wo['status_label'] = wo['status'];
    final data = {
      'report_id': reportId,
      'verification_status': verification,
      'work_order': {...wo},
    };
    _byKey[key] = data;
    return _json({
      'data': data,
      'meta': {'idempotent_replay': false},
    }, 201);
  }

  // ----------------------------------------------------------------------- P0

  /// P0 Posko tim (`P0Item` yang sudah punya WO P0): kolom P0 saja; status
  /// WO dan tahap dihitung dari [workOrders] seperti `P0Controller::index`.
  final List<Map<String, dynamic>> p0Items = [];

  /// Status 403 untuk akun non-POSKO.
  bool p0Forbidden = false;

  /// Baris per halaman `/p0` (server: 30).
  int p0PerPage = 30;

  void addP0(
    int n, {
    required Map<String, dynamic> wo,
    String sourceType = 'PASILA_FINDING',
    String sessionId = '01a1960e-5050-4000-8000-000000000001',
  }) {
    add(wo);
    p0Items.add({
      'id': 'p0-$n',
      'code': 'P0-20261029-A-PUGUNG-${n.toString().padLeft(2, '0')}',
      'pasila_session': {'id': sessionId, 'code': 'PSL-20261029-A-PUGUNG'},
      'source_type': sourceType,
      'section': 'LBSM GUNUNG MAS',
      'penyulang': 'REOG',
      'description': 'Isolator retak di tiang $n',
      'work_order_id': wo['id'],
    });
  }

  static String _stage(String status) => switch (status) {
    'SELESAI' => 'SELESAI',
    'MENUNGGU_VERIFIKASI' => 'MENUNGGU_VERIFIKASI',
    'DIBATALKAN' || 'SELESAI_DITERUSKAN' => 'TIDAK_DILANJUTKAN',
    _ => 'AKTIF',
  };

  http.Response _p0List(int? page) {
    if (p0Forbidden) {
      return _json({
        'message': 'Hanya akun tim POSKO yang dapat melihat P0.',
      }, 403);
    }
    final current = page ?? 1;
    final last = p0Items.isEmpty ? 1 : (p0Items.length / p0PerPage).ceil();
    final rows = p0Items.skip((current - 1) * p0PerPage).take(p0PerPage);
    return _json({
      'data': [
        for (final p0 in rows)
          {
            for (final e in p0.entries)
              if (e.key != 'work_order_id') e.key: e.value,
            'stage': _stage('${workOrders[p0['work_order_id']]!['status']}'),
            'work_order': {
              'id': p0['work_order_id'],
              'code': workOrders[p0['work_order_id']]!['code'],
              'status': workOrders[p0['work_order_id']]!['status'],
              'work_date': workOrders[p0['work_order_id']]!['work_date'],
              'shift_code': workOrders[p0['work_order_id']]!['shift_code'],
            },
          },
      ],
      'meta': {'page': current, 'last_page': last},
    });
  }

  /// Keputusan Admin di Web (bukan dari aplikasi): ACC → WO SELESAI,
  /// tolak → WO kembali DIKERJAKAN.
  void adminVerify(String id, {required bool approve, String? note}) {
    final report = reports[id]!.last;
    report['verification_status'] = approve ? 'DISETUJUI' : 'DITOLAK';
    report['verification_note'] = note;
    workOrders[id]!['status'] = approve ? 'SELESAI' : 'DIKERJAKAN';
    workOrders[id]!['status_label'] = workOrders[id]!['status'];
  }

  // ---------------------------------------------------------------- Pengajuan

  /// Kode referensi aktif di server (Master Data Admin).
  Set<String> rescheduleReasons = {'CUACA', 'MATERIAL'};
  Set<String> escalationReasons = {'BUTUH_ALAT_BERAT'};
  static const issueTypes = {
    'TIDAK_DAPAT_DILAKSANAKAN',
    'LOKASI_TIDAK_SESUAI',
    'DATA_TIDAK_SESUAI',
    'KENDALA_LAPANGAN',
  };

  final Map<String, List<Map<String, dynamic>>> reschedules = {};
  final Map<String, List<Map<String, dynamic>>> escalations = {};
  final Map<String, List<Map<String, dynamic>>> issues = {};

  static const _workable = {'DITUGASKAN', 'DIJADWALKAN_ULANG', 'DIKERJAKAN'};
  static const _terminal = {'SELESAI', 'SELESAI_DITERUSKAN', 'DIBATALKAN'};

  /// Replay idempoten: kunci sama = respons yang sama tanpa record baru.
  http.Response? _replay(Map<String, dynamic> body) {
    final data = _byKey['${body['client_request_id']}'];
    return data == null
        ? null
        : _json({
            'data': data,
            'meta': {'idempotent_replay': true},
          }, 201);
  }

  http.Response _created(Map<String, dynamic> body, Map<String, dynamic> data) {
    _byKey['${body['client_request_id']}'] = data;
    return _json({
      'data': data,
      'meta': {'idempotent_replay': false},
    }, 201);
  }

  String _text(Object? v) => '${v ?? ''}'.trim();

  http.Response _reschedule(
    String id,
    Map<String, dynamic> wo,
    Map<String, dynamic> body,
  ) {
    if (body['client_request_id'] == null) {
      return _invalid({'client_request_id': 'client_request_id wajib.'});
    }
    final replay = _replay(body);
    if (replay != null) return replay;
    if (!_workable.contains(wo['status'])) return _conflict(wo);
    if (!rescheduleReasons.contains(body['reason_code'])) {
      return _invalid({
        'reason_code': 'Pilih alasan reschedule dari daftar yang tersedia.',
      });
    }
    if (_text(body['note']).length < 5) {
      return _invalid({
        'note': 'Catatan reschedule wajib diisi (minimal 5 karakter).',
      });
    }
    if (wo['shift_code'] != null &&
        !const {'A', 'B', 'C'}.contains(body['proposed_shift_code'])) {
      return _invalid({'proposed_shift_code': 'Pilih shift tujuan.'});
    }
    final row = <String, dynamic>{
      'id': 'rs-${(reschedules[id]?.length ?? 0) + 1}',
      'status': 'MENUNGGU_ACC',
      'reason_code': body['reason_code'],
      'proposed_work_date': body['proposed_work_date'],
      'proposed_shift_code': body['proposed_shift_code'],
      'review_note': null,
    };
    reschedules.putIfAbsent(id, () => []).add(row);
    wo['status'] = 'RESCHEDULE_DIAJUKAN';
    wo['status_label'] = 'Reschedule Diajukan';
    return _created(body, {
      'reschedule_id': row['id'],
      'status': row['status'],
    });
  }

  http.Response _escalation(
    String id,
    Map<String, dynamic> wo,
    Map<String, dynamic> body,
  ) {
    final replay = _replay(body);
    if (replay != null) return replay;
    if (!_workable.contains(wo['status'])) return _conflict(wo);
    if (wo['work_type'] == 'P0') {
      return _invalid({
        'target_team_type':
            'P0 adalah pekerjaan POSKO dan tidak dapat dilimpahkan ke tim lain. '
            'Gunakan reschedule atau laporkan kendala.',
      });
    }
    const byTeam = {
      'HARSUS': ['PEKERJAAN_KHUSUS'],
      'ROW': ['RABAS', 'PANGKAS', 'TEBANG'],
    };
    final team = body['target_team_type'];
    if (!byTeam.containsKey(team) || team == wo['team_type']) {
      return _invalid({
        'target_team_type': 'Limpahan hanya ke tim lain (HARSUS atau ROW).',
      });
    }
    if (!byTeam[team]!.contains(body['target_work_type'])) {
      return _invalid({
        'target_work_type': 'Jenis pekerjaan tidak sesuai dengan tim tujuan.',
      });
    }
    if (!escalationReasons.contains(body['reason_code'])) {
      return _invalid({
        'reason_code': 'Pilih alasan limpahan dari daftar yang tersedia.',
      });
    }
    if (_text(body['note']).length < 5) {
      return _invalid({
        'note': 'Catatan limpahan wajib diisi (minimal 5 karakter).',
      });
    }
    if ((escalations[id] ?? const []).any(
      (e) => e['status'] == 'MENUNGGU_ACC',
    )) {
      return _invalid({
        'target_team_type':
            'WO ini sudah memiliki permintaan limpahan yang menunggu ACC.',
      });
    }
    final row = <String, dynamic>{
      'id': 'esc-${(escalations[id]?.length ?? 0) + 1}',
      'status': 'MENUNGGU_ACC',
      'target_team_type': team,
      'target_work_type': body['target_work_type'],
      'review_note': null,
    };
    escalations.putIfAbsent(id, () => []).add(row);
    // Status WO tidak berubah sampai Admin memutuskan.
    return _created(body, {
      'escalation_id': row['id'],
      'status': row['status'],
    });
  }

  http.Response _issue(
    String id,
    Map<String, dynamic> wo,
    Map<String, dynamic> body,
  ) {
    final replay = _replay(body);
    if (replay != null) return replay;
    if (_terminal.contains(wo['status'])) {
      return _invalid({
        'issue_type':
            'Kendala hanya dapat dilaporkan untuk WO yang masih aktif.',
      });
    }
    if (!issueTypes.contains(body['issue_type'])) {
      return _invalid({'issue_type': 'Jenis kendala tidak dikenal.'});
    }
    if (_text(body['description']).length < 10) {
      return _invalid({
        'description': 'Uraikan kendala (minimal 10 karakter).',
      });
    }
    final row = <String, dynamic>{
      'id': 'iss-${(issues[id]?.length ?? 0) + 1}',
      'issue_type': body['issue_type'],
      'status': 'TERBUKA',
      'resolution_note': null,
    };
    issues.putIfAbsent(id, () => []).add(row);
    return _created(body, {'issue_id': row['id'], 'status': row['status']});
  }

  /// Keputusan Admin atas reschedule terakhir WO [id] (meniru web Admin):
  /// setuju → DIJADWALKAN_ULANG dengan jadwal baru; tolak → DITUGASKAN.
  void decideReschedule(String id, {required bool approve, String? note}) {
    final row = reschedules[id]!.last;
    final wo = workOrders[id]!;
    row['status'] = approve ? 'DISETUJUI' : 'DITOLAK';
    row['review_note'] = note;
    if (approve) {
      wo['work_date'] = row['proposed_work_date'];
      wo['shift_code'] = row['proposed_shift_code'] ?? wo['shift_code'];
    }
    wo['status'] = approve ? 'DIJADWALKAN_ULANG' : 'DITUGASKAN';
    wo['status_label'] = approve ? 'Dijadwalkan Ulang' : 'Ditugaskan';
  }

  http.Response _conflict(Map<String, dynamic> wo) => _json({
    'message':
        'WO berstatus ${wo['status_label']}; tindakan ini tidak dapat dilakukan.',
    'errors': {
      'workflow': [
        'WO berstatus ${wo['status_label']}; tindakan ini tidak dapat dilakukan.',
      ],
    },
  }, 409);

  http.Response _invalid(Map<String, String> errors) => _json({
    'message': errors.values.first,
    'errors': {
      for (final e in errors.entries) e.key: [e.value],
    },
  }, 422);

  http.Response _json(Object body, [int status = 200]) => http.Response(
    jsonEncode(body),
    status,
    headers: {'content-type': 'application/json'},
  );

  /// Field teks dan nama field file dari body multipart (atau JSON).
  static ({Map<String, List<String>> fields, Set<String> files}) parseForm(
    http.Request request,
  ) {
    final fields = <String, List<String>>{};
    final files = <String>{};
    final type = request.headers['content-type'] ?? '';
    if (type.contains('application/json')) {
      final body = jsonDecode(request.body) as Map<String, dynamic>;
      body.forEach((k, v) {
        if (v is List) {
          fields[k == 'personnel_ids' ? 'personnel_ids[]' : k] = [
            for (final x in v) '$x',
          ];
        } else if (v != null) {
          fields[k] = ['$v'];
        }
      });
      return (fields: fields, files: files);
    }
    final body = latin1.decode(request.bodyBytes);
    final part = RegExp(
      r'name="([^"]+)"(; filename="[^"]*")?\r\n(?:[^\r\n]+\r\n)*\r\n',
    );
    for (final m in part.allMatches(body)) {
      final name = m.group(1)!;
      if (m.group(2) != null) {
        files.add(name);
        continue;
      }
      final end = body.indexOf('\r\n--', m.end);
      final value = body.substring(m.end, end);
      // personnel_ids[0], personnel_ids[1] → satu daftar.
      final list = RegExp(r'^(.+)\[\d+\]$').firstMatch(name);
      fields
          .putIfAbsent(list == null ? name : '${list.group(1)}[]', () => [])
          .add(value);
    }
    return (fields: fields, files: files);
  }
}

/// WO POSKO di server tiruan (memakai bentuk respons aktual).
Map<String, dynamic> serverWo(
  int n, {
  String status = 'DITUGASKAN',
  String workType = 'PEMASANGAN_APKUK',
}) => woJson(
  n,
  status: status,
  workType: workType,
  quantity: workType == 'PEMASANGAN_APKUK' ? 3 : null,
);
