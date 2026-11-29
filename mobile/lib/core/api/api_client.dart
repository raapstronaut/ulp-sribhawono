import 'dart:async';
import 'dart:convert';

import 'package:flutter/foundation.dart';
import 'package:http/http.dart' as http;

import 'package:mobile/core/api/api_config.dart';

/// Lapisan HTTP bersama untuk semua fitur (POSKO, HARSUS, INSPEKSI, ROW).
///
/// Tugasnya hanya urusan transport: alamat server, header, token, batas
/// waktu, dan menerjemahkan kegagalan jaringan menjadi [ApiException].
/// Arti respons (pesan untuk petugas, pemetaan model) tetap di repository
/// tiap fitur, supaya setiap fitur bebas menentukan pesan galatnya.
class ApiClient {
  ApiClient({http.Client? client, String? baseUrl, this.timeout = apiTimeout})
    : _client = client ?? http.Client(),
      _baseUrl = baseUrl ?? const String.fromEnvironment('ULP_API_BASE_URL');

  final http.Client _client;
  final String _baseUrl;
  final Duration timeout;

  /// Alamat lengkap endpoint. Melempar [ApiConfigException] bila alamat
  /// server belum diatur, tidak valid, atau bukan HTTPS pada build rilis.
  Uri uri(String path, [Map<String, String>? query]) {
    final root = _baseUrl.trim().replaceFirst(RegExp(r'/+$'), '');
    if (root.isEmpty) {
      throw const ApiConfigException(ApiConfigProblem.missingBaseUrl);
    }
    final url = Uri.tryParse('$root/$path');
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

  Future<ApiResponse> get(Uri url, {String? token}) =>
      _send(() => _client.get(url, headers: _headers(token)));

  Future<ApiResponse> postJson(
    Uri url, {
    String? token,
    Map<String, dynamic>? body,
  }) => _send(
    () => _client.post(
      url,
      headers: _headers(token, json: body != null),
      body: body == null ? null : jsonEncode(body),
    ),
  );

  Map<String, String> _headers(String? token, {bool json = false}) => {
    'Accept': 'application/json',
    if (token != null) 'Authorization': 'Bearer $token',
    if (json) 'Content-Type': 'application/json',
  };

  Future<ApiResponse> _send(Future<http.Response> Function() request) async {
    try {
      final response = await request().timeout(timeout);
      return ApiResponse(response.statusCode, response.bodyBytes);
    } on TimeoutException {
      throw const ApiTimeoutException();
    } on http.ClientException {
      throw const ApiConnectionException();
    }
  }

  void close() => _client.close();
}

/// Respons mentah. Isi JSON baru dibaca saat dibutuhkan, karena tiap
/// fitur memeriksa status dan isi dengan urutan berbeda.
class ApiResponse {
  const ApiResponse(this.statusCode, this.bodyBytes);

  final int statusCode;
  final List<int> bodyBytes;

  bool get isSuccess => statusCode >= 200 && statusCode < 300;

  /// Melempar [FormatException] bila isi bukan JSON.
  Object? decodeJson() => jsonDecode(utf8.decode(bodyBytes));

  /// Pesan galat dari server: pesan per field pertama bila ada, lalu `message`.
  static String? serverMessage(Map<String, dynamic> body) {
    final errors = body['errors'];
    if (errors is Map && errors.isNotEmpty) {
      final first = errors.values.first;
      if (first is List && first.isNotEmpty) return first.first.toString();
    }
    final message = body['message'];
    return message?.toString();
  }
}

sealed class ApiException implements Exception {
  const ApiException();
}

enum ApiConfigProblem { missingBaseUrl, invalidBaseUrl, insecureInRelease }

/// Alamat server salah atur. Bukan masalah jaringan; jangan dicoba ulang.
class ApiConfigException extends ApiException {
  const ApiConfigException(this.problem);
  final ApiConfigProblem problem;
}

/// Server tidak membalas dalam [ApiClient.timeout].
class ApiTimeoutException extends ApiException {
  const ApiTimeoutException();
}

/// Tidak bisa terhubung (tanpa sinyal, server mati, alamat tak terjangkau).
class ApiConnectionException extends ApiException {
  const ApiConnectionException();
}
