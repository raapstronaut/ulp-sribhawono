import 'package:flutter/material.dart';

import 'package:mobile/features/work_orders/models/work_order.dart';
import 'package:mobile/features/work_orders/data/work_order_read_api.dart';
import 'package:mobile/features/work_orders/data/work_order_source.dart';
import 'package:mobile/core/time/wib_format.dart';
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

  /// Cakupan server yang ditampilkan filter ini. "Selesai" = semua WO yang
  /// sudah ditutup (selesai, diteruskan, dibatalkan) = `scope=history`.
  bool shows(WoFeedScope scope) => switch (this) {
    _WoFilter.semua => true,
    _WoFilter.aktif => scope == WoFeedScope.active,
    _WoFilter.selesai => scope == WoFeedScope.history,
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

/// Halaman-halaman yang sudah dimuat untuk satu cakupan server.
class _Feed {
  _Feed(this.scope);

  final WoFeedScope scope;
  List<WorkOrderItem> items = const [];
  int page = 0;
  int lastPage = 1;
  int total = 0;
  int skipped = 0;
  DateTime? cachedAt;
  bool loadingMore = false;

  bool get hasMore => cachedAt == null && page < lastPage;

  void reset(WorkOrderPage first) {
    items = first.items;
    page = first.page;
    lastPage = first.lastPage;
    total = first.total;
    skipped = first.skipped;
    cachedAt = first.cachedAt;
  }

  void append(WorkOrderPage next) {
    final seen = {for (final wo in items) wo.id};
    // Data bisa bergeser di antara dua halaman; WO yang sama tidak diulang.
    items = [...items, ...next.items.where((wo) => !seen.contains(wo.id))];
    page = next.page;
    lastPage = next.lastPage;
    total = next.total;
    skipped += next.skipped;
  }
}

/// Artboard desain "3 · Daftar WO APKUK". WO aktif (urut batas waktu)
/// lalu riwayat, dari `GET /work-feed`. Dipakai POSKO, ROW, dan HARSUS;
/// navigasi bawah milik `RoleShell`.
///
/// - Filter server: cakupan `active`/`history` (pil Aktif/Selesai), jumlah
///   dari `meta.total`. Halaman berikutnya dimuat dengan tombol.
/// - Filter status dan tanggal kerja diterapkan di HP pada WO yang sudah
///   dimuat, karena `work-feed` belum menerima parameter itu.
/// - Offline: daftar terakhir dari cache HP dengan waktu unduhnya.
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
  late final List<_Feed> _feeds = [
    if (widget.scope != WoListScope.history) _Feed(WoFeedScope.active),
    if (widget.scope != WoListScope.active) _Feed(WoFeedScope.history),
  ];

  /// Filter lokal (null = semua).
  WoStatus? _status;
  String? _date;

  bool _loading = true;
  String? _error;

  @override
  void initState() {
    super.initState();
    _load();
  }

  List<WorkOrderItem> get _loaded => [for (final f in _feeds) ...f.items];

  /// True bila sesi diakhiri (layar sudah berpindah ke Login).
  Future<bool> _endIfSessionInvalid(Object error) async {
    final e = readErrorFrom(error);
    if (e.sessionInvalid && mounted) {
      // Token tidak berlaku / akun nonaktif: akhiri sesi, kembali ke Login.
      await endSessionAndShowLogin(context, e.message);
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
      final pages = await Future.wait([
        for (final feed in _feeds) widget.source.feed(feed.scope),
      ]);
      if (!mounted) return;
      setState(() {
        for (final (i, feed) in _feeds.indexed) {
          feed.reset(pages[i]);
        }
        _dropStaleFilters();
      });
    } on Object catch (e) {
      if (await _endIfSessionInvalid(e)) return;
      if (mounted) setState(() => _error = readErrorFrom(e).message);
    } finally {
      if (mounted) setState(() => _loading = false);
    }
  }

  Future<void> _loadMore(_Feed feed) async {
    if (feed.loadingMore || !feed.hasMore) return;
    setState(() => feed.loadingMore = true);
    try {
      final next = await widget.source.feed(feed.scope, page: feed.page + 1);
      if (mounted) setState(() => feed.append(next));
    } on Object catch (e) {
      if (await _endIfSessionInvalid(e) || !mounted) return;
      ScaffoldMessenger.of(context)
        ..hideCurrentSnackBar()
        ..showSnackBar(SnackBar(content: Text(readErrorFrom(e).message)));
    } finally {
      if (mounted) setState(() => feed.loadingMore = false);
    }
  }

  /// Pilihan filter lokal yang tidak lagi ada di data dibuang.
  void _dropStaleFilters() {
    final loaded = _loaded;
    if (_status != null && !loaded.any((wo) => wo.displayStatus == _status)) {
      _status = null;
    }
    if (_date != null && !loaded.any((wo) => wo.workDate == _date)) {
      _date = null;
    }
  }

  bool _matchesLocal(WorkOrderItem wo) =>
      (_status == null || wo.displayStatus == _status) &&
      (_date == null || wo.workDate == _date);

  Future<void> _openDetail(WorkOrderItem item) async {
    await Navigator.of(context).push(
      MaterialPageRoute(
        builder: (_) => DetailWoScreen(item: item, source: widget.source),
      ),
    );
    if (mounted) _load();
  }

  Widget _message(String text) => Padding(
    padding: const EdgeInsets.all(32),
    child: Text(
      text,
      textAlign: TextAlign.center,
      style: AppText.body.copyWith(color: AppColors.textSecondary),
    ),
  );

  Widget _loadMoreButton(_Feed feed) => OutlinedButton.icon(
    onPressed: feed.loadingMore ? null : () => _loadMore(feed),
    icon: feed.loadingMore
        ? const SizedBox(
            width: 18,
            height: 18,
            child: CircularProgressIndicator(strokeWidth: 2),
          )
        : const Icon(Icons.expand_more_rounded, size: 20),
    label: Text(
      feed.loadingMore
          ? 'Memuat...'
          : 'Muat lebih banyak '
                '${feed.scope == WoFeedScope.active ? 'WO aktif' : 'riwayat'} '
                '(${feed.items.length} dari ${feed.total})',
    ),
  );

  Widget _buildList() {
    if (_loading && _loaded.isEmpty) {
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

    final shown = _feeds.where((f) => _filter.shows(f.scope)).toList();
    final cachedAt = shown.map((f) => f.cachedAt).nonNulls.firstOrNull;
    final skipped = shown.fold(0, (n, f) => n + f.skipped);
    final localFilter = _status != null || _date != null;
    final notices = <Widget>[
      if (cachedAt != null)
        _Notice(
          icon: Icons.wifi_off_rounded,
          text:
              'Offline · daftar tersimpan di HP, diunduh '
              '${formatWibDateTime(cachedAt.toUtc().add(const Duration(hours: 7)))} WIB. '
              'Tarik ke bawah untuk memuat ulang.',
        ),
      if (skipped > 0)
        _Notice(
          icon: Icons.shield_outlined,
          text:
              '$skipped WO tidak ditampilkan karena datanya tidak sesuai '
              'cakupan tim akun ini.',
        ),
      if (localFilter && shown.any((f) => f.hasMore))
        const _Notice(
          icon: Icons.filter_alt_outlined,
          text:
              'Filter status/tanggal hanya menyaring WO yang sudah dimuat. '
              'Muat halaman berikutnya untuk melihat sisanya.',
        ),
    ];

    final cards = <Widget>[];
    final buttons = <Widget>[];
    for (final feed in shown) {
      for (final item in feed.items.where(_matchesLocal)) {
        cards.add(_WorkOrderCard(item: item, onTap: () => _openDetail(item)));
      }
      if (feed.hasMore) {
        // Tombol tepat setelah WO cakupannya (aktif sebelum riwayat).
        cards.add(_loadMoreButton(feed));
        buttons.add(cards.last);
      }
    }
    final empty = cards.length == buttons.length;

    return ListView(
      padding: const EdgeInsets.fromLTRB(
        AppSizes.screenPadding,
        0,
        AppSizes.screenPadding,
        12,
      ),
      children: [
        for (final notice in notices) ...[notice, const SizedBox(height: 10)],
        if (empty)
          _message(
            localFilter || widget.scope == WoListScope.all
                ? 'Tidak ada WO pada filter ini.'
                : widget.scope == WoListScope.active
                ? 'Belum ada pekerjaan aktif.'
                : 'Belum ada riwayat pekerjaan.',
          ),
        for (final card in cards) ...[card, const SizedBox(height: 10)],
      ],
    );
  }

  int _count(_WoFilter filter) =>
      _feeds.where((f) => filter.shows(f.scope)).fold(0, (n, f) => n + f.total);

  @override
  Widget build(BuildContext context) {
    final loaded = _loaded;
    // Reschedule massal sisa WO APKUK hanya untuk daftar Work Order POSKO;
    // ROW/HARSUS mengajukan reschedule per WO dari Detail.
    final hasActive =
        widget.scope == WoListScope.all && loaded.any((wo) => wo.canAct);
    final statuses = {for (final wo in loaded) wo.displayStatus}.toList()
      ..sort((a, b) => a.index.compareTo(b.index));
    final dates = {for (final wo in loaded) ?wo.workDate}.toList()
      ..sort((a, b) => b.compareTo(a));

    return Scaffold(
      appBar: SubpageAppBar(
        title: widget.title,
        subtitle: widget.subtitle,
        backTooltip: widget.showBack ? 'Kembali ke beranda' : null,
      ),
      body: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          Padding(
            padding: const EdgeInsets.symmetric(
              horizontal: AppSizes.screenPadding,
              vertical: 8,
            ),
            // Wrap: pil turun ke baris baru bila font HP diperbesar.
            child: Wrap(
              spacing: 8,
              children: [
                if (widget.scope == WoListScope.all)
                  for (final filter in _WoFilter.values)
                    _FilterPill(
                      label: '${filter.label} ${_count(filter)}',
                      selected: filter == _filter,
                      onTap: () => setState(() => _filter = filter),
                    ),
                if (statuses.length > 1 || _status != null)
                  _MenuPill<WoStatus>(
                    tooltip: 'Filter status',
                    label: _status?.label ?? 'Status',
                    selected: _status != null,
                    options: {for (final st in statuses) st: st.label},
                    onSelected: (value) => setState(() => _status = value),
                  ),
                if (dates.length > 1 || _date != null)
                  _MenuPill<String>(
                    tooltip: 'Filter tanggal kerja',
                    label: _date == null ? 'Tanggal' : formatDateLabel(_date!),
                    selected: _date != null,
                    options: {for (final d in dates) d: formatDateLabel(d)},
                    onSelected: (value) => setState(() => _date = value),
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

/// Pil dengan menu pilihan; "Semua" mengosongkan filter.
class _MenuPill<T extends Object> extends StatelessWidget {
  const _MenuPill({
    required this.tooltip,
    required this.label,
    required this.selected,
    required this.options,
    required this.onSelected,
  });

  final String tooltip;
  final String label;
  final bool selected;
  final Map<T, String> options;
  final ValueChanged<T?> onSelected;

  @override
  Widget build(BuildContext context) {
    return PopupMenuButton<Object>(
      tooltip: tooltip,
      onSelected: (value) => onSelected(value is T ? value : null),
      itemBuilder: (_) => [
        const PopupMenuItem<Object>(value: _allOption, child: Text('Semua')),
        for (final entry in options.entries)
          PopupMenuItem<Object>(value: entry.key, child: Text(entry.value)),
      ],
      child: IgnorePointer(
        child: _FilterPill(label: '$label ▾', selected: selected, onTap: () {}),
      ),
    );
  }
}

/// Pilihan "Semua" pada [_MenuPill].
const _allOption = Object();

class _Notice extends StatelessWidget {
  const _Notice({required this.icon, required this.text});

  final IconData icon;
  final String text;

  @override
  Widget build(BuildContext context) {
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
          Icon(icon, size: 20, color: AppColors.textSecondary),
          const SizedBox(width: 10),
          Expanded(
            child: Text(
              text,
              style: AppText.caption.copyWith(fontWeight: FontWeight.w500),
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
                          // ROW: jadwal per hari, tanpa urutan shift.
                          if (item.isRow && item.workDate != null)
                            formatDateLabel(item.workDate!),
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
