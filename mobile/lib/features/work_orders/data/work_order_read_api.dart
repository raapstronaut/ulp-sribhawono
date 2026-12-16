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
    this.source,
    this.scheduledStartAt,
    this.googleMapsUrl,
    this.poskoId,
    this.poskoName,
    this.p0Code,
    this.p0SessionCode,
    this.p0SourceType,
    this.targetRevision,
    this.workCycle,
    this.priorityRequeued = false,
    this.targetType,
    this.idPohon,
    this.treeOrigin,
    this.reportRequiresIdPohon,
    this.raw = const {},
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

  /// `ADMIN_MANUAL`, `SYSTEM`, ...
  final String? source;
  final String? scheduledStartAt;

  /// URL Google Maps dari server (null bila WO tanpa koordinat).
  final String? googleMapsUrl;

  /// Posko pemilik WO; dipakai pemeriksaan cakupan tim di HP.
  final String? poskoId;
  final String? poskoName;

  /// Khusus WO P0: kode P0 dan sesi PASILA asalnya.
  final String? p0Code;
  final String? p0SessionCode;

  /// `PASILA_FINDING` / `INSPECTION_FINDING`.
  final String? p0SourceType;

  /// WP-04: naik saat TL mengganti target sebelum WO dimulai. Null bila
  /// server belum mengirimnya (server lama): mutasi tidak membawa revisi.
  final int? targetRevision;

  /// WP-04: naik saat TL membuka kembali WO `SELESAI`.
  final int? workCycle;

  /// WP-04: WO dipindah ke urutan terakhir karena targetnya diganti.
  final bool priorityRequeued;

  /// WP-09A B2. `POHON`, `LOKASI`, `ASET`, `TIANG_APKUK`, atau null (server
  /// lama / tanpa target). Tidak pernah ditebak dari label.
  final String? targetType;

  /// ID POHON dari kunci target server (bukan dari label). Hanya `POHON`.
  final String? idPohon;

  /// `SPS` / `INTERNAL`; hanya label sumber.
  final String? treeOrigin;

  /// Hanya WO ROW. false = server mengisi ID POHON dari target; true =
  /// laporan bervegetasi wajib membawa `vegetation_id_pohon`; null = server
  /// lama atau bukan ROW (perilaku lama: opsional, server memutuskan 422).
  final bool? reportRequiresIdPohon;

  /// JSON respons apa adanya, untuk cache offline.
  final Map<String, dynamic> raw;

  bool get hasCoordinates =>
      latitude != null &&
      longitude != null &&
      latitude!.abs() <= 90 &&
      longitude!.abs() <= 180;

  /// Null bila item tidak punya `id` UUID atau `code`: baris rusak tidak
  /// ditampilkan dan tidak disimpan.
  static LiveWorkOrder? tryParse(Object? value) {
    if (value is! Map) return null;
    final map = Map<String, dynamic>.from(value);
    final id = map['id']?.toString() ?? '';
    final code = map['code']?.toString() ?? '';
    if (!isWorkOrderId(id) || code.trim().isEmpty) return null;
    return LiveWorkOrder.fromJson(map);
  }

  factory LiveWorkOrder.fromJson(Map<String, dynamic> value) {
    final target = _asMap(value['target']);
    final penyulang = _asMap(value['penyulang']);
    final posko = _asMap(value['posko']);
    final p0 = _asMap(value['p0']);
    return LiveWorkOrder(
      raw: value,
      source: _optional(value['source']),
      scheduledStartAt: _optional(value['scheduled_start_at']),
      googleMapsUrl: _optional(target['google_maps_url']),
      poskoId: _optional(posko['id']),
      poskoName: _optional(posko['name']),
      p0Code: _optional(p0['code']),
      p0SessionCode: _optional(p0['pasila_session_code']),
      p0SourceType: _optional(p0['source_type']),
      targetRevision: _positiveInt(value['target_revision']),
      workCycle: _positiveInt(value['work_cycle']),
      priorityRequeued: value['priority_requeued'] == true,
      targetType: _optional(target['type']),
      idPohon: _optional(target['id_pohon']),
      treeOrigin: _optional(target['tree_origin']),
      reportRequiresIdPohon: target['report_requires_id_pohon'] is bool
          ? target['report_requires_id_pohon'] as bool
          : null,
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

/// Bilangan bulat ≥ 1 dari API, atau null bila tidak ada/tidak sah.
int? _positiveInt(Object? value) {
  final n = value is num ? value.toInt() : int.tryParse('${value ?? ''}');
  return n != null && n >= 1 ? n : null;
}

/// UUID WO dari server (`01a1960d-ed3d-...`).
bool isWorkOrderId(String id) => RegExp(r'^[0-9a-fA-F-]{36}$').hasMatch(id);

class LiveWorkOrderPage {
  const LiveWorkOrderPage({
    required this.items,
    required this.page,
    required this.lastPage,
    required this.total,
    this.skipped = 0,
  });
  final List<LiveWorkOrder> items;
  final int page;
  final int lastPage;
  final int total;

  /// Baris yang dibuang karena tidak punya `id`/`code` yang sah.
  final int skipped;

  bool get hasMore => page < lastPage;
}

class LiveWorkOrderDetail {
  const LiveWorkOrderDetail({
    required this.item,
    required this.reports,
    required this.reschedules,
    required this.escalations,
    required this.issues,
    this.raw = const {},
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
        raw: json,
      );

  /// JSON respons apa adanya, untuk cache offline.
  final Map<String, dynamic> raw;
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

  /// `GET /work-feed` (MOBILE_WORK_FEED_FILTERS): [scope] `active`,
  /// `history`, atau `all`; [workDate] (`YYYY-MM-DD`) dan [statuses]
  /// disaring server sebelum pagination 50 WO. Parameter kosong tidak
  /// dikirim (server menolak nilai kosong).
  Future<LiveWorkOrderPage> feed(
    String token, {
    required String scope,
    int page = 1,
    String? workDate,
    List<String> statuses = const [],
  }) async {
    if (!const {'active', 'history', 'all'}.contains(scope)) {
      throw const WorkOrderReadError('Filter pekerjaan tidak valid.');
    }
    if (page < 1) {
      throw const WorkOrderReadError('Halaman tidak valid.');
    }
    if (workDate != null &&
        !RegExp(r'^\d{4}-\d{2}-\d{2}$').hasMatch(workDate)) {
      throw const WorkOrderReadError('Tanggal kerja tidak valid.');
    }
    final result = await _read(
      'work-feed',
      token,
      (data) => data is List
          ? data
          : throw const WorkOrderReadError('Daftar pekerjaan tidak tersedia.'),
      {
        'scope': scope,
        'page': '$page',
        'work_date': ?workDate,
        if (statuses.isNotEmpty) 'status': statuses.join(','),
      },
    );
    final raw = result.data;
    final meta = result.meta;
    final items = [for (final entry in raw) ?LiveWorkOrder.tryParse(entry)];
    final current = _asInt(meta['page'], page);
    return LiveWorkOrderPage(
      items: List.unmodifiable(items),
      page: current,
      // last_page tidak boleh lebih kecil dari halaman ini (mis. data
      // berkurang di antara dua permintaan).
      lastPage: _asInt(meta['last_page'], current).clamp(current, 1 << 20),
      total: _asInt(meta['total'], items.length),
      skipped: raw.length - items.length,
    );
  }

  Future<LiveWorkOrderDetail> detail(String token, String id) async {
    if (!isWorkOrderId(id)) {
      throw const WorkOrderReadError('ID pekerjaan tidak valid.');
    }
    final result = await _read(
      'work-orders/$id',
      token,
      (data) => data is Map<String, dynamic>
          ? data
          : throw const WorkOrderReadError('Detail pekerjaan tidak tersedia.'),
    );
    final detail = LiveWorkOrderDetail.fromJson(result.data);
    // Respons harus untuk WO yang diminta; selain itu jangan ditampilkan.
    if (detail.item.id != id) {
      throw const WorkOrderReadError(
        'Format respons dari server tidak sesuai.',
      );
    }
    return detail;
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
