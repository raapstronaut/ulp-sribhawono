import 'package:mobile/core/api/api_client.dart';
import 'package:mobile/features/inspection/data/inspection_models.dart';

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

  /// `GET /inspections/{id}`: detail read-only kunjungan tim sendiri
  /// (WP-09A B3). Respons harus untuk kunjungan yang diminta.
  Future<InspectionDetail> detail(String id) async {
    final result = await api.get(
      'inspections/${Uri.encodeComponent(id)}',
      token: token,
      parse: asJsonObject,
    );
    final detail = InspectionDetail.tryParse(result.data);
    if (result.statusCode != 200 ||
        !result.hasEnvelope ||
        detail == null ||
        detail.summary.id != id) {
      throw const ApiFormatException();
    }
    return detail;
  }

  Future<ApiEnvelope<Map<String, dynamic>>> submit({
    required Map<String, Object?> fields,
    required List<ApiUploadFile> files,
  }) async {
    final result = await api.upload(
      'inspections',
      token: token,
      fields: fields,
      files: files,
      parse: asJsonObject,
    );
    final data = result.data;
    final key = fields['client_request_id']?.toString();
    if (result.statusCode != 201 ||
        !result.hasEnvelope ||
        !result.contentType.toLowerCase().startsWith('application/json') ||
        data['id'] == null ||
        data['code'] == null ||
        data['client_request_id'] != null && data['client_request_id'] != key) {
      throw const ApiFormatException();
    }
    return result;
  }

  Future<ApiEnvelope<Map<String, dynamic>>> reconcile(
    String clientRequestId,
  ) => api.get(
    'inspections/by-client-request-id/${Uri.encodeComponent(clientRequestId)}',
    token: token,
    parse: asJsonObject,
  );
}
