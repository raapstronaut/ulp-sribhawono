import 'package:http/http.dart' as http;

import 'package:mobile/core/api/api_client.dart';

/// Read-only Work Order API for the POSKO pilot. No POST/PUT/DELETE methods.
class WorkOrderReadError implements Exception {
  const WorkOrderReadError(
    this.message, {
    this.sessionInvalid = false,
    this.offline = false,
  });
  final String message;

  /// Server tidak terjangkau (timeout / koneksi putus). Layar boleh
  /// menampilkan data terakhir yang tersimpan di HP.
  final bool offline;

  /// Token tidak berlaku (401) atau akun dinonaktifkan (403 `errors.auth`):
  /// sesi harus diakhiri dan pengguna kembali ke Login.
  final bool sessionInvalid;

  @override
  String toString() => message;
}

class LiveWorkOrder {
  const LiveWorkOrder({
    required this.id,
    required this.code,
    required this.status,
    required this.statusLabel,
    required this.workType,
    required this.teamType,
    required this.targetLabel,
    required this.feeder,
    required this.section,
    required this.isOverdue,
    this.workDate,
    this.dueAt,
    this.latitude,
    this.longitude,
    this.notes,
    this.shiftCode,
    this.targetQuantity,
    this.reportTypes = const [],
  });

  final String id;
  final String code;
  final String status;
  final String statusLabel;
  final String workType;
  final String teamType;
  final String targetLabel;
  final String feeder;
  final String section;
  final bool isOverdue;
  final String? workDate;
  final String? dueAt;
  final double? latitude;
  final double? longitude;
  final String? notes;
  final String? shiftCode;
  final int? targetQuantity;
  final List<String> reportTypes;

  bool get hasCoordinates =>
      latitude != null &&
      longitude != null &&
      latitude!.abs() <= 90 &&
      longitude!.abs() <= 180;

  factory LiveWorkOrder.fromJson(Map<String, dynamic> value) {
    final target = _asMap(value['target']);
    final penyulang = _asMap(value['penyulang']);
    return LiveWorkOrder(
      id: _label(value['id']),
      code: _label(value['code']),
      status: _label(value['status']),
      statusLabel: _label(
        value['status_label'],
        fallback: _label(value['status']),
      ),
      workType: _label(value['work_type']),
      teamType: _label(value['team_type']),
      targetLabel: _label(target['label']),
      feeder: _label(penyulang['name']),
      section: _label(value['section_name']),
      isOverdue: value['is_overdue'] == true,
      workDate: _optional(value['work_date']),
      dueAt: _optional(value['due_at']),
      latitude: _asDouble(target['latitude']),
      longitude: _asDouble(target['longitude']),
      notes: _optional(value['notes']),
      shiftCode: _optional(value['shift_code']),
      targetQuantity: target['apkuk_target_quantity'] == null
          ? null
          : _asInt(target['apkuk_target_quantity'], 0),
      reportTypes: value['report_types'] is List
          ? (value['report_types'] as List)
                .map((e) => e.toString())
                .toList(growable: false)
          : const [],
    );
  }
}

class LiveWorkOrderPage {
  const LiveWorkOrderPage({
    required this.items,
    required this.page,
    required this.lastPage,
    required this.total,
  });
  final List<LiveWorkOrder> items;
  final int page;
  final int lastPage;
  final int total;
}

class LiveWorkOrderDetail {
  const LiveWorkOrderDetail({
    required this.item,
    required this.reports,
    required this.reschedules,
    required this.escalations,
    required this.issues,
  });
  final LiveWorkOrder item;
  final List<Map<String, dynamic>> reports;
  final List<Map<String, dynamic>> reschedules;
  final List<Map<String, dynamic>> escalations;
  final List<Map<String, dynamic>> issues;

  factory LiveWorkOrderDetail.fromJson(Map<String, dynamic> json) =>
      LiveWorkOrderDetail(
        item: LiveWorkOrder.fromJson(json),
        reports: _asListOfMaps(json['reports']),
        reschedules: _asListOfMaps(json['reschedules']),
        escalations: _asListOfMaps(json['escalations']),
        issues: _asListOfMaps(json['issues']),
      );
}

class WorkOrderReadApi {
  WorkOrderReadApi({http.Client? client, String? baseUrl, ApiClient? api})
    : _api = api ?? ApiClient(client: client, baseUrl: baseUrl);

  final ApiClient _api;

  /// Satu GET lewat [ApiClient]; galat diterjemahkan menjadi [WorkOrderReadError].
  Future<ApiEnvelope<T>> _read<T>(
    String path,
    String token,
    T Function(Object? data) parse, [
    Map<String, String>? query,
  ]) async {
    try {
      return await _api.get(path, token: token, query: query, parse: parse);
    } on Object catch (e) {
      throw readErrorFrom(e);
    }
  }

  Future<LiveWorkOrderPage> feed(
    String token, {
    required String scope,
    int page = 1,
  }) async {
    if (scope != 'active' && scope != 'history') {
      throw const WorkOrderReadError('Filter pekerjaan tidak valid.');
    }
    final result = await _read(
      'work-feed',
      token,
      (data) => data is List
          ? data
          : throw const WorkOrderReadError('Daftar pekerjaan tidak tersedia.'),
      {'scope': scope, 'page': '$page'},
    );
    final raw = result.data;
    final meta = result.meta;
    return LiveWorkOrderPage(
      items: raw
          .map((entry) => LiveWorkOrder.fromJson(_asMap(entry)))
          .toList(growable: false),
      page: _asInt(meta['page'], page),
      lastPage: _asInt(meta['last_page'], page),
      total: _asInt(meta['total'], raw.length),
    );
  }

  Future<LiveWorkOrderDetail> detail(String token, String id) async {
    if (!RegExp(r'^[0-9a-fA-F-]{36}$').hasMatch(id)) {
      throw const WorkOrderReadError('ID pekerjaan tidak valid.');
    }
    final result = await _read(
      'work-orders/$id',
      token,
      (data) => data is Map<String, dynamic>
          ? data
          : throw const WorkOrderReadError('Detail pekerjaan tidak tersedia.'),
    );
    return LiveWorkOrderDetail.fromJson(result.data);
  }

  void close() => _api.close();
}

Map<String, dynamic> _asMap(Object? value) =>
    value is Map ? Map<String, dynamic>.from(value) : <String, dynamic>{};

List<Map<String, dynamic>> _asListOfMaps(Object? value) => value is List
    ? value.whereType<Map>().map((e) => Map<String, dynamic>.from(e)).toList()
    : <Map<String, dynamic>>[];

String _label(Object? value, {String fallback = '-'}) =>
    (value == null || value.toString().trim().isEmpty)
    ? fallback
    : value.toString();

String? _optional(Object? value) =>
    (value == null || value.toString().trim().isEmpty)
    ? null
    : value.toString();

double? _asDouble(Object? value) =>
    value is num ? value.toDouble() : double.tryParse(value?.toString() ?? '');

int _asInt(Object? value, int fallback) => value is num
    ? value.toInt()
    : int.tryParse(value?.toString() ?? '') ?? fallback;

/// Menerjemahkan galat [ApiClient] menjadi pesan untuk petugas. Dipakai
/// semua pembaca data lapangan (WO, PASILA, P0).
WorkOrderReadError readErrorFrom(Object e) => switch (e) {
  WorkOrderReadError() => e,
  ApiHttpException() => WorkOrderReadError(
    switch (e.kind) {
      ApiErrorKind.unauthorized => 'Sesi berakhir. Silakan login ulang.',
      ApiErrorKind.accountDisabled => e.message,
      ApiErrorKind.forbidden ||
      ApiErrorKind.notFound => 'Data tidak tersedia untuk akun POSKO ini.',
      ApiErrorKind.server => 'Server Laravel sedang mengalami masalah.',
      ApiErrorKind.tooManyRequests => e.message,
      _ => 'Permintaan gagal (HTTP ${e.statusCode}).',
    },
    sessionInvalid:
        e.kind == ApiErrorKind.unauthorized ||
        e.kind == ApiErrorKind.accountDisabled,
  ),
  ApiConfigException() => WorkOrderReadError(e.message),
  ApiTimeoutException() => const WorkOrderReadError(
    'Koneksi timeout. Coba muat ulang.',
    offline: true,
  ),
  ApiConnectionException() => const WorkOrderReadError(
    'Tidak bisa menghubungi Laravel. Periksa server, alamat API, dan CORS jika memakai Edge.',
    offline: true,
  ),
  ApiFormatException() => const WorkOrderReadError(
    'Format respons dari server tidak sesuai.',
  ),
  _ => const WorkOrderReadError('Gagal membaca data dari Laravel.'),
};
