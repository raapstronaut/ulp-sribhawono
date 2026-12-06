import 'dart:convert';

import 'package:mobile/core/api/api_client.dart';
import 'package:mobile/core/storage/cache_repositories.dart';
import 'package:mobile/core/storage/local_database.dart';
import 'package:mobile/features/posko/data/posko_ops_source.dart';
import 'package:mobile/features/work_orders/data/work_order_read_api.dart';
import 'package:mobile/features/work_orders/models/work_order.dart';
import 'package:mobile/shared/widgets/wo_status_chip.dart';

/// Satu halaman `GET /p0` (30 per halaman, terbaru dulu).
class P0Page {
  const P0Page({
    required this.items,
    required this.page,
    required this.lastPage,
    this.skipped = 0,
    this.cachedAt,
  });

  final List<P0Summary> items;
  final int page;
  final int lastPage;

  /// Baris yang dibuang karena tidak punya kode P0 atau WO P0 yang sah.
  final int skipped;

  /// Terisi bila halaman ini dari cache HP (server tidak terjangkau).
  final DateTime? cachedAt;

  bool get hasMore => cachedAt == null && page < lastPage;
}

/// Sumber P0 Posko tim. Tes memakai versi palsu.
abstract class P0Source {
  Future<P0Page> page({int page = 1});
}

/// `GET /p0` dengan cache offline per akun (`sync_meta`, kunci `p0.list`).
///
/// Server hanya mengirim P0 yang sudah sah menjadi WO P0 milik Posko tim;
/// usulan yang menunggu ACC atau ditolak tidak pernah dikirim. Akun
/// non-POSKO → 403. Aplikasi tidak membuat, menyetujui, atau menolak P0.
class ApiP0Source implements P0Source {
  ApiP0Source(
    this._token, {
    required this.api,
    this.local,
    this.ownerKey,
    DateTime Function()? clock,
  }) : _clock = clock ?? DateTime.now;

  final String _token;
  final ApiClient api;
  final LocalDatabase? local;
  final String? ownerKey;
  final DateTime Function() _clock;

  static const cacheKey = 'p0.list';

  SyncMetaRepository? get _meta => local == null || ownerKey == null
      ? null
      : SyncMetaRepository(local!, ownerKey!);

  static (List<P0Summary>, int) _parse(List<Object?> rows) {
    final items = [for (final e in rows) ?P0Summary.tryParse(e)];
    return (items, rows.length - items.length);
  }

  @override
  Future<P0Page> page({int page = 1}) async {
    try {
      final result = await api.get(
        'p0',
        token: _token,
        query: {'page': '$page'},
        parse: (data) => data is List ? data : throw const ApiFormatException(),
      );
      final current = (result.meta['page'] as num?)?.toInt() ?? page;
      final last = (result.meta['last_page'] as num?)?.toInt() ?? current;
      final (items, skipped) = _parse(result.data);
      if (page == 1) await _save([for (final p0 in items) p0.raw]);
      return P0Page(
        items: items,
        page: current,
        lastPage: last < current ? current : last,
        skipped: skipped,
      );
    } on Object catch (e) {
      final error = _errorFrom(e);
      if (!error.offline || page != 1) throw error;
      final cached = await _load();
      if (cached == null) throw error;
      final (items, skipped) = _parse(cached.$1);
      return P0Page(
        items: items,
        page: 1,
        lastPage: 1,
        skipped: skipped,
        cachedAt: cached.$2,
      );
    }
  }

  /// Pesan server untuk 403 (mis. "Hanya akun tim POSKO yang dapat melihat
  /// P0.") lebih jelas daripada pesan umum.
  static WorkOrderReadError _errorFrom(Object e) {
    if (e is ApiHttpException && e.kind == ApiErrorKind.forbidden) {
      return WorkOrderReadError(e.message);
    }
    return readErrorFrom(e);
  }

  Future<void> _save(List<Map<String, dynamic>> rows) async {
    try {
      await _meta?.set(
        cacheKey,
        encodeSafeJson({'fetched_at': isoUtc(_clock()), 'items': rows}),
      );
    } on Object {
      // Cache hanya pelengkap.
    }
  }

  Future<(List<Object?>, DateTime)?> _load() async {
    try {
      final raw = await _meta?.get(cacheKey);
      if (raw == null) return null;
      final json = jsonDecode(raw) as Map<String, dynamic>;
      final at = parseIso(json['fetched_at']);
      final items = json['items'];
      if (at == null || items is! List) return null;
      return (items, at);
    } on Object {
      return null;
    }
  }
}

/// Progres P0 pada shift berjalan, dari daftar `/p0`.
///
/// P0 tidak punya target minimal dan tidak masuk kuota enam WO APKUK
/// (MOBILE_API_HANDOVER_V1D). Hanya WO `SELESAI` (sudah diverifikasi Admin)
/// dihitung selesai; `MENUNGGU_VERIFIKASI` belum.
class P0ShiftCount {
  const P0ShiftCount({
    required this.total,
    required this.active,
    required this.awaitingVerification,
    required this.done,
    this.notContinued = 0,
  });

  factory P0ShiftCount.of(
    List<P0Summary> items, {
    required String? operationalDate,
    required String? shiftCode,
  }) {
    final shiftItems = operationalDate == null || shiftCode == null
        ? const <P0Summary>[]
        : items
              .where(
                (p0) =>
                    p0.workDate == operationalDate && p0.shiftCode == shiftCode,
              )
              .toList();
    // WO P0 dibatalkan/diteruskan bukan pekerjaan yang dihitung selesai
    // maupun aktif; ditampilkan terpisah.
    final inShift = shiftItems
        .where((p0) => p0.stage != 'TIDAK_DILANJUTKAN')
        .toList();
    int count(bool Function(P0Summary) test) => inShift.where(test).length;
    return P0ShiftCount(
      total: inShift.length,
      active: count((p0) => p0.stage == 'AKTIF'),
      awaitingVerification: count((p0) => p0.stage == 'MENUNGGU_VERIFIKASI'),
      done: count((p0) => p0.workOrderStatus == 'SELESAI'),
      notContinued: shiftItems.length - inShift.length,
    );
  }

  final int total;
  final int active;
  final int awaitingVerification;
  final int done;

  /// WO P0 shift ini yang dibatalkan atau diteruskan.
  final int notContinued;
}

/// Kelompok daftar P0 di layar.
enum P0Filter {
  active('Aktif'),
  verification('Verifikasi'),
  done('Selesai'),
  all('Semua');

  const P0Filter(this.label);

  final String label;

  bool matches(P0Summary p0) => switch (this) {
    P0Filter.active => p0.stage == 'AKTIF',
    P0Filter.verification => p0.stage == 'MENUNGGU_VERIFIKASI',
    P0Filter.done => p0.stage == 'SELESAI' || p0.stage == 'TIDAK_DILANJUTKAN',
    P0Filter.all => true,
  };
}

/// WO P0 awal untuk membuka Detail WO bersama sebelum `GET /work-orders/{id}`
/// selesai dimuat. Semua isinya dari respons `/p0`; detail server lalu
/// menggantikannya (status, target, jenis laporan, riwayat).
WorkOrderItem workOrderFromP0(P0Summary p0) => WorkOrderItem(
  id: p0.workOrderId,
  code: p0.workOrderCode.isEmpty ? p0.code : p0.workOrderCode,
  status: WoStatus.fromApi(p0.workOrderStatus),
  workType: 'P0',
  teamType: 'POSKO',
  targetLabel: p0.description.isEmpty ? p0.code : p0.description,
  feeder: p0.feeder.isEmpty ? '-' : p0.feeder,
  section: p0.section.isEmpty ? '-' : p0.section,
  workDate: p0.workDate,
  shiftCode: p0.shiftCode,
  p0Code: p0.code,
  p0SessionCode: p0.sessionCode.isEmpty ? null : p0.sessionCode,
  p0SourceType: p0.sourceType.isEmpty ? null : p0.sourceType,
);
