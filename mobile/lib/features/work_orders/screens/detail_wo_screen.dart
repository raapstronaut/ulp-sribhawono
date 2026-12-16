import 'dart:async';

import 'package:flutter/material.dart';

import 'package:mobile/core/features/feature_capabilities.dart';
import 'package:mobile/shared/widgets/feature_notice.dart';
import 'package:flutter/services.dart';

import 'package:mobile/app/app_scope.dart';
import 'package:mobile/features/auth/data/field_auth.dart';
import 'package:mobile/core/storage/outbox_repository.dart';
import 'package:mobile/features/sync/screens/sync_queue_screen.dart';
import 'package:mobile/features/work_orders/data/work_order_actions.dart';
import 'package:mobile/features/work_orders/models/wo_relations.dart';
import 'package:mobile/features/work_orders/models/wo_request.dart';
import 'package:mobile/features/work_orders/screens/wo_request_screen.dart';

import 'package:mobile/core/location/maps_launcher.dart';
import 'package:mobile/core/time/wib_format.dart';
import 'package:mobile/features/work_orders/models/work_order.dart';
import 'package:mobile/features/work_orders/data/work_order_read_api.dart';
import 'package:mobile/features/work_orders/data/work_order_source.dart';
import 'package:mobile/core/theme/app_colors.dart';
import 'package:mobile/core/theme/app_text.dart';
import 'package:mobile/core/theme/app_theme.dart';
import 'package:mobile/shared/widgets/load_state.dart';
import 'package:mobile/shared/widgets/server_photos.dart';
import 'package:mobile/shared/widgets/subpage_app_bar.dart';
import 'package:mobile/shared/widgets/wo_status_chip.dart';
import 'package:mobile/app/session_gate.dart';
import 'package:mobile/features/posko/data/p0_field.dart';
import 'package:mobile/features/posko/home/p0_field_forms.dart';
import 'package:mobile/features/reports/screens/work_report_screen.dart';
import 'package:mobile/features/vegetation/vegetation_observations.dart';

/// Artboard desain "4 · Detail WO". Ringkasan langsung dari daftar,
/// riwayat dimuat dari `GET /work-orders/{id}`.
class DetailWoScreen extends StatefulWidget {
  const DetailWoScreen({
    super.key,
    required this.item,
    this.source,
    this.openUrl = openExternally,
    this.header,
  });

  final WorkOrderItem item;

  /// Konteks tambahan di bawah ringkasan, mis. kartu P0 (sesi PASILA dan
  /// sumber temuan). Pelaksanaan tetap memakai alur WO bersama.
  final Widget? header;

  /// Null = tampilkan [item] apa adanya tanpa memuat riwayat.
  final WorkOrderSource? source;
  final OpenUrl openUrl;

  @override
  State<DetailWoScreen> createState() => _DetailWoScreenState();
}

class _DetailWoScreenState extends State<DetailWoScreen> {
  late WorkOrderItem _item = widget.item;
  late bool _loading = widget.source != null;
  String? _error;

  late final AppServices _services = AppScope.of(context);

  /// Sesi login (untuk token mulai pekerjaan dan antrean akun).
  FieldSession? _session;

  /// Kiriman WO ini yang masih di HP.
  WoPendingWork _pending = const WoPendingWork();
  bool _starting = false;

  @override
  void initState() {
    super.initState();
    _services.sync.addListener(_onSync);
    if (widget.source != null) _load();
    _loadPending();
  }

  @override
  void dispose() {
    _services.sync.removeListener(_onSync);
    super.dispose();
  }

  Future<void> _loadPending() async {
    try {
      final session =
          _session ?? FieldSession.fromJson(await _services.sessions.read());
      if (session == null) return;
      final pending = await _services.workOrderStarter.pending(
        session.accountKey,
        _item.id,
      );
      if (!mounted) return;
      final hadPending = _pending.entries.length;
      setState(() {
        _session = session;
        _pending = pending;
      });
      // Kiriman baru diterima server: muat status terbaru dari server.
      if (pending.entries.length < hadPending && widget.source != null) {
        unawaited(_load());
      }
    } on Object {
      // Antrean tidak terbaca: aksi tetap mengikuti status server.
    }
  }

  void _onSync() {
    final sync = _services.sync;
    if (sync.running) return;
    _loadPending();
    // Ada kiriman yang diterima server: muat status terbaru dari server
    // (bisa terjadi sebelum layar ini sempat melihatnya di antrean).
    if ((sync.lastReport?.synced ?? 0) > 0 && widget.source != null) {
      unawaited(_load());
    }
  }

  Future<void> _start() async {
    final session = _session;
    if (session == null) {
      _showMessage('Sesi tidak ditemukan. Silakan login ulang.');
      return;
    }
    setState(() => _starting = true);
    final StartResult result;
    try {
      result = await _services.workOrderStarter.start(
        session: session,
        item: _item,
      );
    } on Object {
      if (mounted) setState(() => _starting = false);
      _showMessage('Mulai pekerjaan gagal disimpan. Coba lagi.');
      return;
    }
    if (!mounted) return;
    setState(() => _starting = false);
    switch (result) {
      case StartAccepted(:final item):
        // Status dari respons server, bukan diubah sendiri.
        setState(() => _item = item.copyWith(history: _item.history));
        _showMessage('Pekerjaan dimulai.');
        if (widget.source != null) unawaited(_load());
      case StartQueued():
        _showMessage(
          'Belum ada sinyal. Mulai pekerjaan tersimpan di HP dan dikirim '
          'otomatis.',
        );
        await _loadPending();
        unawaited(_services.sync.requestSync());
      case StartRejected(:final message):
        _showMessage(message);
        if (widget.source != null) unawaited(_load());
      case StartSessionInvalid(:final message):
        await endSessionAndShowLogin(context, message);
    }
  }

  Future<void> _load() async {
    setState(() {
      _loading = true;
      _error = null;
    });
    try {
      final fresh = await widget.source!.detail(widget.item);
      if (mounted) setState(() => _item = fresh);
    } on WorkOrderReadError catch (e) {
      if (e.sessionInvalid && mounted) {
        // Token tidak berlaku / akun nonaktif: akhiri sesi, kembali ke Login.
        await endSessionAndShowLogin(context, e.message);
        return;
      }
      if (mounted) setState(() => _error = e.message);
    } on Exception {
      if (mounted) setState(() => _error = 'Gagal memuat riwayat WO.');
    } finally {
      if (mounted) setState(() => _loading = false);
    }
  }

  /// Form reschedule, limpahan, atau kendala.
  Future<void> _openRequest(WoRequestKind kind) async {
    final session = _session;
    if (session == null) {
      _showMessage('Sesi tidak ditemukan. Silakan login ulang.');
      return;
    }
    await Navigator.of(context).push(
      MaterialPageRoute<void>(
        builder: (_) =>
            WoRequestScreen(item: _item, kind: kind, session: session),
      ),
    );
    // Pengajuan baru di antrean: aksi yang pasti ditolak disembunyikan.
    if (mounted) await _loadPending();
  }

  /// P0 lapangan dari WO harian: hanya WO APKUK POSKO yang sudah dimulai
  /// (server memeriksa ulang; fitur dapat belum aktif di server).
  bool _canCreateP0(WorkOrderItem item) =>
      _session?.role == FieldRole.posko &&
      item.isApkuk &&
      item.teamType == 'POSKO' &&
      (item.status == WoStatus.dikerjakan || _pending.start != null);

  String? get _p0Reason => _session?.features.reasonFor(Feature.fieldP0);

  Future<void> _openCreateP0() async {
    final session = _session;
    final item = _item;
    if (session == null) return;
    await Navigator.of(context).push<bool>(
      MaterialPageRoute(
        builder: (_) => P0CreateScreen(
          session: session,
          source: P0OriginType.workOrder,
          sourceId: item.id,
          sourceLabel: item.code,
          groupKey: woGroupKey(item.id),
          defaultSection: item.section == '-' ? null : item.section,
        ),
      ),
    );
    if (mounted) await _load();
  }

  /// Membuka WO induk/anak limpahan. Hanya dipanggil bila server menandai
  /// `accessible == true`; cakupan tim tetap diperiksa ulang oleh sumber data.
  Future<void> _openRelated(RelatedWorkOrder related) async {
    if (!related.accessible) return;
    final stub = WorkOrderItem(
      id: related.id,
      code: related.code,
      status: WoStatus.fromApi(related.status),
      workType: related.workType,
      teamType: related.teamType,
      targetLabel: related.code,
      feeder: '-',
      section: '-',
    );
    await Navigator.of(context).push(
      MaterialPageRoute<void>(
        builder: (_) => DetailWoScreen(item: stub, source: widget.source),
      ),
    );
    if (mounted && widget.source != null) unawaited(_load());
  }

  void _openQueue() {
    final session = _session;
    if (session == null) return;
    Navigator.of(context).push(
      MaterialPageRoute<void>(
        builder: (_) => SyncQueueScreen(ownerKey: session.accountKey),
      ),
    );
  }

  /// Form laporan sesuai jenis laporan (foto BEFORE/AFTER atau bukti).
  Future<void> _openReport(String reportType) async {
    await Navigator.of(context).push(
      MaterialPageRoute<void>(
        builder: (_) => WorkReportScreen(
          item: _item,
          reportType: reportType,
          ownerKey: _session?.accountKey,
        ),
      ),
    );
    // Laporan baru di antrean: sembunyikan aksi agar tidak ganda.
    if (mounted) await _loadPending();
  }

  void _showMessage(String message) {
    ScaffoldMessenger.of(context)
      ..hideCurrentSnackBar()
      ..showSnackBar(SnackBar(content: Text(message)));
  }

  Future<void> _openMaps() async {
    // Navigasi selalu ke koordinat TARGET pekerjaan, bukan posisi HP.
    final target = _item.targetLocation;
    if (target == null) {
      _showMessage('WO ini belum punya koordinat');
      return;
    }
    final messenger = ScaffoldMessenger.of(context);
    final opened = await openInGoogleMaps(
      target.point,
      openUrl: widget.openUrl,
    );

    if (!opened) {
      messenger
        ..hideCurrentSnackBar()
        ..showSnackBar(
          const SnackBar(content: Text('Google Maps tidak dapat dibuka')),
        );
    }
  }

  Future<void> _copyCoordinates() async {
    if (!_item.hasCoordinates) return;
    await Clipboard.setData(ClipboardData(text: _item.coordinates));
    if (mounted) _showMessage('Koordinat disalin');
  }

  @override
  Widget build(BuildContext context) {
    final item = _item;
    final actions = WoActions.of(item, _pending);
    final requests = WoRequest.fromDetail(
      item.requestRows,
      labels: WoLabels.fromBootstrap(_session?.bootstrap ?? const {}),
    );
    return Scaffold(
      appBar: SubpageAppBar(
        title: 'Detail WO',
        subtitle: item.code,
        backTooltip: 'Kembali',
      ),
      body: RefreshIndicator(
        onRefresh: widget.source == null ? () async {} : _load,
        child: ListView(
          padding: const EdgeInsets.all(AppSizes.screenPadding),
          children: [
            if (item.cachedAt != null) ...[
              _OfflineNotice(cachedAt: item.cachedAt!),
              const SizedBox(height: 14),
            ],
            _SummaryCard(item: item),
            const SizedBox(height: 14),
            if (widget.header != null) ...[
              widget.header!,
              const SizedBox(height: 14),
            ],
            if (item.verification != null) ...[
              _VerificationCard(verification: item.verification!),
              const SizedBox(height: 14),
            ] else if (item.status == WoStatus.menungguVerifikasi) ...[
              const _VerificationCard(),
              const SizedBox(height: 14),
            ],
            _LocationCard(
              coordinates: item.coordinates,
              hasCoordinates: item.hasCoordinates,
              onCopy: _copyCoordinates,
              onOpenMaps: _openMaps,
            ),
            const SizedBox(height: 14),
            if (_canCreateP0(item)) ...[
              OutlinedButton.icon(
                key: const ValueKey('create_p0_from_wo'),
                onPressed: _p0Reason == null ? _openCreateP0 : null,
                icon: const Icon(Icons.priority_high_rounded, size: 20),
                label: const Text('Buat P0 dari WO ini'),
              ),
              if (_p0Reason != null) ...[
                const SizedBox(height: 8),
                FeatureNotice(_p0Reason!, title: 'P0 lapangan belum aktif'),
              ],
              const SizedBox(height: 14),
            ],
            if (item.isRow && _session != null) ...[
              OutlinedButton.icon(
                key: const ValueKey('open_vegetation_history'),
                onPressed: () => Navigator.of(context).push<void>(
                  MaterialPageRoute(
                    builder: (_) =>
                        VegetationObservationsScreen(session: _session!),
                  ),
                ),
                icon: const Icon(Icons.history_rounded, size: 20),
                label: const Text('Riwayat vegetasi per ID POHON'),
              ),
              const SizedBox(height: 14),
            ],
            if (item.relations.parent != null) ...[
              _ParentCard(
                parent: item.relations.parent!,
                onOpen: widget.source == null
                    ? null
                    : () => _openRelated(item.relations.parent!),
              ),
              const SizedBox(height: 14),
            ],
            if (item.priorityRequeued) ...[
              const _PendingNotice(
                message:
                    'Target WO ini diganti TL Teknik sebelum dimulai. WO '
                    'dipindah ke urutan terakhir jadwalnya. Kerjakan target '
                    'yang tampil di layar ini.',
              ),
              const SizedBox(height: 14),
            ],
            if (actions.staleWarning != null) ...[
              _PendingNotice(message: actions.staleWarning!),
              const SizedBox(height: 14),
            ],
            if (actions.notice != null) ...[
              _PendingNotice(message: actions.notice!),
              const SizedBox(height: 14),
            ],
            if (requests.isNotEmpty || _pending.requests.isNotEmpty) ...[
              _RequestsCard(
                pending: _pending.requests,
                requests: requests,
                onOpenQueue: _openQueue,
                onOpenRelated: widget.source == null ? null : _openRelated,
              ),
              const SizedBox(height: 14),
            ],
            if (_loading)
              const LoadingCard('Memuat riwayat...')
            else if (_error != null)
              ErrorCard(message: _error!, onRetry: _load)
            else
              _HistoryCard(entries: item.history, token: _session?.token),
          ],
        ),
      ),
      bottomNavigationBar: actions.any
          ? _ActionBar(
              starting: _starting,
              onStart: actions.canStart ? _start : null,
              onComplete:
                  actions.canReport &&
                      actions.reportTypes.contains(item.completionReportType)
                  ? () => _openReport(item.completionReportType)
                  : null,
              onReschedule: actions.canReschedule
                  ? () => _openRequest(WoRequestKind.reschedule)
                  : null,
              onAlreadyComplete:
                  actions.reportTypes.contains('TEMUAN_SUDAH_LENGKAP')
                  ? () => _openReport('TEMUAN_SUDAH_LENGKAP')
                  : null,
              onEscalate: actions.canEscalate
                  ? () => _openRequest(WoRequestKind.escalation)
                  : actions.escalationBlocked != null
                  ? () => _showMessage(actions.escalationBlocked!)
                  : null,
              onIssue: actions.canReportIssue
                  ? () => _openRequest(WoRequestKind.issue)
                  : null,
            )
          : null,
    );
  }
}

class _OfflineNotice extends StatelessWidget {
  const _OfflineNotice({required this.cachedAt});

  final DateTime cachedAt;

  @override
  Widget build(BuildContext context) {
    final wib = cachedAt.toUtc().add(const Duration(hours: 7));
    return Container(
      padding: const EdgeInsets.all(12),
      decoration: BoxDecoration(
        color: const Color(0xFFF1F5F9),
        borderRadius: BorderRadius.circular(AppSizes.radiusControl),
        border: Border.all(color: AppColors.borderStrong),
      ),
      child: Row(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          const Icon(
            Icons.wifi_off_rounded,
            size: 20,
            color: AppColors.textSecondary,
          ),
          const SizedBox(width: 10),
          Expanded(
            child: Text(
              'Offline · detail tersimpan di HP, diunduh '
              '${formatWibDateTime(wib)} WIB. Status terbaru bisa berbeda.',
              style: AppText.caption.copyWith(fontWeight: FontWeight.w500),
            ),
          ),
        ],
      ),
    );
  }
}

class _Card extends StatelessWidget {
  const _Card({required this.child});

  final Widget child;

  @override
  Widget build(BuildContext context) {
    return Container(
      padding: const EdgeInsets.all(16),
      decoration: BoxDecoration(
        color: AppColors.surface,
        borderRadius: BorderRadius.circular(AppSizes.radiusCard),
      ),
      child: child,
    );
  }
}

class _SummaryCard extends StatelessWidget {
  const _SummaryCard({required this.item});

  final WorkOrderItem item;

  @override
  Widget build(BuildContext context) {
    final status = item.displayStatus;
    final scheduleChip = [
      ?item.shiftName,
      if (item.routeOrder != null) 'Urutan ${item.routeOrder}',
    ].join(' · ');
    final quantity = item.targetQuantity;

    return _Card(
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Wrap(
            spacing: 8,
            runSpacing: 8,
            children: [
              _LargeChip(
                label: status.label,
                background: status.background,
                foreground: status.foreground,
                fontWeight: FontWeight.w700,
              ),
              if (scheduleChip.isNotEmpty)
                _LargeChip(
                  label: scheduleChip,
                  background: AppColors.background,
                  foreground: AppColors.textLabel,
                  fontWeight: FontWeight.w600,
                ),
            ],
          ),
          if (item.status == WoStatus.selesaiDiteruskan) ...[
            const SizedBox(height: 10),
            Text(
              'Diteruskan ke WO lain. Ini bukan penyelesaian pekerjaan fisik.',
              key: const ValueKey('forwarded_note'),
              style: AppText.caption.copyWith(color: AppColors.textMuted),
            ),
          ],
          const SizedBox(height: 14),
          Text(
            item.workTypeLabel,
            style: AppText.caption.copyWith(fontSize: 13),
          ),
          if (item.isRow) ...[
            const SizedBox(height: 6),
            Text(
              'Identitas pohon / titik vegetasi',
              style: AppText.caption.copyWith(color: AppColors.textMuted),
            ),
          ],
          const SizedBox(height: 2),
          Text(
            item.isRow && item.vegetationIdentity.isEmpty
                ? 'Identitas tidak tersedia dari server'
                : item.title,
            style: AppText.display.copyWith(fontSize: 24, height: 30 / 24),
          ),
          if (item.isRow && item.treeOriginLabel != null) ...[
            const SizedBox(height: 4),
            Text(
              [
                item.treeOriginLabel!,
                if (item.idPohon != null) 'ID POHON ${item.idPohon}',
              ].join(' · '),
              key: const ValueKey('tree_origin'),
              style: AppText.caption,
            ),
          ] else if (item.isRow && item.targetType == 'LOKASI') ...[
            const SizedBox(height: 4),
            Text(
              'Target berupa lokasi temuan (bukan pohon terdaftar).',
              key: const ValueKey('tree_origin'),
              style: AppText.caption,
            ),
          ],
          if (item.isRow) ...[
            const SizedBox(height: 12),
            _RowActionBox(item: item),
          ],
          const SizedBox(height: 14),
          Row(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Expanded(
                child: _InfoField(label: 'Penyulang', value: item.feeder),
              ),
              const SizedBox(width: 16),
              Expanded(
                child: _InfoField(label: 'Section', value: item.section),
              ),
            ],
          ),
          const SizedBox(height: 12),
          Row(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Expanded(
                child: _InfoField(
                  label: 'Tanggal kerja',
                  value: item.workDate == null
                      ? '-'
                      : formatDateLabel(item.workDate!),
                ),
              ),
              const SizedBox(width: 16),
              Expanded(
                child: _InfoField(
                  label: 'Batas waktu',
                  value: formatDue(item.dueAt, item.workDate),
                ),
              ),
            ],
          ),
          if (item.scheduledStartAt != null) ...[
            const SizedBox(height: 12),
            _InfoField(
              label: 'Mulai dijadwalkan',
              value: formatWibDateTime(item.scheduledStartAt!),
            ),
          ],
          if (item.p0Code != null) ...[
            const SizedBox(height: 12),
            _InfoField(
              label: 'P0 asal',
              value: [
                item.p0Code!,
                if (item.p0SessionCode != null) 'PASILA ${item.p0SessionCode}',
                if (item.p0SourceType != null) p0SourceLabel(item.p0SourceType),
              ].join(' · '),
            ),
          ],
          if (item.notes != null) ...[
            const SizedBox(height: 12),
            _InfoField(label: 'Catatan', value: item.notes!),
          ],
          if (quantity != null) ...[
            const SizedBox(height: 14),
            Container(
              padding: const EdgeInsets.all(12),
              decoration: BoxDecoration(
                color: const Color(0xFFFFF8E1),
                borderRadius: BorderRadius.circular(AppSizes.radiusControl),
                border: Border.all(color: AppColors.accentLabel),
              ),
              child: Row(
                children: [
                  Container(
                    width: 44,
                    height: 44,
                    alignment: Alignment.center,
                    decoration: BoxDecoration(
                      color: AppColors.accent,
                      borderRadius: BorderRadius.circular(
                        AppSizes.radiusControl,
                      ),
                    ),
                    child: Text(
                      '$quantity',
                      style: AppText.title.copyWith(
                        fontSize: 22,
                        fontWeight: FontWeight.w800,
                        color: AppColors.onAccent,
                      ),
                    ),
                  ),
                  const SizedBox(width: 12),
                  Expanded(
                    child: Column(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      children: [
                        Text(
                          'APKUK perlu dipasang',
                          style: AppText.label.copyWith(
                            fontWeight: FontWeight.w800,
                            color: AppColors.onAccent,
                          ),
                        ),
                        Text(
                          item.lastInstalled == null
                              ? 'Jumlah kekurangan menurut data APKUK'
                              : 'Laporan terakhir: terpasang '
                                    '${item.lastInstalled} bh',
                          style: AppText.caption.copyWith(
                            fontWeight: FontWeight.w500,
                            color: const Color(0xFF5C4A00),
                          ),
                        ),
                      ],
                    ),
                  ),
                ],
              ),
            ),
          ],
        ],
      ),
    );
  }
}

/// ROW: jenis tindakan yang ditetapkan Admin (RABAS/PANGKAS/TEBANG) dan
/// asal WO. Hanya dibaca; HP tidak mengubah jenis tindakan.
class _RowActionBox extends StatelessWidget {
  const _RowActionBox({required this.item});

  final WorkOrderItem item;

  static String? _hint(String workType) => switch (workType) {
    'RABAS' => 'Bersihkan semak dan tanaman rendah di jalur jaringan.',
    'PANGKAS' => 'Potong dahan/ranting yang mendekati jaringan.',
    'TEBANG' => 'Tebang pohon yang membahayakan jaringan.',
    _ => null,
  };

  @override
  Widget build(BuildContext context) {
    final hint = _hint(item.workType);
    return Container(
      padding: const EdgeInsets.all(12),
      decoration: BoxDecoration(
        color: AppColors.primarySoft,
        borderRadius: BorderRadius.circular(AppSizes.radiusControl),
      ),
      child: Row(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          const Icon(Icons.park_outlined, size: 22, color: AppColors.primary),
          const SizedBox(width: 10),
          Expanded(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text(
                  'Tindakan: ${item.workTypeLabel.toUpperCase()}',
                  style: AppText.label.copyWith(
                    color: AppColors.primary,
                    fontWeight: FontWeight.w800,
                  ),
                ),
                if (hint != null) Text(hint, style: AppText.caption),
                const SizedBox(height: 4),
                Text(
                  'Jenis tindakan ditetapkan Admin'
                  '${item.sourceLabel == null ? '' : ' · ${item.sourceLabel}'}.',
                  style: AppText.caption.copyWith(color: AppColors.textMuted),
                ),
              ],
            ),
          ),
        ],
      ),
    );
  }
}

class _LargeChip extends StatelessWidget {
  const _LargeChip({
    required this.label,
    required this.background,
    required this.foreground,
    required this.fontWeight,
  });

  final String label;
  final Color background;
  final Color foreground;
  final FontWeight fontWeight;

  @override
  Widget build(BuildContext context) {
    return Container(
      padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 5),
      decoration: BoxDecoration(
        color: background,
        borderRadius: BorderRadius.circular(8),
      ),
      child: Text(
        label,
        style: AppText.body.copyWith(
          fontSize: 13,
          height: 18 / 13,
          fontWeight: fontWeight,
          color: foreground,
        ),
      ),
    );
  }
}

class _InfoField extends StatelessWidget {
  const _InfoField({required this.label, required this.value});

  final String label;
  final String value;

  @override
  Widget build(BuildContext context) {
    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        Text(
          label,
          style: AppText.caption.copyWith(color: AppColors.textMuted),
        ),
        const SizedBox(height: 2),
        Text(value, style: AppText.body.copyWith(fontWeight: FontWeight.w700)),
      ],
    );
  }
}

class _LocationCard extends StatelessWidget {
  const _LocationCard({
    required this.coordinates,
    required this.hasCoordinates,
    required this.onCopy,
    required this.onOpenMaps,
  });

  final String coordinates;
  final bool hasCoordinates;
  final VoidCallback onCopy;
  final VoidCallback onOpenMaps;

  @override
  Widget build(BuildContext context) {
    return Container(
      clipBehavior: Clip.antiAlias,
      decoration: BoxDecoration(
        color: AppColors.surface,
        borderRadius: BorderRadius.circular(AppSizes.radiusCard),
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          SizedBox(
            height: 132,
            child: Stack(
              alignment: Alignment.center,
              children: [
                Positioned.fill(child: CustomPaint(painter: _GridPainter())),
                const Icon(
                  Icons.location_on,
                  size: 40,
                  color: AppColors.primary,
                  semanticLabel: 'Lokasi tiang',
                ),
                Positioned(
                  left: 10,
                  bottom: 10,
                  child: Container(
                    padding: const EdgeInsets.symmetric(
                      horizontal: 8,
                      vertical: 4,
                    ),
                    decoration: BoxDecoration(
                      color: Colors.white.withValues(alpha: 0.92),
                      borderRadius: BorderRadius.circular(6),
                    ),
                    child: Text(
                      'Pratinjau lokasi',
                      style: AppText.caption.copyWith(
                        fontSize: 11,
                        color: AppColors.textLabel,
                      ),
                    ),
                  ),
                ),
              ],
            ),
          ),
          Padding(
            padding: const EdgeInsets.fromLTRB(16, 14, 16, 16),
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                Row(
                  children: [
                    Expanded(
                      child: _InfoField(label: 'Koordinat', value: coordinates),
                    ),
                    const SizedBox(width: 8),
                    IconButton(
                      tooltip: 'Salin koordinat',
                      onPressed: hasCoordinates ? onCopy : null,
                      style: IconButton.styleFrom(
                        fixedSize: const Size(44, 44),
                        side: const BorderSide(color: AppColors.border),
                        shape: RoundedRectangleBorder(
                          borderRadius: BorderRadius.circular(
                            AppSizes.radiusControl,
                          ),
                        ),
                      ),
                      icon: const Icon(
                        Icons.copy_rounded,
                        size: 20,
                        color: AppColors.textLabel,
                      ),
                    ),
                  ],
                ),
                const SizedBox(height: 12),
                OutlinedButton.icon(
                  onPressed: hasCoordinates ? onOpenMaps : null,
                  icon: const Icon(Icons.navigation_outlined, size: 20),
                  label: const Text('Buka Google Maps'),
                ),
              ],
            ),
          ),
        ],
      ),
    );
  }
}

/// Pola kisi 24 px sebagai latar pratinjau, bukan peta sungguhan.
class _GridPainter extends CustomPainter {
  @override
  void paint(Canvas canvas, Size size) {
    canvas.drawRect(
      Offset.zero & size,
      Paint()..color = const Color(0xFFE8EEF5),
    );

    final line = Paint()
      ..color = const Color(0xFFD5DEE9)
      ..strokeWidth = 1;
    for (var x = 0.0; x <= size.width; x += 24) {
      canvas.drawLine(Offset(x, 0), Offset(x, size.height), line);
    }
    for (var y = 0.0; y <= size.height; y += 24) {
      canvas.drawLine(Offset(0, y), Offset(size.width, y), line);
    }
  }

  @override
  bool shouldRepaint(_GridPainter oldDelegate) => false;
}

class _HistoryCard extends StatelessWidget {
  const _HistoryCard({required this.entries, this.token});

  final List<WoHistoryEntry> entries;

  /// Token akun untuk mengambil foto bukti dari server; null = tanpa foto.
  final String? token;

  @override
  Widget build(BuildContext context) {
    return _Card(
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Text('RIWAYAT', style: AppText.overline),
          if (entries.isEmpty) ...[
            const SizedBox(height: 12),
            Text(
              'Belum ada riwayat.',
              style: AppText.body.copyWith(color: AppColors.textSecondary),
            ),
          ],
          for (final entry in entries) ...[
            const SizedBox(height: 12),
            Row(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Container(
                  width: 10,
                  height: 10,
                  margin: const EdgeInsets.only(top: 5),
                  decoration: BoxDecoration(
                    color: entry.status.accent,
                    shape: BoxShape.circle,
                  ),
                ),
                const SizedBox(width: 12),
                Expanded(
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Text(
                        entry.title,
                        style: AppText.body.copyWith(
                          fontWeight: FontWeight.w700,
                        ),
                      ),
                      const SizedBox(height: 2),
                      Text(
                        entry.detail,
                        style: AppText.caption.copyWith(
                          fontWeight: FontWeight.w500,
                        ),
                      ),
                      if (token != null)
                        ServerPhotoStrip(
                          photos: entry.photos,
                          token: token!,
                          title: 'Foto bukti laporan',
                        ),
                    ],
                  ),
                ),
              ],
            ),
          ],
        ],
      ),
    );
  }
}

/// Hasil verifikasi Admin atas laporan terakhir (hanya dibaca; ACC dan
/// penolakan dilakukan Admin di Web). Tanpa [verification]: WO sudah
/// menunggu verifikasi tetapi detail laporan belum termuat.
class _VerificationCard extends StatelessWidget {
  const _VerificationCard({this.verification});

  final WoVerification? verification;

  @override
  Widget build(BuildContext context) {
    final v = verification;
    final (Color background, Color foreground, IconData icon) = switch (v) {
      WoVerification(approved: true) => (
        const Color(0xFFDCFCE7),
        const Color(0xFF166534),
        Icons.verified_outlined,
      ),
      WoVerification(rejected: true) => (
        const Color(0xFFFEE2E2),
        AppColors.danger,
        Icons.cancel_outlined,
      ),
      _ => (
        AppColors.primarySoft,
        AppColors.primary,
        Icons.hourglass_top_rounded,
      ),
    };
    final detail = v == null
        ? 'Laporan sudah diterima server dan menunggu verifikasi Admin.'
        : [
            if (v.occurredAt != null)
              'Laporan ${formatWibDateTime(v.occurredAt!)}',
            if (v.personnel.isNotEmpty) 'Petugas: ${v.personnel.join(', ')}',
            if (v.pending)
              'Pekerjaan dihitung selesai setelah diverifikasi Admin.',
            if (v.rejected && v.note == null)
              'Admin belum menulis catatan. Hubungi Admin untuk tindak lanjut.',
          ].join('\n');
    return _Card(
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Text('HASIL VERIFIKASI ADMIN', style: AppText.overline),
          const SizedBox(height: 12),
          Row(
            children: [
              Icon(icon, size: 22, color: foreground),
              const SizedBox(width: 8),
              Flexible(
                child: Container(
                  padding: const EdgeInsets.symmetric(
                    horizontal: 10,
                    vertical: 4,
                  ),
                  decoration: BoxDecoration(
                    color: background,
                    borderRadius: BorderRadius.circular(8),
                  ),
                  child: Text(
                    v?.label ?? 'Menunggu verifikasi Admin',
                    style: AppText.label.copyWith(
                      color: foreground,
                      fontWeight: FontWeight.w800,
                    ),
                  ),
                ),
              ),
            ],
          ),
          if (v?.note != null) ...[
            const SizedBox(height: 10),
            _InfoField(label: 'Catatan Admin', value: v!.note!),
          ],
          if (detail.isNotEmpty) ...[
            const SizedBox(height: 8),
            Text(detail, style: AppText.caption),
          ],
        ],
      ),
    );
  }
}

class _PendingNotice extends StatelessWidget {
  const _PendingNotice({required this.message});

  final String message;

  @override
  Widget build(BuildContext context) {
    return Container(
      padding: const EdgeInsets.all(12),
      decoration: BoxDecoration(
        color: AppColors.syncWaitingBackground,
        borderRadius: BorderRadius.circular(AppSizes.radiusControl),
        border: Border.all(color: AppColors.syncWaitingBorder),
      ),
      child: Row(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          const Icon(
            Icons.cloud_upload_outlined,
            size: 20,
            color: AppColors.syncWaitingIcon,
          ),
          const SizedBox(width: 10),
          Expanded(
            child: Text(
              message,
              style: AppText.caption.copyWith(
                fontWeight: FontWeight.w600,
                color: AppColors.syncWaitingText,
              ),
            ),
          ),
        ],
      ),
    );
  }
}

/// Pengajuan WO ini: yang masih di HP (belum diterima server) dan yang sudah
/// di server beserta keputusan Admin. Status hanya dari server.
class _RequestsCard extends StatelessWidget {
  const _RequestsCard({
    required this.pending,
    required this.requests,
    required this.onOpenQueue,
    this.onOpenRelated,
  });

  final List<OutboxEntry> pending;
  final List<WoRequest> requests;
  final VoidCallback onOpenQueue;
  final void Function(RelatedWorkOrder)? onOpenRelated;

  static const _pendingTitles = {
    woRescheduleKind: 'Reschedule',
    woEscalationKind: 'Limpahan',
    woIssueKind: 'Kendala',
  };

  @override
  Widget build(BuildContext context) {
    return _Card(
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Text('PENGAJUAN & KEPUTUSAN ADMIN', style: AppText.overline),
          for (final entry in pending) ...[
            const SizedBox(height: 12),
            _RequestRow(
              title: _pendingTitles[entry.kind] ?? entry.kind,
              chip: entry.state.submissionStatus == SubmissionStatus.failed
                  ? 'Gagal terkirim'
                  : 'Belum terkirim',
              chipColors:
                  entry.state.submissionStatus == SubmissionStatus.failed
                  ? (const Color(0xFFFEE2E2), AppColors.danger)
                  : (
                      AppColors.syncWaitingBackground,
                      AppColors.syncWaitingText,
                    ),
              detail: entry.lastError ?? 'Tersimpan di HP, dikirim otomatis.',
              action: TextButton(
                onPressed: onOpenQueue,
                child: const Text('Lihat antrean'),
              ),
            ),
          ],
          for (final request in requests) ...[
            const SizedBox(height: 12),
            _RequestRow(
              title: request.title,
              chip: request.decisionLabel,
              chipColors: switch (request.decision) {
                WoRequestDecision.approved || WoRequestDecision.resolved => (
                  const Color(0xFFDCFCE7),
                  const Color(0xFF166534),
                ),
                WoRequestDecision.rejected => (
                  const Color(0xFFFEE2E2),
                  AppColors.danger,
                ),
                _ => (AppColors.primarySoft, AppColors.primary),
              },
              detail: [
                ?request.detail,
                if (request.escalation != null) request.escalation!.kindLabel,
                if (request.escalation?.kind != null)
                  ?escalationKindHint(request.escalation!.kind),
                if (request.adminNote != null)
                  'Catatan Admin: ${request.adminNote}',
              ].join('\n'),
              action: request.escalation?.child == null
                  ? null
                  : _ChildWoLine(
                      child: request.escalation!.child!,
                      onOpen: onOpenRelated,
                    ),
            ),
          ],
        ],
      ),
    );
  }
}

/// "WO tindak lanjut" dari limpahan. Tombol hanya bila server menandai
/// `accessible`; WO tim lain hanya teks.
class _ChildWoLine extends StatelessWidget {
  const _ChildWoLine({required this.child, this.onOpen});

  final RelatedWorkOrder child;
  final void Function(RelatedWorkOrder)? onOpen;

  @override
  Widget build(BuildContext context) {
    final text =
        'WO tindak lanjut: ${child.code} · ${child.statusLabel} · '
        '${child.teamType}';
    if (!child.accessible || onOpen == null) {
      return Padding(
        padding: const EdgeInsets.only(top: 4),
        child: Text(
          child.accessible
              ? text
              : '$text\n(WO tim lain; detail tidak dapat dibuka dari akun ini)',
          key: const ValueKey('child_wo_text'),
          style: AppText.caption.copyWith(fontWeight: FontWeight.w600),
        ),
      );
    }
    return Align(
      alignment: Alignment.centerLeft,
      child: TextButton.icon(
        key: const ValueKey('child_wo_open'),
        onPressed: () => onOpen!(child),
        icon: const Icon(Icons.subdirectory_arrow_right_rounded, size: 18),
        label: Text(text),
      ),
    );
  }
}

/// WO ini adalah hasil limpahan: tampilkan WO induk dan jenisnya.
class _ParentCard extends StatelessWidget {
  const _ParentCard({required this.parent, this.onOpen});

  final RelatedWorkOrder parent;
  final VoidCallback? onOpen;

  @override
  Widget build(BuildContext context) {
    return _Card(
      child: Column(
        key: const ValueKey('parent_wo_card'),
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Text('LIMPAHAN DARI', style: AppText.overline),
          const SizedBox(height: 6),
          Text(
            '${parent.code} · ${workTypeLabelOf(parent.workType)}',
            style: AppText.body.copyWith(fontWeight: FontWeight.w700),
          ),
          const SizedBox(height: 2),
          Text(
            [
              parent.teamType,
              parent.statusLabel,
              escalationKindLabel(parent.escalationKind),
            ].where((e) => e.isNotEmpty).join(' · '),
            style: AppText.caption,
          ),
          if (parent.isForwarded) ...[
            const SizedBox(height: 4),
            Text(
              'WO asal berstatus Selesai Diteruskan. Itu bukan berarti '
              'pekerjaan fisik sudah selesai.',
              style: AppText.caption.copyWith(color: AppColors.textMuted),
            ),
          ],
          if (parent.accessible && onOpen != null)
            Align(
              alignment: Alignment.centerLeft,
              child: TextButton.icon(
                key: const ValueKey('parent_wo_open'),
                onPressed: onOpen,
                icon: const Icon(Icons.open_in_new_rounded, size: 18),
                label: const Text('Buka WO asal'),
              ),
            )
          else
            Padding(
              padding: const EdgeInsets.only(top: 4),
              child: Text(
                'WO tim lain; detail tidak dapat dibuka dari akun ini.',
                style: AppText.caption.copyWith(color: AppColors.textMuted),
              ),
            ),
        ],
      ),
    );
  }
}

class _RequestRow extends StatelessWidget {
  const _RequestRow({
    required this.title,
    required this.chip,
    required this.chipColors,
    required this.detail,
    this.action,
  });

  final String title;
  final String chip;
  final (Color, Color) chipColors;
  final String detail;
  final Widget? action;

  @override
  Widget build(BuildContext context) {
    final (background, foreground) = chipColors;
    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        Row(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Expanded(
              child: Text(
                title,
                style: AppText.body.copyWith(fontWeight: FontWeight.w700),
              ),
            ),
            const SizedBox(width: 8),
            Container(
              padding: const EdgeInsets.symmetric(horizontal: 8, vertical: 3),
              decoration: BoxDecoration(
                color: background,
                borderRadius: BorderRadius.circular(6),
              ),
              child: Text(
                chip,
                style: AppText.caption.copyWith(
                  color: foreground,
                  fontWeight: FontWeight.w700,
                ),
              ),
            ),
          ],
        ),
        if (detail.isNotEmpty) ...[
          const SizedBox(height: 2),
          Text(detail, style: AppText.caption),
        ],
        ?action,
      ],
    );
  }
}

/// Tombol tindakan sesuai [WoActions]. Tombol yang tidak diizinkan server
/// tidak ditampilkan; limpahan yang diblokir menjelaskan alasannya.
class _ActionBar extends StatelessWidget {
  const _ActionBar({
    required this.starting,
    this.onStart,
    this.onComplete,
    this.onReschedule,
    this.onAlreadyComplete,
    this.onEscalate,
    this.onIssue,
  });

  final bool starting;
  final VoidCallback? onStart;
  final VoidCallback? onComplete;
  final VoidCallback? onReschedule;

  /// Null bila WO tidak menerima laporan "APKUK sudah lengkap" (mis. P0).
  final VoidCallback? onAlreadyComplete;
  final VoidCallback? onEscalate;
  final VoidCallback? onIssue;

  @override
  Widget build(BuildContext context) {
    final neutralStyle = OutlinedButton.styleFrom(
      foregroundColor: AppColors.textLabel,
      side: const BorderSide(color: AppColors.borderStrong, width: 1.5),
      textStyle: AppText.label.copyWith(fontSize: 14),
    );
    Widget outlined(String label, VoidCallback onPressed) => Expanded(
      child: OutlinedButton(
        onPressed: onPressed,
        style: neutralStyle,
        child: Text(label),
      ),
    );
    Widget row(List<Widget> buttons) => Row(
      children: [
        for (final (i, b) in buttons.indexed) ...[
          if (i > 0) const SizedBox(width: 10),
          b,
        ],
      ],
    );

    final secondary = [
      if (onReschedule != null) outlined('Reschedule', onReschedule!),
      if (onAlreadyComplete != null)
        outlined('Sudah lengkap', onAlreadyComplete!),
    ];
    final tertiary = [
      if (onEscalate != null) outlined('Limpahkan', onEscalate!),
      if (onIssue != null) outlined('Kendala', onIssue!),
    ];

    return Container(
      decoration: const BoxDecoration(
        color: AppColors.surface,
        border: Border(top: BorderSide(color: AppColors.border)),
        boxShadow: [
          BoxShadow(
            color: Color(0x0F0F1B2D),
            blurRadius: 16,
            offset: Offset(0, -6),
          ),
        ],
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
              if (onStart != null)
                FilledButton.icon(
                  onPressed: starting ? null : onStart,
                  icon: const Icon(Icons.play_arrow_rounded, size: 22),
                  label: Text(starting ? 'Memulai...' : 'Mulai pekerjaan'),
                )
              else if (onComplete != null)
                FilledButton.icon(
                  onPressed: onComplete,
                  icon: const Icon(Icons.check_rounded, size: 22),
                  label: const Text('Laporkan selesai'),
                ),
              if (secondary.isNotEmpty) ...[
                if (onStart != null || onComplete != null)
                  const SizedBox(height: 10),
                row(secondary),
              ],
              if (tertiary.isNotEmpty) ...[
                const SizedBox(height: 10),
                row(tertiary),
              ],
            ],
          ),
        ),
      ),
    );
  }
}
