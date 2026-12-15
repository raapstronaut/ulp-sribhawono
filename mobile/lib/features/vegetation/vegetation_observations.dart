import 'dart:async';

import 'package:flutter/material.dart';

import 'package:mobile/app/app_scope.dart';
import 'package:mobile/app/session_gate.dart';
import 'package:mobile/core/api/api_client.dart';
import 'package:mobile/core/theme/app_colors.dart';
import 'package:mobile/core/theme/app_text.dart';
import 'package:mobile/core/theme/app_theme.dart';
import 'package:mobile/core/time/wib_format.dart';
import 'package:mobile/features/auth/data/field_auth.dart';
import 'package:mobile/shared/widgets/load_state.dart';
import 'package:mobile/shared/widgets/subpage_app_bar.dart';

/// Status validasi satu observasi. Hanya `TERVALIDASI` yang boleh dibaca
/// sebagai kondisi acuan; "diterima server" bukan "tervalidasi".
enum ObservationValidation {
  belum('BELUM_TERVALIDASI', 'Belum tervalidasi'),
  valid('TERVALIDASI', 'Tervalidasi'),
  tidakSah('TIDAK_SAH', 'Tidak sah (ditolak/perlu koreksi)'),
  diganti('DIGANTI', 'Digantikan laporan lain');

  const ObservationValidation(this.code, this.label);
  final String code;
  final String label;

  static ObservationValidation? fromApi(Object? value) {
    for (final v in values) {
      if (v.code == value) return v;
    }
    return null;
  }
}

/// Satu catatan kondisi vegetasi aktual (bukan penilaian risiko PLN).
class VegetationObservation {
  const VegetationObservation({
    required this.id,
    required this.idPohon,
    required this.source,
    this.observedAt,
    this.actionType,
    this.conditionNote,
    this.distanceValue,
    this.distanceUnit,
    this.workOrderCode,
    this.findingCode,
    this.validation,
    this.validationRaw,
    this.validationLabel,
  });

  static VegetationObservation? tryParse(Object? value) {
    if (value is! Map) return null;
    final id = value['id']?.toString();
    if (id == null || id.isEmpty) return null;
    String? text(String key) {
      final v = value[key]?.toString().trim();
      return v == null || v.isEmpty ? null : v;
    }

    return VegetationObservation(
      id: id,
      idPohon: text('id_pohon') ?? '',
      source: text('source') ?? '',
      observedAt: DateTime.tryParse(text('observed_at') ?? ''),
      actionType: text('action_type'),
      conditionNote: text('condition_note'),
      distanceValue: text('distance_value'),
      distanceUnit: text('distance_unit'),
      workOrderCode: text('work_order_code'),
      findingCode: text('finding_code'),
      validation: ObservationValidation.fromApi(value['validation_state']),
      validationRaw: text('validation_state'),
      validationLabel: text('validation_label'),
    );
  }

  final String id;
  final String idPohon;

  /// `ROW_LAPORAN` atau `INSPEKSI`. Bukan tingkat risiko.
  final String source;
  final DateTime? observedAt;
  final String? actionType;
  final String? conditionNote;
  final String? distanceValue;
  final String? distanceUnit;
  final String? workOrderCode;
  final String? findingCode;
  final ObservationValidation? validation;
  final String? validationRaw;
  final String? validationLabel;

  bool get isReference => validation == ObservationValidation.valid;

  String get sourceLabel => switch (source) {
    'ROW_LAPORAN' => 'Laporan ROW',
    'INSPEKSI' => 'Temuan inspeksi',
    _ => source.isEmpty ? 'Sumber tidak tercatat' : source,
  };

  String get validationText =>
      validationLabel ??
      validation?.label ??
      validationRaw ??
      'Tidak diketahui';

  /// Jarak mentah + satuan, mis. `2.500 M`; null bila tidak tercatat.
  String? get distanceText => distanceValue == null
      ? null
      : '$distanceValue ${distanceUnit ?? ''}'.trim();
}

class VegetationObservationPage {
  const VegetationObservationPage({
    required this.items,
    required this.available,
    this.note,
  });

  final List<VegetationObservation> items;

  /// `meta.available=false`: skema WP-05 belum ada di server.
  final bool available;
  final String? note;
}

/// `GET /vegetation/{idPohon}/observations` (ROW dan INSPEKSI; baca saja).
class VegetationApi {
  const VegetationApi({required this.api, required this.token});

  final ApiClient api;
  final String token;

  Future<VegetationObservationPage> observations(String idPohon) async {
    final response = await api.get(
      'vegetation/${Uri.encodeComponent(idPohon.trim())}/observations',
      token: token,
      parse: asJsonList,
    );
    return VegetationObservationPage(
      items: [
        for (final row in response.data) ?VegetationObservation.tryParse(row),
      ],
      available: response.meta['available'] != false,
      note: response.meta['note']?.toString(),
    );
  }
}

/// Riwayat kondisi vegetasi per ID POHON. Aplikasi tidak menilai risiko,
/// batas aman, atau tanggal bahaya; hanya menampilkan catatan aktual.
class VegetationObservationsScreen extends StatefulWidget {
  const VegetationObservationsScreen({
    super.key,
    required this.session,
    this.initialIdPohon = '',
    this.api,
  });

  final FieldSession session;
  final String initialIdPohon;
  final VegetationApi? api;

  @override
  State<VegetationObservationsScreen> createState() =>
      _VegetationObservationsScreenState();
}

class _VegetationObservationsScreenState
    extends State<VegetationObservationsScreen> {
  late final VegetationApi _api =
      widget.api ??
      VegetationApi(
        api: AppScope.of(context).fieldApi,
        token: widget.session.token,
      );
  late final _id = TextEditingController(text: widget.initialIdPohon);
  VegetationObservationPage? _page;
  bool _loading = false;
  String? _error;

  @override
  void dispose() {
    _id.dispose();
    super.dispose();
  }

  Future<void> _search() async {
    final id = _id.text.trim();
    if (id.isEmpty) {
      setState(() => _error = 'Isi ID POHON terlebih dahulu.');
      return;
    }
    setState(() {
      _loading = true;
      _error = null;
    });
    try {
      final page = await _api.observations(id);
      if (mounted) setState(() => _page = page);
    } on ApiHttpException catch (e) {
      if (e.kind == ApiErrorKind.unauthorized ||
          e.kind == ApiErrorKind.accountDisabled) {
        if (!mounted) return;
        await endSessionAndShowLogin(context, e.message);
        return;
      }
      if (mounted) {
        setState(
          () => _error = e.kind == ApiErrorKind.forbidden
              ? 'Riwayat vegetasi hanya untuk akun ROW dan INSPEKSI.'
              : e.message,
        );
      }
    } on ApiException catch (e) {
      if (mounted) setState(() => _error = e.message);
    } finally {
      if (mounted) setState(() => _loading = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final page = _page;
    return Scaffold(
      appBar: const SubpageAppBar(
        title: 'Riwayat vegetasi',
        subtitle: 'Kondisi aktual per ID POHON',
        backTooltip: 'Kembali',
      ),
      body: ListView(
        padding: const EdgeInsets.all(AppSizes.screenPadding),
        children: [
          Row(
            children: [
              Expanded(
                child: TextField(
                  key: const ValueKey('vegetation_id_input'),
                  controller: _id,
                  textInputAction: TextInputAction.search,
                  onSubmitted: (_) => _search(),
                  decoration: const InputDecoration(
                    labelText: 'ID POHON',
                    border: OutlineInputBorder(),
                  ),
                ),
              ),
              const SizedBox(width: 8),
              FilledButton(
                onPressed: _loading ? null : _search,
                child: const Text('Cari'),
              ),
            ],
          ),
          const SizedBox(height: 12),
          if (_loading) const LoadingCard('Memuat riwayat...'),
          if (_error != null) ErrorCard(message: _error!, onRetry: _search),
          if (page != null && !_loading) ...[
            if (!page.available)
              const Text(
                'Riwayat vegetasi belum tersedia di server.',
                style: AppText.body,
              )
            else if (page.items.isEmpty)
              const Text(
                'Belum ada observasi untuk ID POHON ini.',
                style: AppText.body,
              )
            else
              for (final o in page.items) _ObservationTile(observation: o),
            const SizedBox(height: 8),
            Text(
              page.note ??
                  'Kondisi aktual tercatat, bukan penilaian risiko PLN.',
              style: AppText.caption,
            ),
          ],
        ],
      ),
    );
  }
}

class _ObservationTile extends StatelessWidget {
  const _ObservationTile({required this.observation});

  final VegetationObservation observation;

  @override
  Widget build(BuildContext context) {
    final o = observation;
    final when = o.observedAt == null
        ? null
        : parseApiTime(o.observedAt!.toIso8601String());
    return Container(
      margin: const EdgeInsets.only(bottom: 10),
      padding: const EdgeInsets.all(14),
      decoration: BoxDecoration(
        color: AppColors.surface,
        borderRadius: BorderRadius.circular(AppSizes.radiusCard),
        border: Border.all(
          color: o.isReference ? AppColors.progressDone : AppColors.border,
        ),
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Text(
            [
              o.sourceLabel,
              if (o.actionType != null) o.actionType!,
              if (when != null) '${formatWibDateTime(when)} WIB',
            ].join(' · '),
            style: AppText.label,
          ),
          const SizedBox(height: 4),
          Text(
            o.isReference
                ? 'Tervalidasi (dapat dibaca sebagai kondisi acuan)'
                : 'Bukan kondisi acuan: ${o.validationText}',
            style: AppText.caption.copyWith(
              color: o.isReference
                  ? AppColors.progressDone
                  : AppColors.syncWaitingText,
              fontWeight: FontWeight.w700,
            ),
          ),
          if (o.conditionNote != null) ...[
            const SizedBox(height: 6),
            Text(o.conditionNote!, style: AppText.body),
          ],
          if (o.distanceText != null)
            Text('Jarak ukur: ${o.distanceText}', style: AppText.body),
          if (o.workOrderCode != null || o.findingCode != null)
            Text(
              [?o.workOrderCode, ?o.findingCode].join(' · '),
              style: AppText.caption,
            ),
        ],
      ),
    );
  }
}
