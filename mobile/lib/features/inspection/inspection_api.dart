import 'package:mobile/core/api/api_client.dart';

/// Adapter kontrak mobile inspeksi yang memakai ApiClient produksi.
class InspectionApi {
  const InspectionApi({required this.api, required this.token});

  final ApiClient api;
  final String token;

  Future<ApiEnvelope<List<Object?>>> history({int page = 1}) => api.get(
    'inspections',
    token: token,
    query: {'page': '$page'},
    parse: asJsonList,
  );

  Future<ApiEnvelope<Map<String, dynamic>>> submit({
    required Map<String, Object?> fields,
    required List<ApiUploadFile> files,
  }) => api.upload(
    'inspections',
    token: token,
    fields: fields,
    files: files,
    parse: asJsonObject,
  );
}
