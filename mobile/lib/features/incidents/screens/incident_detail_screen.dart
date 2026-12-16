import 'dart:async';

import 'package:flutter/material.dart';

import 'package:mobile/core/features/feature_capabilities.dart';
import 'package:mobile/shared/widgets/feature_notice.dart';
import 'package:mobile/shared/widgets/server_photos.dart';

import 'package:mobile/app/app_scope.dart';
import 'package:mobile/app/session_gate.dart';
import 'package:mobile/core/api/api_client.dart';
import 'package:mobile/core/theme/app_colors.dart';
import 'package:mobile/core/theme/app_text.dart';
import 'package:mobile/core/theme/app_theme.dart';
import 'package:mobile/core/time/wib_format.dart';
import 'package:mobile/features/auth/data/field_auth.dart';
import 'package:mobile/features/incidents/data/incident_api.dart';
import 'package:mobile/features/incidents/data/incident_models.dart';
import 'package:mobile/features/incidents/screens/incident_form_screen.dart';
import 'package:mobile/features/incidents/screens/incident_list_screen.dart';
import 'package:mobile/features/pasila/screens/pasila_forms.dart' show InfoBox;
import 'package:mobile/shared/widgets/load_state.dart';
import 'package:mobile/shared/widgets/subpage_app_bar.dart';

/// Detail laporan gangguan: status pemulihan dan status validasi TL
/// ditampilkan terpisah. Tidak ada tombol yang mengubah status validasi;
/// itu wewenang TL Teknik di Web Admin.
class IncidentDetailScreen extends StatefulWidget {
  const IncidentDetailScreen({
    super.key,
    required this.session,
    required this.initial,
    this.api,
  });

  final FieldSession session;
  final IncidentReport initial;
  final IncidentApi? api;

  @override
  State<IncidentDetailScreen> createState() => _IncidentDetailScreenState();
}

class _IncidentDetailScreenState extends State<IncidentDetailScreen> {
  late final IncidentApi _api =
      widget.api ??
      IncidentApi(
        api: AppScope.of(context).fieldApi,
        token: widget.session.token,
      );
  late IncidentReport _report = widget.initial;
  bool _loading = true;
  String? _error;

  @override
  void initState() {
    super.initState();
    unawaited(_load());
  }

  Future<void> _load() async {
    setState(() {
      _loading = true;
      _error = null;
    });
    try {
      final detail = await _api.detail(widget.initial.id);
      if (mounted) setState(() => _report = detail);
    } on ApiHttpException catch (e) {
      if (e.kind == ApiErrorKind.unauthorized ||
          e.kind == ApiErrorKind.accountDisabled) {
        if (!mounted) return;
        await endSessionAndShowLogin(context, e.message);
        return;
      }
      if (mounted) setState(() => _error = incidentErrorMessage(e));
    } on ApiException catch (e) {
      if (mounted) {
        setState(
          () => _error =
              'Detail terbaru belum dapat dimuat (${e.message}). Data di '
              'bawah adalah ringkasan terakhir.',
        );
      }
    } finally {
      if (mounted) setState(() => _loading = false);
    }
  }

  String? get _reportingReason =>
      widget.session.features.reasonFor(Feature.incidentReporting);

  Future<void> _open(IncidentFormMode mode) async {
    final sent = await Navigator.of(context).push<bool>(
      MaterialPageRoute(
        builder: (_) => IncidentFormScreen(
          session: widget.session,
          mode: mode,
          report: _report,
        ),
      ),
    );
    if (sent == true && mounted) await _load();
  }

  String _when(DateTime? t) => t == null
      ? '-'
      : '${formatWibDateTime(parseApiTime(t.toIso8601String())!)} WIB';

  Widget _row(String label, String? value) {
    if (value == null || value.isEmpty) return const SizedBox.shrink();
    return Padding(
      padding: const EdgeInsets.only(bottom: 8),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Text(label, style: AppText.caption),
          Text(value, style: AppText.body),
        ],
      ),
    );
  }

  @override
  Widget build(BuildContext context) {
    final r = _report;
    return Scaffold(
      appBar: SubpageAppBar(
        title: r.code,
        subtitle: 'Laporan gangguan',
        backTooltip: 'Kembali ke daftar',
      ),
      body: RefreshIndicator(
        onRefresh: _load,
        child: ListView(
          padding: const EdgeInsets.all(AppSizes.screenPadding),
          children: [
            IncidentStatusBadges(report: r),
            const SizedBox(height: 8),
            Text(
              'Pulih belum tentu sudah divalidasi TL. Diterima server bukan '
              'berarti tervalidasi.',
              style: AppText.caption,
            ),
            const SizedBox(height: 12),
            if (r.validation == IncidentValidation.perluKoreksi) ...[
              InfoBox(
                'TL meminta koreksi.'
                '${r.validationNote == null ? '' : ' Catatan: ${r.validationNote}'}',
                warning: true,
              ),
              const SizedBox(height: 12),
            ],
            if (r.validation == IncidentValidation.ditolak) ...[
              InfoBox(
                'Laporan ditolak TL.'
                '${r.validationNote == null ? '' : ' Alasan: ${r.validationNote}'}',
                warning: true,
              ),
              const SizedBox(height: 12),
            ],
            if (_loading) const LoadingCard('Memuat detail...'),
            if (_error != null) ...[
              ErrorCard(message: _error!, onRetry: _load),
              const SizedBox(height: 12),
            ],
            Container(
              padding: const EdgeInsets.all(16),
              decoration: BoxDecoration(
                color: AppColors.surface,
                borderRadius: BorderRadius.circular(AppSizes.radiusCard),
                border: Border.all(color: AppColors.border),
              ),
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  _row('Penyulang', r.penyulang),
                  _row('Waktu kejadian', _when(r.occurredAt)),
                  _row(
                    'Waktu pulih',
                    r.recoveredAt == null
                        ? 'Belum pulih'
                        : _when(r.recoveredAt),
                  ),
                  // Durasi dihitung server; aplikasi hanya menampilkan.
                  _row(
                    'Durasi (dari server)',
                    r.durationMinutes != null
                        ? '${r.durationMinutes} menit'
                        : null,
                  ),
                  _row('Uraian', r.description),
                  _row('Tindakan', r.actionsTaken),
                  _row('Penyebab', [?r.causeCode, ?r.causeNote].join(' · ')),
                  _row('Nomor tiang', r.noTiang),
                  _row('Aset / lokasi', r.assetLabel),
                  _row('Nomor APKT', r.apktNumber),
                  _row('Koordinat', r.point?.label),
                  _row('Diterima server', _when(r.receivedAt)),
                  if (r.mediaCount > 0)
                    _row('Foto', '${r.mediaCount} foto tersimpan di server'),
                ],
              ),
            ),
            if (r.history.isNotEmpty) ...[
              const SizedBox(height: 14),
              Text('Riwayat', style: AppText.label),
              const SizedBox(height: 6),
              for (final e in r.history)
                ListTile(
                  dense: true,
                  contentPadding: EdgeInsets.zero,
                  title: Text(e.label),
                  subtitle: Text(
                    [
                      if (e.createdAt != null) _when(e.createdAt),
                      if (e.note != null) e.note!,
                    ].join(' · '),
                  ),
                ),
            ],
            ServerPhotoStrip(
              photos: r.photos,
              token: widget.session.token,
              title: 'Foto laporan di server',
            ),
            const SizedBox(height: 16),
            if (_reportingReason != null &&
                (r.canReportRecovery || r.canCorrect)) ...[
              FeatureNotice(
                _reportingReason!,
                title: 'Pemulihan dan koreksi belum dapat dikirim',
              ),
              const SizedBox(height: 12),
            ],
            if (r.canReportRecovery)
              FilledButton.icon(
                onPressed: _reportingReason == null
                    ? () => _open(IncidentFormMode.recovery)
                    : null,
                icon: const Icon(Icons.power_rounded, size: 20),
                label: const Text('Laporkan pemulihan'),
              ),
            if (r.canCorrect) ...[
              const SizedBox(height: 8),
              OutlinedButton.icon(
                onPressed: _reportingReason == null
                    ? () => _open(IncidentFormMode.correction)
                    : null,
                icon: const Icon(Icons.edit_note_rounded, size: 20),
                label: const Text('Kirim koreksi'),
              ),
            ],
            const SizedBox(height: 24),
          ],
        ),
      ),
    );
  }
}
