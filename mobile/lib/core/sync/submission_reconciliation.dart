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
      case 'WO_ESCALATION':
        final match = RegExp(r'^work-orders/([^/]+)/escalations$')
            .firstMatch(entry.path);
        if (match == null) return null;
        path =
            'work-orders/${Uri.encodeComponent(match.group(1)!)}'
            '/escalations/by-client-request-id/$key';
      case 'PASILA_FINDING':
        final match = RegExp(r'^pasila/([^/]+)/findings$')
            .firstMatch(entry.path);
        if (match == null) return null;
        path =
            'pasila/${Uri.encodeComponent(match.group(1)!)}'
            '/findings/by-client-request-id/$key';
      case 'INCIDENT_CREATE':
      case 'INCIDENT_RECOVERY':
      case 'INCIDENT_CORRECTION':
        // Satu endpoint menerima kunci laporan maupun kunci pembaruan.
        path = 'incidents/by-client-request-id/$key';
      case 'P0_CREATE':
        path = 'p0/by-client-request-id/$key';
      case 'P0_TO_FINDING':
        final match = RegExp(r'^p0/([^/]+)/to-finding$').firstMatch(entry.path);
        if (match == null) return null;
        path =
            'p0/${Uri.encodeComponent(match.group(1)!)}'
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
      if (entry.kind.startsWith('INCIDENT_')) {
        return _validIncident(entry, data) ? data : null;
      }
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
        case 'WO_ESCALATION':
          if (!_nonEmpty(data['escalation_id']) ||
              !_nonEmpty(data['status']) ||
              !_nonEmpty(data['target_team_type'])) {
            return null;
          }
        case 'P0_CREATE':
          if (!_nonEmpty(data['id']) ||
              !_nonEmpty(data['code']) ||
              data['work_order'] is! Map) {
            return null;
          }
        case 'P0_TO_FINDING':
          if (!_nonEmpty(data['id']) ||
              data['p0_item_id']?.toString() != entry.path.split('/')[1]) {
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

  /// Rekonsiliasi gangguan (WP-09A B5). Kunci yang ditanyakan dapat berupa
  /// kunci laporan asal (`CREATED`) atau kunci pemulihan/koreksi.
  ///
  /// Server baru mengirim `submission_status`, `reconciled_client_request_id`,
  /// dan `matched_event_type`; semuanya diperiksa terhadap entri outbox.
  /// Server lama hanya mengirim `matched_event`: pemeriksaan lama dipakai.
  /// `DITERIMA` hanya berarti kiriman tercatat, bukan disetujui.
  static bool _validIncident(OutboxEntry entry, Map<String, dynamic> data) {
    if (!_nonEmpty(data['id']) ||
        !_nonEmpty(data['code']) ||
        data['validation_status'] == null) {
      return false;
    }
    final expected = switch (entry.kind) {
      'INCIDENT_CREATE' => 'CREATED',
      'INCIDENT_RECOVERY' => 'RECOVERY_UPDATED',
      'INCIDENT_CORRECTION' => 'CORRECTED',
      _ => null,
    };
    if (expected == null) return false;

    final status = data['submission_status'];
    if (status != null && status != 'DITERIMA') return false;
    final reconciled = data['reconciled_client_request_id'];
    if (reconciled != null && reconciled != entry.clientRequestId) {
      return false;
    }
    final type = data['matched_event_type'];
    if (type != null && type != expected) return false;

    if (entry.kind == 'INCIDENT_CREATE') {
      // Identitas laporan asal: kunci laporan harus sama dengan kunci kiriman.
      return data['client_request_id'] == entry.clientRequestId;
    }
    // Pemulihan/koreksi: laporan harus yang dituju kiriman, dan peristiwanya
    // harus dikenali (jenis baru, atau `matched_event` pada server lama).
    if (data['id']?.toString() != entry.path.split('/')[1]) return false;
    final matched = data['matched_event'];
    if (matched is Map) {
      // Hanya jenis peristiwa yang dikenal yang dibandingkan; nilai lama
      // atau tak dikenal tidak menolak (kompatibilitas `matched_event`).
      final eventType = matched['event_type'];
      if (_knownEventTypes.contains(eventType) && eventType != expected) {
        return false;
      }
    }
    return type == expected || matched is Map;
  }

  static const _knownEventTypes = {'CREATED', 'RECOVERY_UPDATED', 'CORRECTED'};

  static bool _nonEmpty(Object? value) =>
      value != null && value.toString().isNotEmpty;
}
