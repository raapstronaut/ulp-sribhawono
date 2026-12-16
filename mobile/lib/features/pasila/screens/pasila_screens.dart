import 'dart:async';

import 'package:flutter/material.dart';

import 'package:mobile/core/features/feature_capabilities.dart';
import 'package:mobile/shared/widgets/feature_notice.dart';

import 'package:mobile/app/app_scope.dart';
import 'package:mobile/app/session_gate.dart';
import 'package:mobile/core/location/geo_point.dart';
import 'package:mobile/core/location/maps_launcher.dart';
import 'package:mobile/core/storage/outbox_repository.dart';
import 'package:mobile/core/theme/app_colors.dart';
import 'package:mobile/core/theme/app_text.dart';
import 'package:mobile/core/theme/app_theme.dart';
import 'package:mobile/core/time/wib_format.dart';
import 'package:mobile/features/auth/data/field_auth.dart';
import 'package:mobile/features/pasila/data/pasila_api.dart';
import 'package:mobile/features/posko/data/p0_field.dart';
import 'package:mobile/features/posko/home/p0_field_forms.dart';
import 'package:mobile/features/pasila/data/pasila_submitter.dart';
import 'package:mobile/features/pasila/screens/pasila_forms.dart';
import 'package:mobile/features/sync/screens/sync_queue_screen.dart';
import 'package:mobile/features/work_orders/data/work_order_read_api.dart';
import 'package:mobile/shared/widgets/load_state.dart';
import 'package:mobile/shared/widgets/subpage_app_bar.dart';

DateTime _wib(DateTime t) => t.toUtc().add(const Duration(hours: 7));

String _shiftLabel(PasilaSession s) =>
    'Shift ${s.shiftCode} · ${s.operationalDate.isEmpty ? '-' : formatDateLabel(s.operationalDate)}';

/// Tab PASILA (POSKO): daftar sesi dari server, terbaru dulu. Sesi dibuat
/// server di awal shift; aplikasi tidak pernah membuat sesi.
class PasilaScreen extends StatefulWidget {
  const PasilaScreen({super.key, required this.session});

  final FieldSession session;

  @override
  State<PasilaScreen> createState() => _PasilaScreenState();
}

class _PasilaScreenState extends State<PasilaScreen> {
  late final _services = AppScope.of(context);
  late final PasilaSource _source = _services.pasilaFor(widget.session);
  List<PasilaSession> _sessions = const [];
  int _page = 0;
  int _lastPage = 1;
  DateTime? _cachedAt;
  bool _loading = true;
  bool _loadingMore = false;
  String? _error;

  @override
  void initState() {
    super.initState();
    _load();
  }

  Future<bool> _endIfInvalid(Object e) async {
    final error = readErrorFrom(e);
    if (error.sessionInvalid && mounted) {
      await endSessionAndShowLogin(context, error.message);
      return true;
    }
    return false;
  }

  Future<void> _load() async {
    setState(() {
      _loading = true;
      _error = null;
    });
    try {
      final page = await _source.sessions();
      if (!mounted) return;
      setState(() {
        _sessions = page.sessions;
        _page = page.page;
        _lastPage = page.lastPage;
        _cachedAt = page.cachedAt;
      });
    } on Object catch (e) {
      if (await _endIfInvalid(e)) return;
      if (mounted) setState(() => _error = readErrorFrom(e).message);
    } finally {
      if (mounted) setState(() => _loading = false);
    }
  }

  Future<void> _loadMore() async {
    setState(() => _loadingMore = true);
    try {
      final page = await _source.sessions(page: _page + 1);
      if (!mounted) return;
      final seen = {for (final s in _sessions) s.id};
      setState(() {
        _sessions = [
          ..._sessions,
          ...page.sessions.where((s) => !seen.contains(s.id)),
        ];
        _page = page.page;
        _lastPage = page.lastPage;
      });
    } on Object catch (e) {
      if (await _endIfInvalid(e) || !mounted) return;
      ScaffoldMessenger.of(context)
          .showSnackBar(SnackBar(content: Text(readErrorFrom(e).message)));
    } finally {
      if (mounted) setState(() => _loadingMore = false);
    }
  }

  Future<void> _open(PasilaSession s) async {
    await Navigator.of(context).push(
      MaterialPageRoute<void>(
        builder: (_) => PasilaSessionScreen(
          session: widget.session,
          sessionId: s.id,
          source: _source,
        ),
      ),
    );
    if (mounted) unawaited(_load());
  }

  @override
  Widget build(BuildContext context) {
    final current = _sessions.where((s) => s.isCurrent).firstOrNull;
    return Scaffold(
      appBar: const SubpageAppBar(
        title: 'PASILA',
        subtitle: 'Patroli Posko per shift',
      ),
      body: RefreshIndicator(
        onRefresh: _load,
        child: ListView(
          padding: const EdgeInsets.all(AppSizes.screenPadding),
          children: [
            if (_cachedAt != null) ...[
              InfoBox(
                'Offline · daftar tersimpan di HP, diunduh '
                '${formatWibDateTime(_wib(_cachedAt!))} WIB.',
                warning: true,
              ),
              const SizedBox(height: 12),
            ],
            if (_loading && _sessions.isEmpty)
              const LoadingCard('Memuat sesi PASILA...')
            else if (_error != null)
              ErrorCard(message: _error!, onRetry: _load)
            else ...[
              if (current == null) ...[
                const InfoBox(
                  'Sesi PASILA shift ini belum dibuat server. Sesi dibuat '
                  'otomatis di awal shift.',
                ),
                const SizedBox(height: 12),
              ],
              if (_sessions.isEmpty)
                Text(
                  'Belum ada sesi PASILA untuk Posko ini.',
                  style: AppText.body.copyWith(color: AppColors.textSecondary),
                ),
              for (final s in _sessions) ...[
                _SessionCard(session: s, onTap: () => _open(s)),
                const SizedBox(height: 10),
              ],
              if (_cachedAt == null && _page < _lastPage)
                OutlinedButton(
                  onPressed: _loadingMore ? null : _loadMore,
                  child: Text(
                    _loadingMore ? 'Memuat...' : 'Muat sesi sebelumnya',
                  ),
                ),
            ],
          ],
        ),
      ),
    );
  }
}

class _SessionCard extends StatelessWidget {
  const _SessionCard({required this.session, required this.onTap});

  final PasilaSession session;
  final VoidCallback onTap;

  @override
  Widget build(BuildContext context) {
    final s = session;
    final radius = BorderRadius.circular(AppSizes.radiusCard);
    return Material(
      color: AppColors.surface,
      shape: RoundedRectangleBorder(
        borderRadius: radius,
        side: s.isCurrent
            ? const BorderSide(color: AppColors.primary, width: 2)
            : const BorderSide(color: AppColors.border),
      ),
      child: InkWell(
        borderRadius: radius,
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
                      _shiftLabel(s),
                      style: AppText.label.copyWith(fontSize: 16),
                    ),
                  ),
                  if (s.isCurrent)
                    const _Chip('Shift berjalan', AppColors.primary),
                  const SizedBox(width: 6),
                  _Chip(
                    s.isClosed ? 'Ditutup' : 'Dibuka',
                    s.isClosed ? AppColors.progressDone : AppColors.textLabel,
                  ),
                ],
              ),
              const SizedBox(height: 4),
              Text(
                s.section?.label ?? 'Section menunggu penentuan Admin',
                style: AppText.body.copyWith(color: AppColors.textSecondary),
              ),
              Text(
                [
                  s.patrolStatus.label,
                  if (s.findingCount > 0) '${s.findingCount} temuan',
                ].join(' · '),
                style: AppText.caption,
              ),
              if (s.readiness case final r? when !r.ready)
                Padding(
                  padding: const EdgeInsets.only(top: 4),
                  child: Text(
                    '${r.title}: ${r.reason}',
                    style: AppText.caption.copyWith(
                      color: AppColors.syncWaitingText,
                      fontWeight: FontWeight.w600,
                    ),
                  ),
                ),
              Text(
                s.code,
                style: AppText.caption.copyWith(color: AppColors.textMuted),
              ),
            ],
          ),
        ),
      ),
    );
  }
}

/// Kesiapan PASILA dari server. Aplikasi tidak menghitung kelayakan; kode
/// dan alasan dibaca apa adanya dan tidak memberi izin membuka PASILA.
class PasilaReadinessCard extends StatelessWidget {
  const PasilaReadinessCard({super.key, required this.readiness});

  final PasilaReadiness readiness;

  @override
  Widget build(BuildContext context) {
    final r = readiness;
    final lines = [
      if (r.reason.isNotEmpty) r.reason,
      if (r.blockingWorkOrders.isNotEmpty)
        'Pekerjaan yang masih menghalangi: ${r.blockingWorkOrders.join(', ')}.',
      if (r.forwardedCount > 0)
        '${r.forwardedCount} WO diteruskan ke tim lain (bukan selesai fisik).',
    ];
    return InfoBox(
      '${r.title} · ${r.code}${lines.isEmpty ? '' : '\n${lines.join('\n')}'}',
      warning: !r.ready,
    );
  }
}

class _Chip extends StatelessWidget {
  const _Chip(this.label, this.color);

  final String label;
  final Color color;

  @override
  Widget build(BuildContext context) => Container(
    padding: const EdgeInsets.symmetric(horizontal: 8, vertical: 3),
    decoration: BoxDecoration(
      color: color.withValues(alpha: 0.12),
      borderRadius: BorderRadius.circular(6),
    ),
    child: Text(
      label,
      style: AppText.caption.copyWith(
        color: color,
        fontWeight: FontWeight.w700,
      ),
    ),
  );
}

/// Detail sesi: Section, status patroli (nihil hanya bila dilaporkan),
/// histori temuan, kiriman yang belum tersinkron, penutupan + peringatan
/// server, dan aksi temuan / nihil / tutup.
class PasilaSessionScreen extends StatefulWidget {
  const PasilaSessionScreen({
    super.key,
    required this.session,
    required this.sessionId,
    required this.source,
    this.openUrl = openExternally,
    this.clock,
  });

  final FieldSession session;
  final String sessionId;
  final PasilaSource source;
  final OpenUrl openUrl;
  final DateTime Function()? clock;

  @override
  State<PasilaSessionScreen> createState() => _PasilaSessionScreenState();
}

class _PasilaSessionScreenState extends State<PasilaSessionScreen> {
  late final _services = AppScope.of(context);
  PasilaSessionDetail? _detail;
  PasilaPending _pending = const PasilaPending();
  bool _loading = true;
  String? _error;

  @override
  void initState() {
    super.initState();
    _services.sync.addListener(_onSync);
    _load();
  }

  @override
  void dispose() {
    _services.sync.removeListener(_onSync);
    super.dispose();
  }

  void _onSync() {
    final sync = _services.sync;
    if (sync.running) return;
    if ((sync.lastReport?.synced ?? 0) > 0) {
      unawaited(_load());
    } else {
      unawaited(_loadPending());
    }
  }

  Future<void> _loadPending() async {
    try {
      final pending = await _services.pasilaSubmitter.pending(
        widget.session.accountKey,
        widget.sessionId,
      );
      if (mounted) setState(() => _pending = pending);
    } on Object {
      // Antrean tidak terbaca: tampilan tetap dari server.
    }
  }

  Future<void> _load() async {
    setState(() {
      _loading = true;
      _error = null;
    });
    unawaited(_loadPending());
    try {
      final detail = await widget.source.detail(widget.sessionId);
      if (mounted) setState(() => _detail = detail);
    } on Object catch (e) {
      final error = readErrorFrom(e);
      if (error.sessionInvalid && mounted) {
        await endSessionAndShowLogin(context, error.message);
        return;
      }
      if (mounted) setState(() => _error = error.message);
    } finally {
      if (mounted) setState(() => _loading = false);
    }
  }

  void _message(String text) => ScaffoldMessenger.of(context)
    ..hideCurrentSnackBar()
    ..showSnackBar(SnackBar(content: Text(text)));

  Future<void> _openForm(Widget form) async {
    await Navigator.of(context)
        .push(MaterialPageRoute<void>(builder: (_) => form));
    if (mounted) await _loadPending();
  }

  Future<void> _navigate(double lat, double lng) async {
    final opened = await openInGoogleMaps(
      GeoPoint(lat, lng),
      openUrl: widget.openUrl,
    );
    if (!opened && mounted) _message('Google Maps tidak dapat dibuka');
  }

  void _openQueue() => Navigator.of(context).push(
    MaterialPageRoute<void>(
      builder: (_) => SyncQueueScreen(ownerKey: widget.session.accountKey),
    ),
  );

  @override
  Widget build(BuildContext context) {
    final detail = _detail;
    final actions = detail == null ? null : PasilaActions.of(detail, _pending);
    return Scaffold(
      appBar: SubpageAppBar(
        title: 'Sesi PASILA',
        subtitle: detail?.session.code ?? '',
        backTooltip: 'Kembali ke daftar PASILA',
      ),
      body: RefreshIndicator(
        onRefresh: _load,
        child: ListView(
          padding: const EdgeInsets.all(AppSizes.screenPadding),
          children: [
            if (detail == null && _loading)
              const LoadingCard('Memuat sesi PASILA...')
            else if (detail == null)
              ErrorCard(
                message: _error ?? 'Sesi tidak tersedia.',
                onRetry: _load,
              )
            else ...[
              if (detail.cachedAt != null) ...[
                InfoBox(
                  'Offline · data sesi tersimpan di HP, diunduh '
                  '${formatWibDateTime(_wib(detail.cachedAt!))} WIB.',
                  warning: true,
                ),
                const SizedBox(height: 12),
              ] else if (_error != null) ...[
                InfoBox(_error!, warning: true),
                const SizedBox(height: 12),
              ],
              _SummaryCard(detail: detail),
              const SizedBox(height: 12),
              if (detail.session.readiness case final readiness?) ...[
                PasilaReadinessCard(readiness: readiness),
                const SizedBox(height: 12),
              ],
              if (detail.session.closure != null ||
                  _pending.closeWarnings.isNotEmpty) ...[
                _ClosureCard(
                  closure: detail.session.closure,
                  warnings: _pending.closeWarnings,
                ),
                const SizedBox(height: 12),
              ],
              if (detail.nilReport != null) ...[
                _NilCard(nil: detail.nilReport!),
                const SizedBox(height: 12),
              ],
              if (!detail.session.isClosed) ...[
                OutlinedButton.icon(
                  key: const ValueKey('create_p0_from_session'),
                  onPressed:
                      widget.session.features.reasonFor(Feature.fieldP0) != null
                      ? null
                      : () => _openForm(
                          P0CreateScreen(
                            session: widget.session,
                            source: P0OriginType.pasilaSession,
                            sourceId: detail.session.id,
                            sourceLabel: detail.session.code,
                            groupKey: pasilaGroupKey(detail.session.id),
                            defaultSection: detail.session.section?.section,
                          ),
                        ),
                  icon: const Icon(Icons.priority_high_rounded, size: 20),
                  label: const Text('Buat P0 dari sesi ini'),
                ),
                if (widget.session.features.reasonFor(Feature.fieldP0) !=
                    null) ...[
                  const SizedBox(height: 8),
                  FeatureNotice(
                    widget.session.features.reasonFor(Feature.fieldP0)!,
                    title: 'P0 lapangan belum aktif',
                  ),
                ],
                const SizedBox(height: 12),
              ],
              _FindingsCard(
                detail: detail,
                pending: _pending.entries,
                onNavigate: _navigate,
                onOpenQueue: _openQueue,
              ),
            ],
          ],
        ),
      ),
      bottomNavigationBar: detail == null || actions == null
          ? null
          : _ActionBar(
              onFinding: () => _openForm(
                PasilaFindingScreen(
                  session: widget.session,
                  detail: detail,
                  clock: widget.clock,
                ),
              ),
              onNil: actions.canReportNil
                  ? () => _openForm(
                      PasilaNilScreen(
                        session: widget.session,
                        detail: detail,
                        clock: widget.clock,
                      ),
                    )
                  : () => _message(actions.nilBlocked!),
              onClose: actions.canClose
                  ? () => _openForm(
                      PasilaCloseScreen(
                        session: widget.session,
                        detail: detail,
                        clock: widget.clock,
                      ),
                    )
                  : () => _message(actions.closeBlocked!),
              nilEnabled: actions.canReportNil,
              closeEnabled: actions.canClose,
            ),
    );
  }
}

class _Card extends StatelessWidget {
  const _Card({required this.child});

  final Widget child;

  @override
  Widget build(BuildContext context) => Container(
    width: double.infinity,
    padding: const EdgeInsets.all(16),
    decoration: BoxDecoration(
      color: AppColors.surface,
      borderRadius: BorderRadius.circular(AppSizes.radiusCard),
      border: Border.all(color: AppColors.border),
    ),
    child: child,
  );
}

class _SummaryCard extends StatelessWidget {
  const _SummaryCard({required this.detail});

  final PasilaSessionDetail detail;

  @override
  Widget build(BuildContext context) {
    final s = detail.session;
    return _Card(
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Row(
            children: [
              Expanded(child: Text(_shiftLabel(s), style: AppText.titleSmall)),
              _Chip(
                s.isClosed ? 'Ditutup' : 'Dibuka',
                s.isClosed ? AppColors.progressDone : AppColors.textLabel,
              ),
            ],
          ),
          const SizedBox(height: 10),
          Text('SECTION PATROLI', style: AppText.overline),
          Text(
            s.section?.label ?? 'Belum ditentukan',
            style: AppText.body.copyWith(fontWeight: FontWeight.w700),
          ),
          Text(s.sectionStatusLabel, style: AppText.caption),
          if (detail.sections.length > 1)
            Text(
              'Temuan boleh di Section lain milik Posko '
              '(${detail.sections.length} Section).',
              style: AppText.caption,
            ),
          const SizedBox(height: 10),
          Text('STATUS PATROLI', style: AppText.overline),
          Text(
            s.patrolStatus.label,
            style: AppText.body.copyWith(fontWeight: FontWeight.w700),
          ),
          if (s.patrolStatus == PatrolStatus.belumAdaLaporan)
            Text(
              'Belum ada temuan maupun laporan nihil yang diterima server. '
              'Daftar temuan kosong bukan berarti nihil.',
              style: AppText.caption,
            ),
          const SizedBox(height: 10),
          Text(
            'Koordinat wilayah patroli belum dikirim server; navigasi '
            'tersedia per titik temuan.',
            style: AppText.caption.copyWith(color: AppColors.textMuted),
          ),
        ],
      ),
    );
  }
}

class _ClosureCard extends StatelessWidget {
  const _ClosureCard({required this.closure, required this.warnings});

  final PasilaClosure? closure;
  final Map<String, String> warnings;

  @override
  Widget build(BuildContext context) {
    final c = closure;
    return _Card(
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Text('PENUTUPAN SESI', style: AppText.overline),
          if (c != null) ...[
            Text(
              c.outcome == 'NIHIL' ? 'Ditutup · nihil' : 'Ditutup · ada temuan',
              style: AppText.body.copyWith(fontWeight: FontWeight.w700),
            ),
            if (c.occurredAt != null)
              Text(
                'Waktu penutupan ${formatWibDateTime(_wib(c.occurredAt!))} WIB',
                style: AppText.caption,
              ),
            for (final flag in c.flags)
              Text(
                '• ${PasilaClosure.flagLabels[flag] ?? flag}',
                style: AppText.caption.copyWith(color: AppColors.danger),
              ),
          ],
          if (warnings.isNotEmpty) ...[
            const SizedBox(height: 8),
            Text(
              'Peringatan dari server (penutupan tetap sah):',
              style: AppText.caption.copyWith(fontWeight: FontWeight.w700),
            ),
            for (final w in warnings.values)
              Text(
                '• $w',
                style: AppText.caption.copyWith(
                  color: AppColors.syncWaitingText,
                ),
              ),
          ],
        ],
      ),
    );
  }
}

class _NilCard extends StatelessWidget {
  const _NilCard({required this.nil});

  final PasilaNilRecord nil;

  @override
  Widget build(BuildContext context) => _Card(
    child: Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        Text('LAPORAN NIHIL', style: AppText.overline),
        Text(
          nil.isActive ? 'Aktif' : 'Digantikan temuan',
          style: AppText.body.copyWith(
            fontWeight: FontWeight.w700,
            color: nil.isActive ? null : AppColors.danger,
          ),
        ),
        Text(nil.note, style: AppText.caption),
        if (nil.occurredAt != null)
          Text(
            [
              '${formatWibDateTime(_wib(nil.occurredAt!))} WIB',
              ...nil.personnel,
            ].join(' · '),
            style: AppText.caption,
          ),
      ],
    ),
  );
}

class _FindingsCard extends StatelessWidget {
  const _FindingsCard({
    required this.detail,
    required this.pending,
    required this.onNavigate,
    required this.onOpenQueue,
  });

  final PasilaSessionDetail detail;
  final List<OutboxEntry> pending;
  final void Function(double lat, double lng) onNavigate;
  final VoidCallback onOpenQueue;

  static const _pendingLabels = {
    pasilaFindingKind: 'Temuan',
    pasilaNilKind: 'Laporan nihil',
    pasilaCloseKind: 'Penutupan sesi',
  };

  @override
  Widget build(BuildContext context) {
    return _Card(
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Text('HISTORI TEMUAN', style: AppText.overline),
          for (final e in pending) ...[
            const SizedBox(height: 10),
            Row(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Expanded(
                  child: Text(
                    [
                      _pendingLabels[e.kind] ?? e.kind,
                      if (e.kind == pasilaFindingKind)
                        detail.findingCodes[e.payload['finding_code']] ??
                            '${e.payload['finding_code']}',
                    ].join(': '),
                    style: AppText.body.copyWith(fontWeight: FontWeight.w700),
                  ),
                ),
                _Chip(
                  e.state.submissionStatus == SubmissionStatus.failed
                      ? 'Gagal terkirim'
                      : 'Belum terkirim',
                  e.state.submissionStatus == SubmissionStatus.failed
                      ? AppColors.danger
                      : AppColors.syncWaitingText,
                ),
              ],
            ),
            Text(
              e.lastError ?? 'Tersimpan di HP, dikirim otomatis.',
              style: AppText.caption,
            ),
            TextButton(
              onPressed: onOpenQueue,
              child: const Text('Lihat antrean'),
            ),
          ],
          if (detail.findings.isEmpty && pending.isEmpty) ...[
            const SizedBox(height: 10),
            Text(
              'Belum ada temuan yang diterima server.',
              style: AppText.body.copyWith(color: AppColors.textSecondary),
            ),
          ],
          for (final f in detail.findings) ...[
            const SizedBox(height: 10),
            Text(
              '#${f.sequence} ${detail.findingCodes[f.findingCode] ?? f.findingCode}',
              style: AppText.body.copyWith(fontWeight: FontWeight.w700),
            ),
            Text(f.description, style: AppText.caption),
            Text(
              [
                ?f.section,
                ?f.assetLabel,
                if (f.occurredAt != null)
                  '${formatWibDateTime(_wib(f.occurredAt!))} WIB',
                '${f.photoCount} foto',
                ...f.personnel,
              ].join(' · '),
              style: AppText.caption,
            ),
            if (f.latitude != null && f.longitude != null)
              TextButton.icon(
                onPressed: () => onNavigate(f.latitude!, f.longitude!),
                icon: const Icon(Icons.navigation_outlined, size: 18),
                label: const Text('Navigasi ke titik'),
              ),
          ],
        ],
      ),
    );
  }
}

class _ActionBar extends StatelessWidget {
  const _ActionBar({
    required this.onFinding,
    required this.onNil,
    required this.onClose,
    required this.nilEnabled,
    required this.closeEnabled,
  });

  final VoidCallback onFinding;

  /// Selalu bisa ditekan: bila tidak diizinkan, menjelaskan alasannya.
  final VoidCallback onNil;
  final VoidCallback onClose;
  final bool nilEnabled;
  final bool closeEnabled;

  @override
  Widget build(BuildContext context) {
    ButtonStyle muted(bool enabled) => OutlinedButton.styleFrom(
      foregroundColor: enabled ? AppColors.textLabel : AppColors.textMuted,
    );
    return Container(
      decoration: const BoxDecoration(
        color: AppColors.surface,
        border: Border(top: BorderSide(color: AppColors.border)),
      ),
      child: SafeArea(
        top: false,
        child: Padding(
          padding: const EdgeInsets.fromLTRB(
            AppSizes.screenPadding,
            12,
            AppSizes.screenPadding,
            16,
          ),
          child: Column(
            mainAxisSize: MainAxisSize.min,
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              FilledButton.icon(
                onPressed: onFinding,
                icon: const Icon(Icons.add_location_alt_outlined, size: 20),
                label: const Text('Tambah temuan'),
              ),
              const SizedBox(height: 10),
              Row(
                children: [
                  Expanded(
                    child: OutlinedButton(
                      onPressed: onNil,
                      style: muted(nilEnabled),
                      child: const Text('Laporan nihil'),
                    ),
                  ),
                  const SizedBox(width: 10),
                  Expanded(
                    child: OutlinedButton(
                      onPressed: onClose,
                      style: muted(closeEnabled),
                      child: const Text('Tutup sesi'),
                    ),
                  ),
                ],
              ),
            ],
          ),
        ),
      ),
    );
  }
}
