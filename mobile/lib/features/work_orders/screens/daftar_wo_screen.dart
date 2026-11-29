import 'package:flutter/material.dart';

import 'package:mobile/features/work_orders/models/work_order.dart';
import 'package:mobile/features/work_orders/data/work_order_read_api.dart';
import 'package:mobile/features/work_orders/data/work_order_source.dart';
import 'package:mobile/core/theme/app_colors.dart';
import 'package:mobile/core/theme/app_text.dart';
import 'package:mobile/core/theme/app_theme.dart';
import 'package:mobile/shared/widgets/load_state.dart';
import 'package:mobile/shared/widgets/not_ready.dart';
import 'package:mobile/shared/widgets/subpage_app_bar.dart';
import 'package:mobile/shared/widgets/wo_status_chip.dart';
import 'package:mobile/features/work_orders/screens/detail_wo_screen.dart';
import 'package:mobile/app/session_gate.dart';

enum _WoFilter {
  semua('Semua'),
  aktif('Aktif'),
  selesai('Selesai');

  const _WoFilter(this.label);

  final String label;

  /// "Selesai" = semua WO yang sudah ditutup (selesai, diteruskan, dibatalkan).
  bool matches(WorkOrderItem item) => switch (this) {
    _WoFilter.semua => true,
    _WoFilter.aktif => !item.isClosed,
    _WoFilter.selesai => item.isClosed,
  };
}

/// Cakupan daftar WO.
enum WoListScope {
  /// Aktif lalu riwayat, dengan pil filter (POSKO "Work Order").
  all,

  /// Hanya WO berjalan (ROW/HARSUS "Pekerjaan").
  active,

  /// Hanya WO yang sudah ditutup (ROW/HARSUS "Histori").
  history,
}

/// Artboard desain "3 · Daftar WO APKUK". WO aktif (urut batas waktu)
/// lalu riwayat, dari `GET /work-feed`. Dipakai POSKO, ROW, dan HARSUS;
/// navigasi bawah milik `RoleShell`.
class DaftarWoScreen extends StatefulWidget {
  const DaftarWoScreen({
    super.key,
    required this.source,
    required this.subtitle,
    this.title = 'WO APKUK',
    this.scope = WoListScope.all,
    this.showBack = true,
  });

  final WorkOrderSource source;
  final String title;
  final String subtitle;
  final WoListScope scope;

  /// False saat dipakai sebagai tab utama (tanpa tombol kembali).
  final bool showBack;

  @override
  State<DaftarWoScreen> createState() => _DaftarWoScreenState();
}

class _DaftarWoScreenState extends State<DaftarWoScreen> {
  _WoFilter _filter = _WoFilter.semua;
  List<WorkOrderItem> _items = const [];
  bool _loading = true;
  String? _error;

  @override
  void initState() {
    super.initState();
    _load();
  }

  Future<void> _load() async {
    setState(() {
      _loading = true;
      _error = null;
    });
    try {
      final results = await Future.wait([
        if (widget.scope != WoListScope.history) widget.source.active(),
        if (widget.scope != WoListScope.active) widget.source.history(),
      ]);
      if (!mounted) return;
      setState(() => _items = [for (final list in results) ...list]);
    } on WorkOrderReadError catch (e) {
      if (e.sessionInvalid && mounted) {
        // Token tidak berlaku / akun nonaktif: akhiri sesi, kembali ke Login.
        await endSessionAndShowLogin(context, e.message);
        return;
      }
      if (mounted) setState(() => _error = e.message);
    } on Exception {
      if (mounted) setState(() => _error = 'Gagal memuat daftar WO.');
    } finally {
      if (mounted) setState(() => _loading = false);
    }
  }

  Future<void> _openDetail(WorkOrderItem item) async {
    await Navigator.of(context).push(
      MaterialPageRoute(
        builder: (_) => DetailWoScreen(item: item, source: widget.source),
      ),
    );
    if (mounted) _load();
  }

  Widget _buildList() {
    if (_loading && _items.isEmpty) {
      return ListView(
        padding: const EdgeInsets.all(AppSizes.screenPadding),
        children: const [LoadingCard('Memuat daftar WO...')],
      );
    }
    if (_error != null) {
      return ListView(
        padding: const EdgeInsets.all(AppSizes.screenPadding),
        children: [ErrorCard(message: _error!, onRetry: _load)],
      );
    }

    final visible = _items.where(_filter.matches).toList();
    if (visible.isEmpty) {
      return ListView(
        children: [
          Padding(
            padding: const EdgeInsets.all(32),
            child: Text(
              widget.scope == WoListScope.all
                  ? 'Tidak ada WO pada filter ini.'
                  : widget.scope == WoListScope.active
                  ? 'Belum ada pekerjaan aktif.'
                  : 'Belum ada riwayat pekerjaan.',
              textAlign: TextAlign.center,
              style: AppText.body.copyWith(color: AppColors.textSecondary),
            ),
          ),
        ],
      );
    }
    return ListView.separated(
      padding: const EdgeInsets.fromLTRB(
        AppSizes.screenPadding,
        0,
        AppSizes.screenPadding,
        12,
      ),
      itemCount: visible.length,
      separatorBuilder: (_, _) => const SizedBox(height: 10),
      itemBuilder: (context, index) => _WorkOrderCard(
        item: visible[index],
        onTap: () => _openDetail(visible[index]),
      ),
    );
  }

  @override
  Widget build(BuildContext context) {
    final hasActive = _items.any((wo) => wo.canAct);

    return Scaffold(
      appBar: SubpageAppBar(
        title: widget.title,
        subtitle: widget.subtitle,
        backTooltip: widget.showBack ? 'Kembali ke beranda' : null,
      ),
      body: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          if (widget.scope == WoListScope.all)
            Padding(
              padding: const EdgeInsets.symmetric(
                horizontal: AppSizes.screenPadding,
                vertical: 8,
              ),
              // Wrap: pil turun ke baris baru bila font HP diperbesar.
              child: Wrap(
                spacing: 8,
                children: [
                  for (final filter in _WoFilter.values)
                    _FilterPill(
                      label:
                          '${filter.label} '
                          '${_items.where(filter.matches).length}',
                      selected: filter == _filter,
                      onTap: () => setState(() => _filter = filter),
                    ),
                ],
              ),
            ),
          Expanded(
            child: RefreshIndicator(onRefresh: _load, child: _buildList()),
          ),
          if (hasActive)
            Container(
              padding: const EdgeInsets.symmetric(
                horizontal: AppSizes.screenPadding,
                vertical: 10,
              ),
              decoration: const BoxDecoration(
                color: AppColors.surface,
                border: Border(top: BorderSide(color: AppColors.border)),
              ),
              child: OutlinedButton.icon(
                onPressed: () => showNotReady(context, 'Form reschedule'),
                icon: const Icon(Icons.calendar_month_outlined, size: 20),
                label: const Text('Ajukan reschedule sisa WO'),
              ),
            ),
        ],
      ),
    );
  }
}

class _FilterPill extends StatelessWidget {
  const _FilterPill({
    required this.label,
    required this.selected,
    required this.onTap,
  });

  final String label;
  final bool selected;
  final VoidCallback onTap;

  @override
  Widget build(BuildContext context) {
    return Semantics(
      button: true,
      selected: selected,
      // Area sentuh 44 walau pil yang terlihat setinggi 36.
      child: InkWell(
        onTap: onTap,
        borderRadius: BorderRadius.circular(999),
        child: Padding(
          padding: const EdgeInsets.symmetric(vertical: 4),
          child: Container(
            height: 36,
            alignment: Alignment.center,
            padding: const EdgeInsets.symmetric(horizontal: 14),
            decoration: BoxDecoration(
              color: selected ? AppColors.primary : AppColors.surface,
              borderRadius: BorderRadius.circular(999),
              border: Border.all(
                color: selected ? AppColors.primary : AppColors.borderStrong,
                width: 1.5,
              ),
            ),
            child: Text(
              label,
              style: AppText.body.copyWith(
                fontSize: 13,
                fontWeight: FontWeight.w700,
                color: selected ? Colors.white : AppColors.textLabel,
              ),
            ),
          ),
        ),
      ),
    );
  }
}

class _WorkOrderCard extends StatelessWidget {
  const _WorkOrderCard({required this.item, required this.onTap});

  final WorkOrderItem item;
  final VoidCallback onTap;

  @override
  Widget build(BuildContext context) {
    final isDone = item.isClosed;
    final isActive = item.status == WoStatus.dikerjakan;
    final status = item.displayStatus;
    final borderRadius = BorderRadius.circular(AppSizes.radiusCard);

    return Opacity(
      opacity: isDone ? 0.78 : 1,
      child: Material(
        color: AppColors.surface,
        shape: RoundedRectangleBorder(
          borderRadius: borderRadius,
          side: isActive
              ? const BorderSide(color: AppColors.progressActive, width: 2)
              : const BorderSide(color: AppColors.border),
        ),
        child: InkWell(
          borderRadius: borderRadius,
          onTap: onTap,
          child: Padding(
            padding: const EdgeInsets.all(14),
            child: Row(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                _RouteOrderBadge(order: item.routeOrder, status: status),
                const SizedBox(width: 12),
                Expanded(
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Row(
                        children: [
                          Expanded(
                            child: Text(
                              item.title,
                              style: AppText.label.copyWith(
                                fontSize: 16,
                                fontWeight: FontWeight.w800,
                              ),
                            ),
                          ),
                          const SizedBox(width: 8),
                          WoStatusChip(status),
                        ],
                      ),
                      const SizedBox(height: 4),
                      Text(
                        [
                          item.feeder,
                          if (item.targetQuantity != null)
                            'Kurang ${item.targetQuantity} APKUK'
                          else
                            item.workTypeLabel,
                        ].join(' · '),
                        style: AppText.body.copyWith(
                          fontSize: 13,
                          color: AppColors.textSecondary,
                        ),
                      ),
                      const SizedBox(height: 4),
                      Text(
                        item.code,
                        style: AppText.caption.copyWith(
                          fontSize: 11,
                          color: AppColors.textMuted,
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

class _RouteOrderBadge extends StatelessWidget {
  const _RouteOrderBadge({required this.order, required this.status});

  /// Null untuk WO yang sudah ditutup: tampil ikon centang.
  final int? order;
  final WoStatus status;

  @override
  Widget build(BuildContext context) {
    final isDone = order == null;
    final ringColor = status.accent;

    return Container(
      width: 32,
      height: 32,
      alignment: Alignment.center,
      decoration: BoxDecoration(
        shape: BoxShape.circle,
        color: isDone ? status.background : AppColors.background,
        border: isDone ? null : Border.all(color: ringColor, width: 2),
      ),
      child: isDone
          ? Icon(Icons.check_rounded, size: 18, color: status.foreground)
          : Text(
              '$order',
              style: AppText.body.copyWith(
                fontWeight: FontWeight.w800,
                color: ringColor,
              ),
            ),
    );
  }
}
