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
    if (request.method == 'GET' && tail.first == 'work-feed') {
      log.add('GET work-feed');
      final history = request.url.queryParameters['scope'] == 'history';
      const closed = {'SELESAI', 'SELESAI_DITERUSKAN', 'DIBATALKAN'};
      final items = workOrders.values
          .where((wo) => closed.contains(wo['status']) == history)
          .toList();
      return _json(feedJson(items, scope: history ? 'history' : 'active'));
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
          'reschedules': const [],
          'escalations': const [],
          'issues': const [],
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
    if (tail.length == 3 && tail[2] == 'reports') {
      log.add('POST reports $id');
      return _report(id, wo, _multipart(request));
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
      'occurred_at': one('occurred_at'),
      'personnel': ['Petugas'],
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
  static ({Map<String, List<String>> fields, Set<String> files}) _multipart(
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
