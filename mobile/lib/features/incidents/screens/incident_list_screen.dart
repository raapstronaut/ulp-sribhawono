import 'dart:async';

import 'package:flutter/material.dart';

import 'package:mobile/core/features/feature_capabilities.dart';
import 'package:mobile/shared/widgets/feature_notice.dart';

import 'package:mobile/app/app_scope.dart';
import 'package:mobile/app/session_gate.dart';
import 'package:mobile/core/api/api_client.dart';
import 'package:mobile/core/storage/outbox_repository.dart';
import 'package:mobile/core/theme/app_colors.dart';
import 'package:mobile/core/theme/app_text.dart';
import 'package:mobile/core/theme/app_theme.dart';
import 'package:mobile/core/time/wib_format.dart';
import 'package:mobile/features/auth/data/field_auth.dart';
import 'package:mobile/features/incidents/data/incident_api.dart';
import 'package:mobile/features/incidents/data/incident_list_cache.dart';
import 'package:mobile/features/incidents/data/incident_models.dart';
import 'package:mobile/features/incidents/screens/incident_detail_screen.dart';
import 'package:mobile/features/incidents/screens/incident_form_screen.dart';
import 'package:mobile/features/pasila/screens/pasila_forms.dart' show InfoBox;
import 'package:mobile/features/sync/screens/sync_queue_screen.dart';
import 'package:mobile/shared/widgets/load_state.dart';
import 'package:mobile/shared/widgets/subpage_app_bar.dart';

/// Daftar Laporan Gangguan POSKO. Berdiri sendiri: tidak bergantung pada WO
/// atau sesi PASILA. Daftar server hanya dibaca; pembuatan dan pembaruan
/// lewat outbox.
class IncidentListScreen extends StatefulWidget {
  const IncidentListScreen({super.key, required this.session, this.api});

  final FieldSession session;

  /// API palsu untuk tes; bawaan memakai klien lapangan.
  final IncidentApi? api;

  @override
  State<IncidentListScreen> createState() => _IncidentListScreenState();
}

class _IncidentListScreenState extends State<IncidentListScreen> {
  late final IncidentApi _api =
      widget.api ??
      IncidentApi(
        api: AppScope.of(context).fieldApi,
        token: widget.session.token,
      );
  IncidentRecovery? _filter;
  List<IncidentReport> _items = const [];
  List<OutboxEntry> _pending = const [];
  bool _loading = true;
  bool _available = true;
  String? _error;

  /// Terisi bila daftar berasal dari cache HP (server tidak terjangkau).
  DateTime? _cachedAt;
  int _skipped = 0;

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
    final services = AppScope.of(context);
    try {
      _pending = await services.incidentSubmitter.pending(
        widget.session.accountKey,
      );
    } on Object {
      _pending = const [];
    }
    final cache = IncidentListCache(
      services.localStoreFor(widget.session.accountKey).syncMeta,
      teamId: widget.session.teamId?.toString(),
    );
    try {
      final page = await _api.list(recovery: _filter);
      if (!mounted) return;
      setState(() {
        _items = page.items;
        _available = page.available;
        _skipped = page.skipped;
        _cachedAt = null;
      });
      if (page.available) {
        try {
          await cache.save(_filter, page.rows, fetchedAt: DateTime.now());
        } on Object {
          // Cache hanya pelengkap.
        }
      }
    } on ApiHttpException catch (e) {
      if (e.kind == ApiErrorKind.unauthorized ||
          e.kind == ApiErrorKind.accountDisabled) {
        if (!mounted) return;
        await endSessionAndShowLogin(context, e.message);
        return;
      }
      if (mounted) setState(() => _error = incidentErrorMessage(e));
    } on ApiException catch (e) {
      final offline = e is ApiTimeoutException || e is ApiConnectionException;
      final cached = offline ? await cache.load(_filter) : null;
      if (mounted) {
        setState(() {
          if (cached != null) {
            _items = cached.items;
            _available = true;
            _skipped = 0;
            _cachedAt = cached.fetchedAt;
          } else {
            _error = offline
                ? 'Tidak dapat memuat daftar dari server (offline). Laporan '
                      'yang Anda buat tetap tersimpan di HP.'
                : incidentErrorMessage(e);
          }
        });
      }
    } finally {
      if (mounted) setState(() => _loading = false);
    }
  }

  Future<void> _create() async {
    final sent = await Navigator.of(context).push<bool>(
      MaterialPageRoute(
        builder: (_) => IncidentFormScreen(session: widget.session),
      ),
    );
    if (sent == true) await _load();
  }

  Future<void> _open(IncidentReport report) async {
    await Navigator.of(context).push<void>(
      MaterialPageRoute(
        builder: (_) => IncidentDetailScreen(
          session: widget.session,
          initial: report,
          api: widget.api,
        ),
      ),
    );
    if (mounted) await _load();
  }

  void _openQueue() => Navigator.of(context).push<void>(
    MaterialPageRoute(
      builder: (_) => SyncQueueScreen(ownerKey: widget.session.accountKey),
    ),
  );

  /// Alasan pelaporan belum tersedia (bootstrap `features`); null = boleh.
  String? get _reportingReason =>
      widget.session.features.reasonFor(Feature.incidentReporting);

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: SubpageAppBar(
        title: 'Laporan Gangguan',
        subtitle: widget.session.teamName,
      ),
      floatingActionButton: FloatingActionButton.extended(
        key: const ValueKey('incident_create_fab'),
        onPressed: _reportingReason == null ? _create : null,
        icon: const Icon(Icons.add_rounded),
        label: const Text('Lapor gangguan'),
      ),
      body: RefreshIndicator(
        onRefresh: _load,
        child: ListView(
          padding: const EdgeInsets.fromLTRB(
            AppSizes.screenPadding,
            AppSizes.screenPadding,
            AppSizes.screenPadding,
            96,
          ),
          children: [
            if (_reportingReason != null) ...[
              FeatureNotice(
                _reportingReason!,
                title: 'Pelaporan gangguan belum aktif',
              ),
              const SizedBox(height: 12),
            ],
            Wrap(
              spacing: 8,
              children: [
                ChoiceChip(
                  label: const Text('Semua'),
                  selected: _filter == null,
                  onSelected: (_) {
                    setState(() => _filter = null);
                    unawaited(_load());
                  },
                ),
                for (final status in IncidentRecovery.values)
                  ChoiceChip(
                    label: Text(status.label),
                    selected: _filter == status,
                    onSelected: (_) {
                      setState(() => _filter = status);
                      unawaited(_load());
                    },
                  ),
              ],
            ),
            const SizedBox(height: 12),
            if (_cachedAt != null) ...[
              InfoBox(
                'Offline · daftar tersimpan di HP, diunduh '
                '${formatWibDateTime(_cachedAt!.toUtc().add(const Duration(hours: 7)))} '
                'WIB. Status terbaru bisa berbeda.',
              ),
              const SizedBox(height: 12),
            ],
            if (_pending.isNotEmpty) ...[
              _PendingCard(count: _pending.length, onOpen: _openQueue),
              const SizedBox(height: 12),
            ],
            if (_loading)
              const LoadingCard('Memuat laporan gangguan...')
            else if (_error != null)
              ErrorCard(message: _error!, onRetry: _load)
            else if (!_available)
              const InfoBox(
                'Modul Laporan Gangguan belum tersedia di server '
                '(migrasi belum diterapkan). Anda tetap dapat menyimpan '
                'laporan; terkirim otomatis setelah server siap.',
                warning: true,
              )
            else if (_items.isEmpty)
              const InfoBox(
                'Belum ada laporan gangguan untuk filter ini. Ketuk '
                '"Lapor gangguan" untuk membuat laporan baru.',
              )
            else
              for (final report in _items) ...[
                _IncidentTile(report: report, onTap: () => _open(report)),
                const SizedBox(height: 10),
              ],
            if (_skipped > 0)
              Text(
                '$_skipped baris dari server tidak lengkap dan tidak ditampilkan.',
                style: AppText.caption,
              ),
          ],
        ),
      ),
    );
  }
}

class _PendingCard extends StatelessWidget {
  const _PendingCard({required this.count, required this.onOpen});

  final int count;
  final VoidCallback onOpen;

  @override
  Widget build(BuildContext context) {
    return Material(
      color: AppColors.syncWaitingBackground,
      borderRadius: BorderRadius.circular(AppSizes.radiusCard),
      child: ListTile(
        onTap: onOpen,
        leading: const Icon(
          Icons.cloud_upload_outlined,
          color: AppColors.syncWaitingIcon,
        ),
        title: Text(
          '$count kiriman gangguan belum diterima server',
          style: AppText.label.copyWith(color: AppColors.syncWaitingText),
        ),
        subtitle: const Text('Ketuk untuk melihat antrean kirim'),
        trailing: const Icon(Icons.chevron_right_rounded),
      ),
    );
  }
}

/// Dua lencana terpisah: pemulihan dan validasi TL.
class IncidentStatusBadges extends StatelessWidget {
  const IncidentStatusBadges({super.key, required this.report});

  final IncidentReport report;

  @override
  Widget build(BuildContext context) {
    Widget badge(String text, Color bg, Color fg) => Container(
      padding: const EdgeInsets.symmetric(horizontal: 8, vertical: 4),
      decoration: BoxDecoration(
        color: bg,
        borderRadius: BorderRadius.circular(6),
      ),
      child: Text(
        text,
        style: AppText.caption.copyWith(color: fg, fontWeight: FontWeight.w700),
      ),
    );

    final recovered = report.isRecovered;
    final (vb, vf) = switch (report.validation) {
      IncidentValidation.disetujui => (
        const Color(0xFFDCFCE7),
        const Color(0xFF166534),
      ),
      IncidentValidation.ditolak => (const Color(0xFFFEE2E2), AppColors.danger),
      IncidentValidation.perluKoreksi => (
        AppColors.syncWaitingBackground,
        AppColors.syncWaitingText,
      ),
      _ => (const Color(0xFFEDE9FE), const Color(0xFF5B21B6)),
    };
    return Wrap(
      spacing: 6,
      runSpacing: 6,
      children: [
        badge(
          report.recoveryLabel,
          recovered ? AppColors.primarySoft : const Color(0xFFFFEDD5),
          recovered ? AppColors.primary : const Color(0xFF9A3412),
        ),
        badge(report.validationText, vb, vf),
      ],
    );
  }
}

class _IncidentTile extends StatelessWidget {
  const _IncidentTile({required this.report, required this.onTap});

  final IncidentReport report;
  final VoidCallback onTap;

  @override
  Widget build(BuildContext context) {
    final occurred = report.occurredAt == null
        ? null
        : parseApiTime(report.occurredAt!.toIso8601String());
    return Material(
      color: AppColors.surface,
      borderRadius: BorderRadius.circular(AppSizes.radiusCard),
      child: InkWell(
        borderRadius: BorderRadius.circular(AppSizes.radiusCard),
        onTap: onTap,
        child: Container(
          padding: const EdgeInsets.all(14),
          decoration: BoxDecoration(
            borderRadius: BorderRadius.circular(AppSizes.radiusCard),
            border: Border.all(color: AppColors.border),
          ),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Text(report.code, style: AppText.label),
              const SizedBox(height: 2),
              Text(
                [
                  if (report.penyulang != null) report.penyulang!,
                  if (occurred != null) '${formatWibDateTime(occurred)} WIB',
                  if (report.durationMinutes != null)
                    '${report.durationMinutes} menit',
                ].join(' · '),
                style: AppText.caption,
              ),
              const SizedBox(height: 8),
              IncidentStatusBadges(report: report),
            ],
          ),
        ),
      ),
    );
  }
}
