import 'dart:async';
import 'dart:convert';

import 'package:flutter/foundation.dart';
import 'package:http/http.dart' as http;

import 'package:mobile/core/api/api_config.dart';

/// Pencatat opsional. Hanya menerima ringkasan aman (metode, path, status,
/// durasi); header, token, isi body, dan password tidak pernah dikirim ke sini.
typedef ApiLogger = void Function(String line);

/// Client HTTP bersama untuk API mobile Laravel (`/api/v1/mobile`).
///
/// - Base URL dari `--dart-define=ULP_API_BASE_URL` (atau parameter).
/// - Bearer token per permintaan, JSON, dan multipart (foto laporan/temuan).
/// - Respons sukses dibungkus [ApiEnvelope] bertipe (`data` + `meta`).
/// - Galat dipetakan ke [ApiHttpException] sesuai kontrak Laravel
///   (401, 403, 404, 409, 413, 422, 429, 5xx) atau ke galat jaringan.
///
/// Pesan untuk petugas tetap boleh disesuaikan oleh repository fitur.
class ApiClient {
  ApiClient({
    http.Client? client,
    String? baseUrl,
    this.timeout = apiTimeout,
    this.uploadTimeout = const Duration(seconds: 120),
    this.logger,
  }) : _client = client ?? http.Client(),
       _baseUrl = baseUrl ?? const String.fromEnvironment('ULP_API_BASE_URL');

  final http.Client _client;
  final String _baseUrl;

  /// Batas waktu permintaan JSON biasa.
  final Duration timeout;

  /// Batas waktu unggah multipart (foto butuh waktu lebih lama).
  final Duration uploadTimeout;
  final ApiLogger? logger;

  /// Alamat lengkap endpoint. Melempar [ApiConfigException] bila alamat
  /// server belum diatur, tidak valid, atau bukan HTTPS pada build rilis.
  Uri uri(String path, [Map<String, String>? query]) {
    final root = _baseUrl.trim().replaceFirst(RegExp(r'/+$'), '');
    if (root.isEmpty) {
      throw const ApiConfigException(ApiConfigProblem.missingBaseUrl);
    }
    final url = Uri.tryParse('$root/${path.replaceFirst(RegExp(r'^/+'), '')}');
    if (url == null ||
        !url.hasAuthority ||
        (url.scheme != 'http' && url.scheme != 'https')) {
      throw const ApiConfigException(ApiConfigProblem.invalidBaseUrl);
    }
    if (kReleaseMode && url.scheme != 'https') {
      throw const ApiConfigException(ApiConfigProblem.insecureInRelease);
    }
    return query == null ? url : url.replace(queryParameters: query);
  }

  /// `GET` → `data` diubah dengan [parse].
  Future<ApiEnvelope<T>> get<T>(
    String path, {
    String? token,
    Map<String, String>? query,
    required T Function(Object? data) parse,
  }) {
    final url = uri(path, query);
    return _run(
      'GET',
      path,
      timeout,
      () => _client.get(url, headers: _headers(token)),
      parse,
    );
  }

  /// `GET` berkas biner (foto bukti) dengan token. Hanya untuk endpoint media
  /// yang sah; hasil harus bertipe gambar. Galat HTTP dipetakan seperti
  /// permintaan JSON (404 di luar cakupan tim tetap 404).
  Future<Uint8List> getBytes(
    String path, {
    required String token,
    int maxBytes = 12 * 1024 * 1024,
  }) async {
    final url = uri(path);
    final watch = Stopwatch()..start();
    final http.Response response;
    try {
      response = await _client
          .get(
            url,
            headers: {'Accept': 'image/*', 'Authorization': 'Bearer $token'},
          )
          .timeout(uploadTimeout);
    } on TimeoutException {
      _log('GET', path, 'timeout', watch);
      throw const ApiTimeoutException();
    } on http.ClientException {
      _log('GET', path, 'gagal terhubung', watch);
      throw const ApiConnectionException();
    }
    _log('GET', path, '${response.statusCode}', watch);
    final status = response.statusCode;
    if (status < 200 || status >= 300) {
      throw ApiHttpException.fromResponse(
        status,
        _decodeObject(response.bodyBytes),
        retryAfterHeader: response.headers['retry-after'],
      );
    }
    final type = (response.headers['content-type'] ?? '').toLowerCase();
    if (!type.startsWith('image/') ||
        response.bodyBytes.isEmpty ||
        response.bodyBytes.length > maxBytes) {
      throw const ApiFormatException();
    }
    return response.bodyBytes;
  }

  /// `POST` dengan body JSON (atau tanpa body).
  Future<ApiEnvelope<T>> post<T>(
    String path, {
    String? token,
    Map<String, dynamic>? json,
    required T Function(Object? data) parse,
  }) {
    final url = uri(path);
    return _run(
      'POST',
      path,
      timeout,
      () => _client.post(
        url,
        headers: _headers(token, json: json != null),
        body: json == null ? null : jsonEncode(json),
      ),
      parse,
    );
  }

  /// `POST multipart/form-data` untuk laporan WO dan temuan PASILA/INSPEKSI.
  ///
  /// [fields]: nilai `String`/`num`/`bool`/`DateTime`, atau `List` yang
  /// dikirim sebagai `nama[0]`, `nama[1]`, … (format array Laravel).
  /// `null` dilewati. [files]: tiap berkas dengan nama field lengkap,
  /// mis. `photos_before[0]`.
  Future<ApiEnvelope<T>> upload<T>(
    String path, {
    String? token,
    Map<String, Object?> fields = const {},
    List<ApiUploadFile> files = const [],
    required T Function(Object? data) parse,
  }) {
    final url = uri(path);
    return _run('POST', path, uploadTimeout, () async {
      final request = http.MultipartRequest('POST', url)
        ..headers.addAll(_headers(token))
        ..fields.addAll(encodeMultipartFields(fields));
      for (final file in files) {
        request.files.add(await file.toMultipartFile());
      }
      return http.Response.fromStream(await _client.send(request));
    }, parse);
  }

  Map<String, String> _headers(String? token, {bool json = false}) => {
    'Accept': 'application/json',
    if (token != null) 'Authorization': 'Bearer $token',
    if (json) 'Content-Type': 'application/json',
  };

  Future<ApiEnvelope<T>> _run<T>(
    String method,
    String path,
    Duration limit,
    Future<http.Response> Function() send,
    T Function(Object? data) parse,
  ) async {
    final watch = Stopwatch()..start();
    final http.Response response;
    try {
      response = await send().timeout(limit);
    } on TimeoutException {
      _log(method, path, 'timeout', watch);
      throw const ApiTimeoutException();
    } on http.ClientException {
      _log(method, path, 'gagal terhubung', watch);
      throw const ApiConnectionException();
    }
    _log(method, path, '${response.statusCode}', watch);

    final body = _decodeObject(response.bodyBytes);
    final status = response.statusCode;
    if (status < 200 || status >= 300) {
      throw ApiHttpException.fromResponse(
        status,
        body,
        retryAfterHeader: response.headers['retry-after'],
      );
    }
    if (body == null) throw const ApiFormatException();

    final meta = body['meta'];
    final T data;
    try {
      data = parse(body['data']);
    } on FormatException {
      throw const ApiFormatException();
    } on TypeError {
      throw const ApiFormatException();
    }
    return ApiEnvelope(
      data: data,
      meta: meta is Map ? Map<String, dynamic>.from(meta) : const {},
      statusCode: status,
      contentType: response.headers['content-type'] ?? '',
      hasEnvelope: body.containsKey('data') && meta is Map,
    );
  }

  /// Isi JSON objek, atau `null` bila kosong/bukan JSON/bukan objek.
  static Map<String, dynamic>? _decodeObject(List<int> bytes) {
    if (bytes.isEmpty) return null;
    try {
      final decoded = jsonDecode(utf8.decode(bytes));
      return decoded is Map<String, dynamic> ? decoded : null;
    } on FormatException {
      return null;
    }
  }

  void _log(String method, String path, String result, Stopwatch watch) {
    // Path tanpa query; tidak ada header/body. Token & password tidak tercatat.
    logger?.call('$method $path → $result (${watch.elapsedMilliseconds} ms)');
  }

  void close() => _client.close();
}

/// Ubah nilai field ke format multipart Laravel. Dipisah agar bisa dites.
@visibleForTesting
Map<String, String> encodeMultipartFields(Map<String, Object?> fields) {
  final out = <String, String>{};
  void put(String key, Object? value) {
    switch (value) {
      case null:
        return;
      case List<Object?> list:
        for (final (i, item) in list.indexed) {
          put('$key[$i]', item);
        }
      case DateTime time:
        out[key] = time.toIso8601String();
      case bool flag:
        out[key] = flag ? '1' : '0';
      default:
        out[key] = value.toString();
    }
  }

  fields.forEach(put);
  return out;
}

/// Berkas untuk [ApiClient.upload], dari path di HP atau dari bytes.
class ApiUploadFile {
  ApiUploadFile.path(this.field, String path, {this.filename})
    : _path = path,
      _bytes = null;

  ApiUploadFile.bytes(
    this.field,
    List<int> bytes, {
    required String this.filename,
  }) : _bytes = bytes,
       _path = null;

  /// Nama field lengkap, mis. `photos_after[0]`.
  final String field;
  final String? filename;
  final String? _path;
  final List<int>? _bytes;

  Future<http.MultipartFile> toMultipartFile() => _bytes != null
      ? Future.value(
          http.MultipartFile.fromBytes(field, _bytes, filename: filename),
        )
      : http.MultipartFile.fromPath(field, _path!, filename: filename);
}

/// Respons sukses Laravel: `{ "data": ..., "meta": { "server_time", ... } }`.
class ApiEnvelope<T> {
  const ApiEnvelope({
    required this.data,
    this.meta = const {},
    this.statusCode = 200,
    this.contentType = 'application/json',
    this.hasEnvelope = true,
  });

  final T data;
  final Map<String, dynamic> meta;
  final int statusCode;
  final String contentType;
  final bool hasEnvelope;

  /// Jam server, untuk membandingkan jam HP (`occurred_at` ≤ server + 10 menit).
  DateTime? get serverTime =>
      DateTime.tryParse(meta['server_time']?.toString() ?? '');

  /// Kiriman ulang dengan `client_request_id` sama → tetap dianggap sukses.
  bool get idempotentReplay => meta['idempotent_replay'] == true;
}

// ---------------------------------------------------------------------------
// Galat
// ---------------------------------------------------------------------------

sealed class ApiException implements Exception {
  const ApiException();

  /// Pesan berbahasa Indonesia yang layak ditampilkan ke petugas.
  String get message;

  /// Boleh dicoba ulang otomatis dengan `client_request_id` yang sama.
  bool get isRetryable => false;
}

enum ApiConfigProblem { missingBaseUrl, invalidBaseUrl, insecureInRelease }

/// Alamat server salah atur. Bukan masalah jaringan; jangan dicoba ulang.
class ApiConfigException extends ApiException {
  const ApiConfigException(this.problem);
  final ApiConfigProblem problem;

  @override
  String get message => switch (problem) {
    ApiConfigProblem.missingBaseUrl => 'Alamat API belum diatur. Jalankan Flutter dengan --dart-define=ULP_API_BASE_URL=...',
    ApiConfigProblem.invalidBaseUrl => 'Alamat API tidak valid.',
    ApiConfigProblem.insecureInRelease => 'Aplikasi rilis harus memakai HTTPS.',
  };

  @override
  String toString() => 'ApiConfigException(${problem.name})';
}

/// Server tidak membalas dalam batas waktu.
class ApiTimeoutException extends ApiException {
  const ApiTimeoutException();

  @override
  String get message =>
      'Server tidak merespons. Periksa koneksi lalu coba lagi.';

  @override
  bool get isRetryable => true;

  @override
  String toString() => 'ApiTimeoutException';
}

/// Tidak bisa terhubung (tanpa sinyal, server mati, alamat tak terjangkau).
class ApiConnectionException extends ApiException {
  const ApiConnectionException();

  @override
  String get message => 'Tidak dapat terhubung ke server. Periksa jaringan.';

  @override
  bool get isRetryable => true;

  @override
  String toString() => 'ApiConnectionException';
}

/// Respons sukses tetapi isinya bukan bentuk `{data, meta}` yang diharapkan.
class ApiFormatException extends ApiException {
  const ApiFormatException();

  @override
  String get message => 'Server tidak mengirim JSON yang valid.';

  @override
  String toString() => 'ApiFormatException';
}

/// Arti status HTTP menurut `MOBILE_API_GUIDE.md` §2.
enum ApiErrorKind {
  /// 401: token tidak ada/salah/sudah logout → login ulang akun yang sama.
  unauthorized,

  /// 403: akun bukan tim yang berhak (mis. HARSUS ke PASILA).
  forbidden,

  /// 403 + `errors.auth`: akun atau tim dinonaktifkan Admin.
  accountDisabled,

  /// 404: data tidak ada atau milik tim/Posko lain.
  notFound,

  /// 409: status alur kerja di server sudah berubah.
  conflict,

  /// 413: body multipart melebihi batas server.
  payloadTooLarge,

  /// 422: validasi isian; lihat [ApiHttpException.fieldErrors].
  validation,

  /// 429: terlalu banyak permintaan; lihat [ApiHttpException.retryAfter].
  tooManyRequests,

  /// 5xx: galat server.
  server,

  /// Status lain di luar kontrak.
  unexpected,
}

class ApiHttpException extends ApiException {
  const ApiHttpException({
    required this.statusCode,
    required this.kind,
    required this.message,
    this.fieldErrors = const {},
    this.retryAfter,
    this.current,
  });

  factory ApiHttpException.fromResponse(
    int status,
    Map<String, dynamic>? body, {
    String? retryAfterHeader,
  }) {
    final errors = _fieldErrors(body?['errors']);
    final kind = switch (status) {
      401 => ApiErrorKind.unauthorized,
      403 when errors.containsKey('auth') => ApiErrorKind.accountDisabled,
      403 => ApiErrorKind.forbidden,
      404 => ApiErrorKind.notFound,
      409 => ApiErrorKind.conflict,
      413 => ApiErrorKind.payloadTooLarge,
      422 => ApiErrorKind.validation,
      429 => ApiErrorKind.tooManyRequests,
      >= 500 && < 600 => ApiErrorKind.server,
      _ => ApiErrorKind.unexpected,
    };
    final serverMessage = body?['message']?.toString().trim();
    // 401, 429, dan 5xx memakai pesan bawaan Laravel berbahasa Inggris.
    final useServerMessage =
        serverMessage != null &&
        serverMessage.isNotEmpty &&
        kind != ApiErrorKind.unauthorized &&
        kind != ApiErrorKind.tooManyRequests &&
        kind != ApiErrorKind.server;
    final seconds = int.tryParse(retryAfterHeader?.trim() ?? '');
    return ApiHttpException(
      statusCode: status,
      kind: kind,
      message: useServerMessage ? serverMessage : _defaultMessage(kind, status),
      fieldErrors: errors,
      retryAfter: seconds == null ? null : Duration(seconds: seconds),
      current: body?['current'] is Map
          ? Map<String, dynamic>.from(body!['current'] as Map)
          : null,
    );
  }

  final int statusCode;
  final ApiErrorKind kind;

  @override
  final String message;

  /// Galat per field dari `errors` (422, juga 409 `workflow` dan 403 `auth`).
  final Map<String, List<String>> fieldErrors;

  /// Dari header `Retry-After` pada 429 dan 503.
  final Duration? retryAfter;

  /// Keadaan WO terkini pada 409 WP-04 (`current.target_revision`, dst.).
  final Map<String, dynamic>? current;

  /// Kode mesin dari `errors.code[0]` (mis. `WO_TARGET_CHANGED`,
  /// `FIELD_P0_DISABLED`, `INCIDENT_REPORTING_DISABLED`). Logika aplikasi
  /// memakai kode ini, bukan teks pesan.
  String? get code => fieldErrors['code']?.firstOrNull;

  /// 403 fitur backend belum diaktifkan (`*_DISABLED`). Bukan kegagalan
  /// sementara dan bukan masalah hak akses akun: jangan retry otomatis.
  bool get isFeatureDisabled =>
      kind == ApiErrorKind.forbidden && (code?.endsWith('_DISABLED') ?? false);

  /// 503 skema/migrasi server belum tersedia (`*_SCHEMA_UNAVAILABLE`).
  /// Sementara: simpan apa adanya dan ulangi dengan kunci yang sama.
  bool get isSchemaUnavailable =>
      kind == ApiErrorKind.server &&
      (code?.endsWith('_SCHEMA_UNAVAILABLE') ?? false);

  /// 409 WP-04: target atau siklus WO berubah sejak data diunduh.
  bool get isStaleWorkOrder =>
      kind == ApiErrorKind.conflict && staleWorkOrderCodes.contains(code);

  /// Pesan field pertama, atau [message] bila tidak ada.
  String get firstError =>
      fieldErrors.values.where((list) => list.isNotEmpty).firstOrNull?.first ??
      message;

  @override
  bool get isRetryable =>
      kind == ApiErrorKind.server || kind == ApiErrorKind.tooManyRequests;

  @override
  String toString() => 'ApiHttpException($statusCode ${kind.name}): $message';

  static Map<String, List<String>> _fieldErrors(Object? raw) {
    if (raw is! Map) return const {};
    return {
      for (final entry in raw.entries)
        entry.key.toString(): entry.value is List
            ? [for (final v in entry.value as List) v.toString()]
            : [entry.value.toString()],
    };
  }

  static String _defaultMessage(ApiErrorKind kind, int status) =>
      switch (kind) {
        ApiErrorKind.unauthorized => 'Sesi tidak valid. Silakan login ulang.',
        ApiErrorKind.forbidden =>
          'Akun ini tidak berhak mengakses data tersebut.',
        ApiErrorKind.accountDisabled =>
          'Akun atau tim dinonaktifkan. Hubungi Admin.',
        ApiErrorKind.notFound => 'Data tidak ditemukan.',
        ApiErrorKind.conflict =>
          'Data di server sudah berubah. Muat ulang lalu coba lagi.',
        ApiErrorKind.payloadTooLarge =>
          'Ukuran foto terlalu besar. Kurangi jumlah atau ukuran foto.',
        ApiErrorKind.validation => 'Isian belum lengkap atau tidak valid.',
        ApiErrorKind.tooManyRequests =>
          'Terlalu banyak permintaan. Tunggu sebentar lalu coba lagi.',
        ApiErrorKind.server => 'Server sedang bermasalah. Coba lagi nanti.',
        ApiErrorKind.unexpected => 'Permintaan gagal (HTTP $status).',
      };
}

/// Kode 409 WP-04 yang berarti pekerjaan di HP tidak berlaku untuk keadaan
/// WO sekarang. Tidak pernah di-retry dan tidak pernah memakai kunci baru
/// otomatis.
const staleWorkOrderCodes = {
  'WO_TARGET_CHANGED',
  'WO_CYCLE_CHANGED',
  'WO_TARGET_REVISION_REQUIRED',
};

/// Petunjuk untuk petugas bagi tiap kode 409 WP-04.
String? staleWorkOrderGuidance(String? code) => switch (code) {
  'WO_TARGET_CHANGED' =>
    'Target WO sudah diganti TL Teknik. Kiriman ini dibuat untuk target lama '
        'dan tidak dikirim ulang. Muat ulang WO, tinjau foto/isian yang '
        'tersimpan, lalu kerjakan target baru.',
  'WO_CYCLE_CHANGED' =>
    'WO sudah dibuka kembali (siklus kerja baru). Kiriman ini milik siklus '
        'lama dan tidak dikirim ulang. Muat ulang WO dan tinjau isian yang '
        'tersimpan sebelum membuat laporan untuk siklus baru.',
  'WO_TARGET_REVISION_REQUIRED' =>
    'WO ini pernah diganti targetnya, sedangkan kiriman tidak membawa nomor '
        'revisi target. Muat ulang WO lalu buat kiriman baru dari data terbaru.',
  _ => null,
};

/// Pembantu parse `data` untuk [ApiClient] (lempar [FormatException] bila
/// bentuknya tidak sesuai, yang akan menjadi [ApiFormatException]).
Map<String, dynamic> asJsonObject(Object? data) => data is Map<String, dynamic>
    ? data
    : throw const FormatException('data bukan objek');

List<Object?> asJsonList(Object? data) =>
    data is List ? data : throw const FormatException('data bukan daftar');
