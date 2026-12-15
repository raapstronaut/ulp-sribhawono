import 'package:mobile/core/api/api_client.dart';
import 'package:mobile/core/storage/outbox_repository.dart';

/// Read-only lookup for the three backend contracts that support recovery.
/// A 404 is deliberately returned as `null`, never as proof of rejection.
class SubmissionReconciliation {
  const SubmissionReconciliation(this.api);
  final ApiClient api;

  Future<Map<String, dynamic>?> lookup(OutboxEntry entry, String token) async {
    final key = Uri.encodeComponent(entry.clientRequestId);
    late final String path;
    switch (entry.kind) {
      case 'INSPECTION':
        path = 'inspections/by-client-request-id/$key';
      case 'WO_REPORT':
        final match = RegExp(r'^work-orders/([^/]+)/reports$')
            .firstMatch(entry.path);
        if (match == null) return null;
        path =
            'work-orders/${Uri.encodeComponent(match.group(1)!)}'
            '/reports/by-client-request-id/$key';
      case 'PASILA_FINDING':
        final match = RegExp(r'^pasila/([^/]+)/findings$')
            .firstMatch(entry.path);
        if (match == null) return null;
        path =
            'pasila/${Uri.encodeComponent(match.group(1)!)}'
            '/findings/by-client-request-id/$key';
      default:
        return null;
    }
    try {
      final response = await api.get(path, token: token, parse: asJsonObject);
      if (response.statusCode != 200 ||
          !response.contentType.toLowerCase().startsWith('application/json') ||
          !response.hasEnvelope ||
          response.meta['server_time'] == null) {
        return null;
      }
      final data = response.data;
      if (data['client_request_id'] != entry.clientRequestId ||
          data['submission_status'] != 'DITERIMA') {
        return null;
      }
      switch (entry.kind) {
        case 'INSPECTION':
          if (!_nonEmpty(data['id']) ||
              !_nonEmpty(data['code']) ||
              data['visited_at'] == null ||
              data['findings'] is! List) {
            return null;
          }
        case 'WO_REPORT':
          final workOrder = data['work_order'];
          final expected = entry.path.split('/')[1];
          if (!_nonEmpty(data['report_id']) ||
              workOrder is! Map ||
              workOrder['id']?.toString() != expected ||
              !_nonEmpty(workOrder['code']) ||
              !_nonEmpty(data['report_type'])) {
            return null;
          }
        case 'PASILA_FINDING':
          final session = data['pasila_session'];
          final expected = entry.path.split('/')[1];
          if (!_nonEmpty(data['finding_id']) ||
              session is! Map ||
              session['id']?.toString() != expected ||
              !_nonEmpty(session['code']) ||
              data['follow_ups'] is! List) {
            return null;
          }
      }
      return data;
    } on ApiHttpException {
      rethrow;
    } on ApiException {
      rethrow;
    } on FormatException {
      return null;
    }
  }

  static bool _nonEmpty(Object? value) =>
      value != null && value.toString().isNotEmpty;
}
