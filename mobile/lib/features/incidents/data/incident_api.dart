import 'package:mobile/core/api/api_client.dart';
import 'package:mobile/features/incidents/data/incident_models.dart';

/// Akses baca `GET /incidents` dan `GET /incidents/{id}` (POSKO saja).
///
/// Hanya membaca. Penulisan lewat outbox ([IncidentSubmitter]) agar tahan
/// offline dan tidak menggandakan kiriman.
class IncidentApi {
  const IncidentApi({required this.api, required this.token});

  final ApiClient api;
  final String token;

  /// 30 laporan per halaman, terbaru dahulu. [recovery] menyaring
  /// `BELUM_PULIH`/`PULIH`; null = semua.
  Future<IncidentPage> list({IncidentRecovery? recovery, int page = 1}) async {
    final response = await api.get(
      'incidents',
      token: token,
      query: {
        'page': '$page',
        if (recovery != null) 'recovery_status': recovery.code,
      },
      parse: asJsonList,
    );
    final meta = response.meta;
    final items = <IncidentReport>[];
    final rows = <Object?>[];
    var skipped = 0;
    for (final row in response.data) {
      final parsed = IncidentReport.tryParse(row);
      if (parsed == null) {
        skipped++;
      } else {
        items.add(parsed);
        rows.add(row);
      }
    }
    return IncidentPage(
      items: items,
      available: meta['available'] != false,
      page: (meta['page'] as num?)?.toInt() ?? page,
      lastPage: (meta['last_page'] as num?)?.toInt() ?? 1,
      skipped: skipped,
      rows: rows,
    );
  }

  Future<IncidentReport> detail(String id) async {
    final response = await api.get(
      'incidents/${Uri.encodeComponent(id)}',
      token: token,
      parse: IncidentReport.tryParse,
    );
    final report = response.data;
    if (report == null) throw const ApiFormatException();
    return report;
  }
}

/// Arti galat khusus modul gangguan (`errors.code`).
String incidentErrorMessage(ApiException error) {
  if (error is ApiHttpException) {
    switch (error.code) {
      case 'INCIDENT_POSKO_ONLY':
        return 'Laporan Gangguan hanya untuk akun POSKO.';
      case 'INCIDENT_REPORTING_DISABLED':
        return 'Laporan Gangguan belum diaktifkan di server. Draf dan '
            'kiriman tetap aman di HP.';
      case 'INCIDENT_SCHEMA_UNAVAILABLE':
        return 'Server belum siap menyimpan laporan gangguan. Coba lagi nanti.';
      case 'INCIDENT_ALREADY_RECOVERED':
        return 'Laporan ini sudah tercatat pulih. Perubahan waktu pulih '
            'dilakukan lewat koreksi TL.';
      case 'INCIDENT_CLOSED':
        return 'Laporan ini sudah ditolak TL; pembaruan tidak diterima.';
      case 'INCIDENT_NOT_CORRECTABLE':
        return 'Laporan tidak sedang meminta koreksi. Muat ulang detailnya.';
    }
  }
  return error.message;
}
