import 'dart:async';

import 'package:flutter/material.dart';

import 'package:mobile/app/app_scope.dart';
import 'package:mobile/app/session_gate.dart';
import 'package:mobile/core/api/api_client.dart';
import 'package:mobile/core/features/feature_capabilities.dart';
import 'package:mobile/core/theme/app_colors.dart';
import 'package:mobile/core/theme/app_text.dart';
import 'package:mobile/core/theme/app_theme.dart';
import 'package:mobile/core/time/wib_format.dart';
import 'package:mobile/features/auth/data/field_auth.dart';
import 'package:mobile/features/inspection/data/inspection_models.dart';
import 'package:mobile/features/inspection/inspection_api.dart';
import 'package:mobile/features/vegetation/vegetation_observations.dart';
import 'package:mobile/shared/widgets/feature_notice.dart';
import 'package:mobile/shared/widgets/load_state.dart';
import 'package:mobile/shared/widgets/subpage_app_bar.dart';

(Color, Color) _validationColors(String? status) => switch (status) {
  FindingValidation.needsCorrection ||
  'PERLU_KOREKSI' => (const Color(0xFFFFEDD5), const Color(0xFF9A3412)),
  FindingValidation.approved => (
    const Color(0xFFDCFCE7),
    const Color(0xFF166534),
  ),
  FindingValidation.rejected => (const Color(0xFFFEE2E2), AppColors.danger),
  _ => (AppColors.primarySoft, AppColors.primary),
};

String _visited(String? value) {
  final wib = parseApiTime(value);
  return wib == null ? (value ?? '-') : '${formatWibDateTime(wib)} WIB';
}

class _Pill extends StatelessWidget {
  const _Pill(this.label, this.colors, {super.key});

  final String label;
  final (Color, Color) colors;

  @override
  Widget build(BuildContext context) => Container(
    padding: const EdgeInsets.symmetric(horizontal: 8, vertical: 3),
    decoration: BoxDecoration(
      color: colors.$1,
      borderRadius: BorderRadius.circular(6),
    ),
    child: Text(
      label,
      style: AppText.caption.copyWith(
        color: colors.$2,
        fontWeight: FontWeight.w700,
      ),
    ),
  );
}

/// Riwayat kunjungan INSPEKSI: status penerimaan, validasi TL, dan tindak
/// lanjut ditampilkan terpisah (WP-09A B3).
class InspectionHistoryScreen extends StatefulWidget {
  const InspectionHistoryScreen({super.key, required this.session, this.api});

  final FieldSession session;

  /// Tes.
  final InspectionApi? api;

  @override
  State<InspectionHistoryScreen> createState() =>
      _InspectionHistoryScreenState();
}

class _InspectionHistoryScreenState extends State<InspectionHistoryScreen> {
  final List<InspectionSummary> _items = [];
  bool _loading = false;
  bool _loadingMore = false;
  String? _error;
  int _page = 1;
  int _lastPage = 1;
  DateTime? _loadedAt;

  InspectionApi get _api =>
      widget.api ??
      InspectionApi(
        api: AppScope.of(context).fieldApi,
        token: widget.session.token,
      );

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addPostFrameCallback((_) => _load());
  }

  Future<void> _load({bool more = false}) async {
    if (_loading || _loadingMore) return;
    final page = more ? _page + 1 : 1;
    setState(() {
      if (more) {
        _loadingMore = true;
      } else {
        _loading = true;
        _error = null;
      }
    });
    try {
      final result = await _api.history(page: page);
      if (!mounted) return;
      final parsed = [
        for (final e in result.data) ?InspectionSummary.tryParse(e),
      ];
      final last = result.meta['last_page'];
      setState(() {
        if (!more) _items.clear();
        _items.addAll(parsed);
        _page = page;
        _lastPage = last is num ? last.toInt() : page;
        _loadedAt = DateTime.now();
        _error = null;
      });
    } on ApiHttpException catch (e) {
      if (e.kind == ApiErrorKind.unauthorized ||
          e.kind == ApiErrorKind.accountDisabled) {
        if (mounted) await endSessionAndShowLogin(context, e.message);
        return;
      }
      if (mounted) setState(() => _error = e.message);
    } on ApiException catch (e) {
      if (mounted) setState(() => _error = e.message);
    } finally {
      if (mounted) {
        setState(() {
          _loading = false;
          _loadingMore = false;
        });
      }
    }
  }

  Future<void> _open(InspectionSummary item) async {
    await Navigator.of(context).push<void>(
      MaterialPageRoute(
        builder: (_) => InspectionDetailScreen(
          session: widget.session,
          summary: item,
          api: widget.api,
        ),
      ),
    );
    if (mounted) unawaited(_load());
  }

  @override
  Widget build(BuildContext context) {
    final vegReason = widget.session.features.reasonFor(
      Feature.vegetationObservation,
    );
    return Scaffold(
      appBar: SubpageAppBar(
        title: 'Histori inspeksi',
        subtitle: widget.session.teamName,
      ),
      body: RefreshIndicator(
        onRefresh: _load,
        child: ListView(
          padding: const EdgeInsets.all(AppSizes.screenPadding),
          children: [
            OutlinedButton.icon(
              key: const ValueKey('inspection_vegetation_history'),
              onPressed: () => Navigator.of(context).push<void>(
                MaterialPageRoute(
                  builder: (_) =>
                      VegetationObservationsScreen(session: widget.session),
                ),
              ),
              icon: const Icon(Icons.history_rounded, size: 20),
              label: const Text('Riwayat vegetasi per ID POHON'),
            ),
            if (vegReason != null) ...[
              const SizedBox(height: 8),
              FeatureNotice(vegReason, title: 'Observasi vegetasi'),
            ],
            const SizedBox(height: 12),
            if (_loading && _items.isEmpty)
              const LoadingCard('Memuat histori inspeksi...')
            else if (_error != null && _items.isEmpty)
              ErrorCard(message: _error!, onRetry: _load)
            else if (_items.isEmpty)
              Padding(
                padding: const EdgeInsets.symmetric(vertical: 32),
                child: Center(
                  child: Text(
                    'Belum ada kunjungan inspeksi.',
                    style: AppText.body,
                  ),
                ),
              )
            else ...[
              if (_error != null) ...[
                ErrorCard(message: _error!, onRetry: _load),
                const SizedBox(height: 12),
              ],
              for (final item in _items) ...[
                _VisitCard(item: item, onTap: () => _open(item)),
                const SizedBox(height: 10),
              ],
              if (_page < _lastPage)
                Center(
                  child: TextButton(
                    key: const ValueKey('inspection_more'),
                    onPressed: _loadingMore ? null : () => _load(more: true),
                    child: Text(
                      _loadingMore ? 'Memuat...' : 'Muat lebih banyak',
                    ),
                  ),
                ),
              if (_loadedAt != null)
                Padding(
                  padding: const EdgeInsets.only(top: 4),
                  child: Text(
                    'Diperbarui ${formatWibDateTime(_loadedAt!.toUtc().add(const Duration(hours: 7)))} WIB',
                    style: AppText.caption,
                    textAlign: TextAlign.center,
                  ),
                ),
            ],
          ],
        ),
      ),
    );
  }
}

class _VisitCard extends StatelessWidget {
  const _VisitCard({required this.item, required this.onTap});

  final InspectionSummary item;
  final VoidCallback onTap;

  @override
  Widget build(BuildContext context) {
    final summary = item.validationSummary;
    return Material(
      color: AppColors.surface,
      borderRadius: BorderRadius.circular(AppSizes.radiusCard),
      child: InkWell(
        key: ValueKey('visit_${item.id}'),
        borderRadius: BorderRadius.circular(AppSizes.radiusCard),
        onTap: onTap,
        child: Padding(
          padding: const EdgeInsets.all(14),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Row(
                children: [
                  Expanded(
                    child: Text(
                      item.code,
                      style: AppText.body.copyWith(fontWeight: FontWeight.w700),
                    ),
                  ),
                  const Icon(Icons.chevron_right_rounded),
                ],
              ),
              Text(_visited(item.visitedAt), style: AppText.caption),
              const SizedBox(height: 8),
              Wrap(
                spacing: 6,
                runSpacing: 6,
                children: [
                  if (item.submissionStatus == 'DITERIMA')
                    const _Pill('Diterima server', (
                      Color(0xFFF1F5F9),
                      Color(0xFF334155),
                    )),
                  if (summary != null)
                    _Pill(
                      validationSummaryLabel(summary),
                      _validationColors(summary),
                      key: ValueKey('summary_${item.id}'),
                    ),
                ],
              ),
              const SizedBox(height: 6),
              Text(
                '${item.findingCount} temuan'
                '${item.byStatus == null ? '' : ' · ${_counts(item.byStatus!)}'}',
                style: AppText.caption,
              ),
              if (item.findingsWithFollowUp != null && item.findingCount > 0)
                Text(
                  'Tindak lanjut: ${item.findingsWithFollowUp} temuan sudah '
                  'punya WO',
                  style: AppText.caption,
                ),
              if (!item.hasValidationInfo)
                Text(
                  'Status validasi belum tersedia dari server.',
                  style: AppText.caption,
                ),
            ],
          ),
        ),
      ),
    );
  }

  static String _counts(Map<String, int> by) => [
    for (final s in FindingValidation.all)
      if ((by[s] ?? 0) > 0)
        '${by[s]} ${FindingValidation.label(s).toLowerCase()}',
  ].join(', ');
}

/// Detail satu kunjungan: temuan, status validasi, catatan koreksi TL, dan
/// tindak lanjut. Hanya baca.
class InspectionDetailScreen extends StatefulWidget {
  const InspectionDetailScreen({
    super.key,
    required this.session,
    required this.summary,
    this.api,
  });

  final FieldSession session;
  final InspectionSummary summary;
  final InspectionApi? api;

  @override
  State<InspectionDetailScreen> createState() => _InspectionDetailScreenState();
}

class _InspectionDetailScreenState extends State<InspectionDetailScreen> {
  InspectionDetail? _detail;
  bool _loading = true;
  String? _error;

  InspectionApi get _api =>
      widget.api ??
      InspectionApi(
        api: AppScope.of(context).fieldApi,
        token: widget.session.token,
      );

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addPostFrameCallback((_) => _load());
  }

  Future<void> _load() async {
    setState(() {
      _loading = true;
      _error = null;
    });
    try {
      final detail = await _api.detail(widget.summary.id);
      if (mounted) setState(() => _detail = detail);
    } on ApiHttpException catch (e) {
      if (e.kind == ApiErrorKind.unauthorized ||
          e.kind == ApiErrorKind.accountDisabled) {
        if (mounted) await endSessionAndShowLogin(context, e.message);
        return;
      }
      if (mounted) {
        setState(
          () => _error = e.kind == ApiErrorKind.notFound
              ? 'Kunjungan tidak tersedia untuk akun ini.'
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
    final summary = _detail?.summary ?? widget.summary;
    final findings = _detail?.findings ?? const <InspectionFinding>[];
    return Scaffold(
      appBar: SubpageAppBar(
        title: 'Detail inspeksi',
        subtitle: summary.code,
        backTooltip: 'Kembali',
      ),
      body: RefreshIndicator(
        onRefresh: _load,
        child: ListView(
          padding: const EdgeInsets.all(AppSizes.screenPadding),
          children: [
            _StatusBlock(summary: summary, detail: _detail),
            const SizedBox(height: 14),
            if (_loading && _detail == null)
              const LoadingCard('Memuat temuan...')
            else if (_error != null)
              ErrorCard(message: _error!, onRetry: _load)
            else if (findings.isEmpty)
              Text('Kunjungan ini tanpa temuan.', style: AppText.body)
            else
              for (final (i, f) in findings.indexed) ...[
                _FindingCard(index: i, finding: f),
                const SizedBox(height: 10),
              ],
            if (findings.any((f) => f.needsCorrection)) ...[
              const SizedBox(height: 4),
              const FeatureNotice(
                'Koreksi temuan dilakukan sesuai arahan TL. Aplikasi ini '
                'belum dapat mengirim koreksi temuan dari petugas; hubungi TL '
                'atau Admin untuk tindak lanjut.',
                title: 'Perlu koreksi',
              ),
            ],
          ],
        ),
      ),
    );
  }
}

class _StatusBlock extends StatelessWidget {
  const _StatusBlock({required this.summary, this.detail});

  final InspectionSummary summary;
  final InspectionDetail? detail;

  @override
  Widget build(BuildContext context) {
    final hint = validationSummaryHint(summary.validationSummary);
    return Container(
      padding: const EdgeInsets.all(16),
      decoration: BoxDecoration(
        color: AppColors.surface,
        borderRadius: BorderRadius.circular(AppSizes.radiusCard),
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Text(_visited(summary.visitedAt), style: AppText.caption),
          if (detail?.sectionName != null)
            Text('Section: ${detail!.sectionName}', style: AppText.caption),
          const SizedBox(height: 10),
          Text('STATUS PENERIMAAN', style: AppText.overline),
          const SizedBox(height: 4),
          Text(
            summary.submissionStatus == 'DITERIMA'
                ? 'Diterima server (kunjungan tercatat)'
                : 'Belum tersedia',
            style: AppText.body,
          ),
          const SizedBox(height: 10),
          Text('STATUS VALIDASI TL', style: AppText.overline),
          const SizedBox(height: 4),
          Row(
            children: [
              _Pill(
                validationSummaryLabel(summary.validationSummary),
                _validationColors(summary.validationSummary),
                key: const ValueKey('detail_summary'),
              ),
            ],
          ),
          if (hint != null) ...[
            const SizedBox(height: 4),
            Text(hint, style: AppText.caption),
          ],
          if (summary.findingsWithFollowUp != null) ...[
            const SizedBox(height: 10),
            Text('TINDAK LANJUT', style: AppText.overline),
            const SizedBox(height: 4),
            Text(
              '${summary.findingsWithFollowUp} dari ${summary.findingCount} '
              'temuan sudah punya WO tindak lanjut',
              style: AppText.body,
            ),
          ],
        ],
      ),
    );
  }
}

class _FindingCard extends StatelessWidget {
  const _FindingCard({required this.index, required this.finding});

  final int index;
  final InspectionFinding finding;

  @override
  Widget build(BuildContext context) {
    final colors = _validationColors(finding.validationStatus);
    return Container(
      key: ValueKey('finding_${finding.id}'),
      padding: const EdgeInsets.all(14),
      decoration: BoxDecoration(
        color: AppColors.surface,
        borderRadius: BorderRadius.circular(AppSizes.radiusCard),
        border: finding.needsCorrection
            ? Border.all(color: const Color(0xFF9A3412), width: 1.5)
            : null,
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Row(
            children: [
              Expanded(
                child: Text(
                  'Temuan ${index + 1} · ${finding.findingCode}',
                  style: AppText.body.copyWith(fontWeight: FontWeight.w700),
                ),
              ),
              _Pill(finding.statusLabel, colors),
            ],
          ),
          const SizedBox(height: 6),
          Text(finding.description, style: AppText.body),
          if (finding.assetLabel != null)
            Text('Aset: ${finding.assetLabel}', style: AppText.caption),
          Text(
            [
              '${finding.photoCount} foto',
              if (finding.suggestedTeamType != null)
                'Rekomendasi ${finding.suggestedTeamType}',
            ].join(' · '),
            style: AppText.caption,
          ),
          if (finding.validationNote != null) ...[
            const SizedBox(height: 8),
            Container(
              key: ValueKey('note_${finding.id}'),
              width: double.infinity,
              padding: const EdgeInsets.all(10),
              decoration: BoxDecoration(
                color: colors.$1,
                borderRadius: BorderRadius.circular(AppSizes.radiusControl),
              ),
              child: Text(
                'Catatan TL: ${finding.validationNote}',
                style: AppText.caption.copyWith(color: colors.$2),
              ),
            ),
          ],
          if (finding.validatedAt != null)
            Text(
              'Diputuskan ${_visited(finding.validatedAt)}',
              style: AppText.caption,
            ),
          const SizedBox(height: 6),
          Text(
            finding.hasFollowUp
                ? 'Tindak lanjut: sudah punya WO'
                : 'Tindak lanjut: belum ada WO',
            style: AppText.caption.copyWith(fontWeight: FontWeight.w600),
          ),
        ],
      ),
    );
  }
}
