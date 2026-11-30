import 'package:flutter/material.dart';
import 'package:flutter/services.dart';

import 'package:mobile/app/app_scope.dart';
import 'package:mobile/features/posko/home/beranda_data.dart';
import 'package:mobile/features/work_orders/models/work_order.dart';
import 'package:mobile/features/auth/data/field_auth.dart';
import 'package:mobile/features/work_orders/data/work_order_read_api.dart';
import 'package:mobile/features/work_orders/data/work_order_source.dart';
import 'package:mobile/core/theme/app_colors.dart';
import 'package:mobile/core/theme/app_text.dart';
import 'package:mobile/core/theme/app_theme.dart';
import 'package:mobile/shared/widgets/load_state.dart';
import 'package:mobile/shared/widgets/not_ready.dart';
import 'package:mobile/shared/widgets/wo_status_chip.dart';
import 'package:mobile/features/work_orders/screens/daftar_wo_screen.dart';
import 'package:mobile/features/work_orders/screens/detail_wo_screen.dart';
import 'package:mobile/app/session_gate.dart';
import 'package:mobile/features/sync/screens/sync_queue_screen.dart';

/// Artboard desain "2 · Beranda Shift" (POSKO). Data dari API Laravel:
/// tim dan shift dari `bootstrap`, progres dari `work-feed`. Navigasi bawah
/// milik `RoleShell`.
class BerandaScreen extends StatefulWidget {
  const BerandaScreen({
    super.key,
    required this.session,
    required this.auth,
    this.source,
    this.onOpenWorkOrders,
    this.onOpenPasila,
  });

  final FieldSession session;
  final FieldAuth auth;

  /// Diisi palsu di tes; bawaan membaca API dengan token sesi.
  final WorkOrderSource? source;

  /// Di dalam `RoleShell`: pindah ke tab Work Order. Null = buka Daftar WO
  /// sebagai halaman baru.
  final VoidCallback? onOpenWorkOrders;

  /// Di dalam `RoleShell`: pindah ke tab PASILA. Null = belum tersedia.
  final VoidCallback? onOpenPasila;

  @override
  State<BerandaScreen> createState() => _BerandaScreenState();
}

class _BerandaScreenState extends State<BerandaScreen> {
  late final WorkOrderSource _source =
      widget.source ?? AppScope.of(context).workOrdersFor(widget.session.token);
  late final CurrentShift? _shift = CurrentShift.fromBootstrap(
    widget.session.bootstrap,
  );
  late BerandaData _data = _build(const [], const []);
  bool _loading = true;
  String? _error;

  /// Laporan akun ini yang belum diterima server (outbox).
  int _pending = 0;
  late final _services = AppScope.of(context);

  @override
  void initState() {
    super.initState();
    _services.sync.addListener(_loadPending);
    _load();
  }

  @override
  void dispose() {
    _services.sync.removeListener(_loadPending);
    super.dispose();
  }

  Future<void> _loadPending() async {
    try {
      final count = await _services.outbox.pendingCount(
        widget.session.accountKey,
      );
      if (mounted && count != _pending) setState(() => _pending = count);
    } on Object {
      // Hitungan hanya informasi; antrean tetap aman.
    }
  }

  void _openQueue() {
    Navigator.of(context).push(
      MaterialPageRoute<void>(
        builder: (_) => SyncQueueScreen(ownerKey: widget.session.accountKey),
      ),
    );
  }

  String get _teamName {
    final team = widget.session.bootstrap['team'];
    if (team is Map) {
      final posko = team['posko'];
      if (posko is Map && posko['name'] != null) return '${posko['name']}';
      if (team['name'] != null) return '${team['name']}';
    }
    return '-';
  }

  BerandaData _build(List<WorkOrderItem> active, List<WorkOrderItem> history) =>
      BerandaData.fromWorkOrders(
        teamName: _teamName,
        shift: _shift,
        active: active,
        history: history,
      );

  Future<void> _load() async {
    setState(() {
      _loading = true;
      _error = null;
    });
    _loadPending();
    try {
      final results = await Future.wait([_source.active(), _source.history()]);
      if (!mounted) return;
      setState(() => _data = _build(results[0], results[1]));
    } on WorkOrderReadError catch (e) {
      if (e.sessionInvalid && mounted) {
        // Token tidak berlaku / akun nonaktif: akhiri sesi, kembali ke Login.
        await endSessionAndShowLogin(context, e.message);
        return;
      }
      if (mounted) setState(() => _error = e.message);
    } on Exception {
      if (mounted) setState(() => _error = 'Gagal memuat pekerjaan.');
    } finally {
      if (mounted) setState(() => _loading = false);
    }
  }

  Future<void> _openWorkOrders() async {
    final switchTab = widget.onOpenWorkOrders;
    if (switchTab != null) return switchTab();
    final shift = _shift;
    await Navigator.of(context).push(
      MaterialPageRoute(
        builder: (_) => DaftarWoScreen(
          source: _source,
          subtitle: shift == null
              ? 'Semua WO tim'
              : 'Shift ${shift.code} · ${shift.dateLabel}',
        ),
      ),
    );
    if (mounted) _load();
  }

  Future<void> _openNextTask() async {
    final item = _data.nextTask?.item;
    if (item == null) return;
    await Navigator.of(context).push(
      MaterialPageRoute(
        builder: (_) => DetailWoScreen(item: item, source: _source),
      ),
    );
    if (mounted) _load();
  }

  @override
  Widget build(BuildContext context) {
    final data = _data;
    return AnnotatedRegion<SystemUiOverlayStyle>(
      value: SystemUiOverlayStyle.light,
      child: Scaffold(
        body: RefreshIndicator(
          onRefresh: _load,
          child: SingleChildScrollView(
            physics: const AlwaysScrollableScrollPhysics(),
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                _Header(
                  data: data,
                  onNotifications: () => showNotReady(context, 'Notifikasi'),
                ),
                // Pita biru di belakang kartu membuatnya tampak menimpa header.
                Stack(
                  children: [
                    const Positioned(
                      top: 0,
                      left: 0,
                      right: 0,
                      height: 48,
                      child: ColoredBox(color: AppColors.primary),
                    ),
                    Padding(
                      padding: const EdgeInsets.symmetric(
                        horizontal: AppSizes.screenPadding,
                      ),
                      child: _ProgressCard(data: data),
                    ),
                  ],
                ),
                Padding(
                  padding: const EdgeInsets.all(AppSizes.screenPadding),
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.stretch,
                    children: [
                      if (_pending > 0) ...[
                        _SyncBanner(count: _pending, onTap: _openQueue),
                        const SizedBox(height: 14),
                      ],
                      Text('TUGAS BERIKUTNYA', style: AppText.overline),
                      const SizedBox(height: 8),
                      if (_loading)
                        const LoadingCard('Memuat pekerjaan dari server...')
                      else if (_error != null)
                        ErrorCard(message: _error!, onRetry: _load)
                      else
                        _NextTaskCard(
                          task: data.nextTask,
                          onContinue: _openNextTask,
                        ),
                      const SizedBox(height: 14),
                      IntrinsicHeight(
                        child: Row(
                          crossAxisAlignment: CrossAxisAlignment.stretch,
                          children: [
                            Expanded(
                              child: _ShortcutTile(
                                icon: Icons.assignment_outlined,
                                title: 'WO APKUK',
                                subtitle:
                                    '${data.woRemaining} sisa di shift ini',
                                onTap: _openWorkOrders,
                              ),
                            ),
                            const SizedBox(width: 10),
                            Expanded(
                              child: _ShortcutTile(
                                icon: Icons.location_on_outlined,
                                title: 'PASILA & P0',
                                subtitle: data.pasilaSummary,
                                onTap:
                                    widget.onOpenPasila ??
                                    () => showNotReady(context, 'PASILA & P0'),
                              ),
                            ),
                          ],
                        ),
                      ),
                    ],
                  ),
                ),
              ],
            ),
          ),
        ),
      ),
    );
  }
}

class _Header extends StatelessWidget {
  const _Header({required this.data, required this.onNotifications});

  final BerandaData data;
  final VoidCallback onNotifications;

  @override
  Widget build(BuildContext context) {
    return Container(
      color: AppColors.primary,
      padding: EdgeInsets.fromLTRB(
        AppSizes.screenPadding,
        MediaQuery.paddingOf(context).top + 20,
        AppSizes.screenPadding,
        16,
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Row(
            children: [
              Expanded(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text(
                      'TIM POSKO',
                      style: AppText.caption.copyWith(
                        color: AppColors.accentLabel,
                        letterSpacing: 12 * 0.08,
                      ),
                    ),
                    const SizedBox(height: 2),
                    Text(
                      data.teamName,
                      style: AppText.title.copyWith(
                        color: Colors.white,
                        fontWeight: FontWeight.w800,
                      ),
                    ),
                  ],
                ),
              ),
              Material(
                color: Colors.white.withValues(alpha: 0.12),
                borderRadius: BorderRadius.circular(AppSizes.radiusControl),
                child: IconButton(
                  tooltip: 'Notifikasi',
                  onPressed: onNotifications,
                  icon: Badge(
                    isLabelVisible: data.hasUnreadNotifications,
                    smallSize: 9,
                    backgroundColor: AppColors.accent,
                    child: const Icon(
                      Icons.notifications_none_rounded,
                      color: Colors.white,
                      size: 22,
                    ),
                  ),
                ),
              ),
            ],
          ),
          const SizedBox(height: 16),
          Row(
            children: [
              Container(
                padding: const EdgeInsets.symmetric(
                  horizontal: 12,
                  vertical: 6,
                ),
                decoration: BoxDecoration(
                  color: AppColors.accent,
                  borderRadius: BorderRadius.circular(999),
                ),
                child: Text(
                  data.shiftLabel,
                  style: AppText.body.copyWith(
                    color: AppColors.onAccent,
                    fontWeight: FontWeight.w800,
                  ),
                ),
              ),
              const SizedBox(width: 10),
              Expanded(
                child: Text(
                  data.shiftSchedule,
                  style: AppText.body.copyWith(color: AppColors.onPrimaryMuted),
                ),
              ),
            ],
          ),
        ],
      ),
    );
  }
}

class _ProgressCard extends StatelessWidget {
  const _ProgressCard({required this.data});

  final BerandaData data;

  @override
  Widget build(BuildContext context) {
    final mutedStyle = AppText.caption.copyWith(fontSize: 13);

    return Container(
      padding: const EdgeInsets.all(18),
      decoration: BoxDecoration(
        color: AppColors.surface,
        borderRadius: BorderRadius.circular(AppSizes.radiusSheet),
        boxShadow: const [
          BoxShadow(
            color: Color(0x1A0F1B2D),
            blurRadius: 24,
            offset: Offset(0, 8),
          ),
        ],
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Row(
            mainAxisAlignment: MainAxisAlignment.spaceBetween,
            children: [
              Flexible(
                child: Text(
                  'Progres WO APKUK',
                  style: AppText.label.copyWith(color: AppColors.textLabel),
                ),
              ),
              Text('Target ${data.woTarget} / shift', style: mutedStyle),
            ],
          ),
          const SizedBox(height: 14),
          Row(
            crossAxisAlignment: CrossAxisAlignment.baseline,
            textBaseline: TextBaseline.alphabetic,
            children: [
              Text(
                '${data.woDone}',
                style: AppText.display.copyWith(
                  fontSize: 36,
                  height: 40 / 36,
                  color: AppColors.primary,
                ),
              ),
              const SizedBox(width: 6),
              Text(
                '/ ${data.woTarget} selesai',
                style: AppText.titleSmall.copyWith(
                  fontWeight: FontWeight.w700,
                  color: AppColors.textSecondary,
                ),
              ),
            ],
          ),
          const SizedBox(height: 14),
          ExcludeSemantics(
            child: Row(
              children: [
                for (var i = 0; i < data.woTarget; i++) ...[
                  if (i > 0) const SizedBox(width: 4),
                  Expanded(
                    child: Container(
                      height: 8,
                      decoration: BoxDecoration(
                        color: _segmentColor(i),
                        borderRadius: BorderRadius.circular(4),
                      ),
                    ),
                  ),
                ],
              ],
            ),
          ),
          const SizedBox(height: 14),
          Wrap(
            spacing: 14,
            runSpacing: 4,
            children: [
              _LegendItem(AppColors.progressDone, 'Selesai ${data.woDone}'),
              _LegendItem(
                AppColors.progressActive,
                'Dikerjakan ${data.woInProgress}',
              ),
              _LegendItem(
                AppColors.progressPending,
                'Belum ${data.woNotStarted}',
              ),
            ],
          ),
        ],
      ),
    );
  }

  Color _segmentColor(int index) {
    if (index < data.woDone) return AppColors.progressDone;
    if (index < data.woDone + data.woInProgress) {
      return AppColors.progressActive;
    }
    return AppColors.progressPending;
  }
}

class _LegendItem extends StatelessWidget {
  const _LegendItem(this.color, this.label);

  final Color color;
  final String label;

  @override
  Widget build(BuildContext context) {
    return Row(
      mainAxisSize: MainAxisSize.min,
      children: [
        Container(
          width: 8,
          height: 8,
          decoration: BoxDecoration(
            color: color,
            borderRadius: BorderRadius.circular(2),
          ),
        ),
        const SizedBox(width: 6),
        Text(label, style: AppText.caption),
      ],
    );
  }
}

class _SyncBanner extends StatelessWidget {
  const _SyncBanner({required this.count, required this.onTap});

  final int count;
  final VoidCallback onTap;

  @override
  Widget build(BuildContext context) {
    final borderRadius = BorderRadius.circular(14);

    return Material(
      color: AppColors.syncWaitingBackground,
      shape: RoundedRectangleBorder(
        borderRadius: borderRadius,
        side: const BorderSide(color: AppColors.syncWaitingBorder),
      ),
      child: InkWell(
        borderRadius: borderRadius,
        onTap: onTap,
        child: Padding(
          padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 12),
          child: Row(
            children: [
              const Icon(
                Icons.schedule_rounded,
                size: 22,
                color: AppColors.syncWaitingIcon,
              ),
              const SizedBox(width: 12),
              Expanded(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text(
                      '$count laporan menunggu sinkronisasi',
                      style: AppText.body.copyWith(
                        fontWeight: FontWeight.w700,
                        color: AppColors.syncWaitingText,
                      ),
                    ),
                    Text(
                      'Tersimpan aman, dikirim otomatis saat ada sinyal',
                      style: AppText.caption.copyWith(
                        fontWeight: FontWeight.w500,
                        color: AppColors.syncWaitingText,
                      ),
                    ),
                  ],
                ),
              ),
              const SizedBox(width: 12),
              const Icon(
                Icons.chevron_right_rounded,
                size: 20,
                color: AppColors.syncWaitingIcon,
              ),
            ],
          ),
        ),
      ),
    );
  }
}

class _NextTaskCard extends StatelessWidget {
  const _NextTaskCard({required this.task, required this.onContinue});

  final NextTask? task;
  final VoidCallback onContinue;

  @override
  Widget build(BuildContext context) {
    final task = this.task;

    return Container(
      padding: const EdgeInsets.all(16),
      decoration: BoxDecoration(
        color: AppColors.surface,
        borderRadius: BorderRadius.circular(AppSizes.radiusCard),
        border: task == null
            ? Border.all(color: AppColors.border)
            : Border.all(color: AppColors.primary, width: 2),
      ),
      child: task == null
          ? Text(
              'Belum ada tugas pada shift ini.',
              style: AppText.body.copyWith(color: AppColors.textSecondary),
            )
          : Column(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                Row(
                  children: [
                    Expanded(child: Text(task.code, style: AppText.caption)),
                    const SizedBox(width: 8),
                    WoStatusChip(task.status),
                  ],
                ),
                const SizedBox(height: 12),
                Text(task.title, style: AppText.titleSmall),
                const SizedBox(height: 2),
                Text(
                  task.subtitle,
                  style: AppText.body.copyWith(
                    fontSize: 13,
                    color: AppColors.textSecondary,
                  ),
                ),
                const SizedBox(height: 12),
                FilledButton(
                  onPressed: onContinue,
                  style: FilledButton.styleFrom(
                    minimumSize: const Size.fromHeight(
                      AppSizes.buttonHeightSmall,
                    ),
                    textStyle: AppText.label,
                  ),
                  child: const Text('Lanjutkan pekerjaan'),
                ),
              ],
            ),
    );
  }
}

class _ShortcutTile extends StatelessWidget {
  const _ShortcutTile({
    required this.icon,
    required this.title,
    required this.subtitle,
    required this.onTap,
  });

  final IconData icon;
  final String title;
  final String subtitle;
  final VoidCallback onTap;

  @override
  Widget build(BuildContext context) {
    final borderRadius = BorderRadius.circular(AppSizes.radiusCard);

    return Material(
      color: AppColors.surface,
      borderRadius: borderRadius,
      child: InkWell(
        borderRadius: borderRadius,
        onTap: onTap,
        child: Padding(
          padding: const EdgeInsets.all(14),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Icon(icon, size: 24, color: AppColors.primary),
              const SizedBox(height: 8),
              Text(title, style: AppText.label),
              const SizedBox(height: 8),
              Text(
                subtitle,
                style: AppText.caption.copyWith(fontWeight: FontWeight.w500),
              ),
            ],
          ),
        ),
      ),
    );
  }
}
