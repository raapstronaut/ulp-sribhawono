import 'dart:convert';

import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:mobile/core/api/api_client.dart';

import 'fake_wo_server.dart';

/// Tiruan `PasilaController` + `PasilaFindingService` untuk tes (DATA
/// CONTOH, bukan data operasional):
///
/// - temuan: kode aktif, uraian ≥5, 1–10 foto, GPS bukan 0,0, waktu di
///   dalam shift sesi, ≥1 petugas; diterima juga setelah sesi ditutup;
///   menggantikan laporan nihil aktif;
/// - nihil: catatan ≥10, 409 bila sudah ada temuan atau nihil;
/// - tutup: ≥ awal shift, 409 bila sudah ditutup atau belum ada laporan
///   patroli; `meta.warnings` selalu objek;
/// - `client_request_id` sama = replay.
class FakePasilaServer {
  FakePasilaServer({required this.token, required DateTime now})
    : startsAt = now.toUtc().subtract(const Duration(hours: 1)),
      endsAt = now.toUtc().add(const Duration(hours: 7));

  final String token;
  bool online = true;
  DateTime startsAt;
  DateTime endsAt;

  static const sessionId = '01a1960e-5050-7000-8000-000000000001';
  static const otherPoskoSession = '01a1960e-5050-7000-8000-000000000999';

  String status = 'DIBUKA';
  Map<String, dynamic>? section = {
    'section': 'LBSM GUNUNG MAS',
    'penyulang': 'REOG',
  };
  Set<String> findingCodes = {'POHON_DEKAT_JTM', 'ISOLATOR_RETAK'};
  final List<Map<String, dynamic>> findings = [];
  Map<String, dynamic>? nil;
  Map<String, dynamic>? closure;

  /// Peringatan penutupan yang dikirim server.
  Map<String, String> closeWarnings = {
    'APKUK_BELUM_SELESAI': '1 WO APKUK belum selesai.',
  };

  final Map<String, Map<String, dynamic>> _byKey = {};
  final List<String> log = [];

  ApiClient api() => ApiClient(baseUrl: fakeBaseUrl, client: client);
  late final http.Client client = MockClient(_handle);

  String get patrolStatus => findings.isNotEmpty
      ? 'ADA_TEMUAN'
      : nil?['status'] == 'AKTIF'
      ? 'NIHIL'
      : 'BELUM_ADA_LAPORAN';

  Map<String, dynamic> summary() => {
    'id': sessionId,
    'code': 'PSL-20261130-A-PUGUNG',
    'operational_date': '2026-11-30',
    'shift_code': 'A',
    'starts_at': startsAt.toIso8601String(),
    'ends_at': endsAt.toIso8601String(),
    'is_current': true,
    'status': status,
    'section_status': section == null
        ? 'MENUNGGU_PENENTUAN'
        : 'REKOMENDASI_SISTEM',
    'section': section,
    'patrol_status': patrolStatus,
    'finding_count': findings.length,
    'closure': closure == null
        ? null
        : {
            ...closure!,
            'flags': [
              if (findings.any(
                (f) =>
                    (f['received_at'] as String).compareTo(
                      closure!['received_at'] as String,
                    ) >
                    0,
              ))
                'TEMUAN_SETELAH_DITUTUP',
              if (closure!['outcome'] == 'NIHIL' && findings.isNotEmpty)
                'NIHIL_TERBANTAH',
            ],
          },
  };

  int _clock = 0;

  /// Waktu terima berurutan (cukup untuk membandingkan urutan).
  String _received() =>
      DateTime.utc(2026, 11, 30, 2, 0, _clock++).toIso8601String();

  Future<http.Response> _handle(http.Request request) async {
    if (!online) throw http.ClientException('jaringan putus');
    if (request.headers['Authorization'] != 'Bearer $token') {
      return _json({'message': 'Unauthenticated.'}, 401);
    }
    final segments = request.url.pathSegments;
    final tail = segments.sublist(segments.indexOf('mobile') + 1);
    if (tail.first != 'pasila') return _json({'message': 'Not found'}, 404);
    if (tail.length == 1) {
      log.add('GET pasila');
      return _json({
        'data': [summary()],
        'meta': {'page': 1, 'last_page': 1},
      });
    }
    if (tail[1] != sessionId) {
      return _json({
        'message': 'Sesi PASILA tidak ditemukan untuk Posko tim ini.',
      }, 404);
    }
    if (request.method == 'GET') {
      log.add('GET detail');
      return _json({
        'data': {
          ...summary(),
          'sections': [
            {'section': 'LBSM GUNUNG MAS', 'penyulang': 'REOG'},
            {'section': 'REC JABO', 'penyulang': 'JAIPONG'},
          ],
          'finding_codes': [
            for (final c in findingCodes)
              {
                'code': c,
                'label': c == 'POHON_DEKAT_JTM'
                    ? 'Pohon dekat JTM'
                    : 'Isolator retak',
              },
          ],
          'findings': findings,
          'nil_report': nil,
        },
        'meta': {},
      });
    }
    log.add('POST ${tail[2]}');
    return switch (tail[2]) {
      'findings' => _finding(FakeWoServer.parseForm(request)),
      'nil-report' => _nil(jsonDecode(request.body) as Map<String, dynamic>),
      'close' => _close(jsonDecode(request.body) as Map<String, dynamic>),
      _ => _json({'message': 'Not found'}, 404),
    };
  }

  http.Response? _replay(String? key) {
    final data = _byKey['$key'];
    return data == null
        ? null
        : _json({
            'data': data['data'],
            'meta': {...data['meta'] as Map, 'idempotent_replay': true},
          }, 201);
  }

  http.Response _created(String key, Object data, [Map<String, Object>? meta]) {
    final body = {
      'data': data,
      'meta': {...?meta, 'idempotent_replay': false},
    };
    _byKey[key] = body;
    return _json(body, 201);
  }

  String? _inShift(Object? value) {
    final at = DateTime.tryParse('$value')?.toUtc();
    if (at == null) return 'Waktu kejadian wajib.';
    if (at.isBefore(startsAt) || !at.isBefore(endsAt)) {
      return 'Waktu kejadian harus di dalam Shift A sesi ini.';
    }
    return null;
  }

  http.Response _finding(
    ({Map<String, List<String>> fields, Set<String> files}) form,
  ) {
    String? one(String k) => form.fields[k]?.first;
    final key = one('client_request_id')!;
    final replay = _replay(key);
    if (replay != null) return replay;
    if (!findingCodes.contains(one('finding_code'))) {
      return _invalid(
        'finding_code',
        'Kode temuan tidak aktif atau tidak dikenal untuk POSKO.',
      );
    }
    if ((one('description') ?? '').trim().length < 5) {
      return _invalid('description', 'Uraian minimal 5 karakter.');
    }
    final photos = form.files.where((f) => f.startsWith('photos[')).length;
    if (photos < 1 || photos > 10) {
      return _invalid(
        'photos',
        'Setiap temuan wajib memiliki 1–10 foto bukti.',
      );
    }
    if (one('latitude') == '0' || one('latitude') == '0.0') {
      return _invalid('latitude', 'GPS perangkat belum terkunci (0,0).');
    }
    final when = _inShift(one('occurred_at'));
    if (when != null) return _invalid('occurred_at', when);
    if ((form.fields['personnel_ids[]'] ?? const []).isEmpty) {
      return _invalid(
        'personnel_ids',
        'Pilih minimal satu petugas yang benar-benar melapor.',
      );
    }
    final row = <String, dynamic>{
      'id': 'f-${findings.length + 1}',
      'sequence': findings.length + 1,
      'finding_code': one('finding_code'),
      'description': one('description'),
      'section': one('section') ?? section?['section'],
      'asset_label': one('asset_label'),
      'latitude': double.parse(one('latitude')!),
      'longitude': double.parse(one('longitude')!),
      'occurred_at': one('occurred_at'),
      'received_at': _received(),
      'status': 'TERCATAT',
      'photo_count': photos,
      'personnel': [
        {'id': form.fields['personnel_ids[]']!.first, 'name': 'Petugas'},
      ],
    };
    findings.add(row);
    // Bukti lapangan menang atas nihil yang lebih dulu tercatat.
    if (nil?['status'] == 'AKTIF') {
      nil!['status'] = 'DIGANTIKAN_TEMUAN';
      nil!['superseded_by_finding_id'] = row['id'];
    }
    return _created(key, row);
  }

  http.Response _nil(Map<String, dynamic> body) {
    final key = '${body['client_request_id']}';
    final replay = _replay(key);
    if (replay != null) return replay;
    if ('${body['note'] ?? ''}'.trim().length < 10) {
      return _invalid(
        'note',
        'Laporan nihil wajib menyebut area/rute yang dipatroli (minimal 10 karakter).',
      );
    }
    final when = _inShift(body['occurred_at']);
    if (when != null) return _invalid('occurred_at', when);
    if (findings.isNotEmpty) {
      return _conflict(
        'Sesi PSL-20261130-A-PUGUNG sudah memiliki ${findings.length} temuan; '
        'laporan nihil tidak dapat dibuat.',
      );
    }
    if (nil != null) {
      return _conflict(
        'Sesi PSL-20261130-A-PUGUNG sudah memiliki laporan nihil.',
      );
    }
    nil = {
      'id': 'nil-1',
      'status': 'AKTIF',
      'note': '${body['note']}'.trim(),
      'latitude': body['latitude'],
      'longitude': body['longitude'],
      'occurred_at': body['occurred_at'],
      'received_at': _received(),
      'superseded_by_finding_id': null,
      'personnel': [
        {'id': (body['personnel_ids'] as List).first, 'name': 'Petugas'},
      ],
    };
    return _created(key, nil!);
  }

  http.Response _close(Map<String, dynamic> body) {
    final key = '${body['client_request_id']}';
    final replay = _replay(key);
    if (replay != null) return replay;
    final at = DateTime.tryParse('${body['occurred_at']}')?.toUtc();
    if (at == null || at.isBefore(startsAt)) {
      return _invalid(
        'occurred_at',
        'Waktu penutupan tidak boleh sebelum shift sesi dimulai.',
      );
    }
    if (closure != null) {
      return _conflict('Sesi PSL-20261130-A-PUGUNG sudah ditutup.');
    }
    if (findings.isEmpty && nil?['status'] != 'AKTIF') {
      return _conflict(
        'Sesi PSL-20261130-A-PUGUNG belum dapat ditutup: belum ada laporan '
        'patroli yang diterima server (temuan atau laporan nihil). Kirim '
        'laporan patroli lebih dulu.',
      );
    }
    status = 'DITUTUP';
    closure = {
      'outcome': findings.isNotEmpty ? 'ADA_TEMUAN' : 'NIHIL',
      'occurred_at': body['occurred_at'],
      'received_at': _received(),
    };
    return _created(key, summary(), {'warnings': closeWarnings});
  }

  http.Response _invalid(String field, String message) => _json({
    'message': message,
    'errors': {
      field: [message],
    },
  }, 422);

  http.Response _conflict(String message) => _json({
    'message': message,
    'errors': {
      'workflow': [message],
    },
  }, 409);

  http.Response _json(Object body, [int status = 200]) => http.Response(
    jsonEncode(body),
    status,
    headers: {'content-type': 'application/json'},
  );
}
