import 'package:flutter/material.dart';
import 'package:flutter/services.dart';

import 'package:mobile/app/session_gate.dart';
import 'package:mobile/core/theme/app_colors.dart';
import 'package:mobile/core/theme/app_text.dart';
import 'package:mobile/core/theme/app_theme.dart';
import 'package:mobile/features/auth/data/field_auth.dart';
import 'package:mobile/core/time/wib_format.dart';
import 'package:mobile/features/posko/home/beranda_data.dart';
import 'package:mobile/features/role_home/team_day_summary.dart';
import 'package:mobile/features/work_orders/screens/detail_wo_screen.dart';
import 'package:mobile/features/work_orders/data/work_order_read_api.dart';
import 'package:mobile/features/work_orders/data/work_order_source.dart';
import 'package:mobile/features/work_orders/models/work_order.dart';
import 'package:mobile/shared/widgets/load_state.dart';
import 'package:mobile/shared/widgets/wo_status_chip.dart';

/// Beranda HARSUS, ROW, dan INSPEKSI. Gaya header sama dengan Beranda POSKO.
///
/// - HARSUS/ROW: dashboard tim. Pekerjaan aktif (`work-feed?scope=active`)
///   dan pekerjaan hari ini per jenis tindakan dan status
///   (`work-feed?scope=all&work_date=` tanggal operasional shift dari
///   `bootstrap`). Semua angka dari WO server; HP tidak menerbitkan WO.
/// - INSPEKSI: tidak menerima WO (kontrak `FieldWorkScope`), jadi [source]
///   wajib null dan layar ini tidak pernah memanggil API WO.
class TeamHomeScreen extends StatefulWidget {
  const TeamHomeScreen({
    super.key,
    required this.session,
    required this.role,
    required this.onOpenWork,
    this.source,
  }) : assert(
         role != FieldRole.inspeksi || source == null,
         'INSPEKSI tidak boleh mengakses Work Order.',
       );

  final FieldSession session;
  final FieldRole role;

  /// Pindah ke tab kerja utama (Pekerjaan / Inspeksi).
  final VoidCallback onOpenWork;

  /// Repository WO untuk HARSUS/ROW; null untuk INSPEKSI.
  final WorkOrderSource? source;

  @override
  State<TeamHomeScreen> createState() => _TeamHomeScreenState();
}

class _TeamHomeScreenState extends State<TeamHomeScreen> {
  List<WorkOrderItem> _active = const [];
  bool _loading = false;
  String? _error;

  /// Pekerjaan pada tanggal operasional shift berjalan.
  TeamDaySummary? _day;
  TeamDayLoad? _dayLoad;
  String? _dayError;

  /// Shift dari bootstrap sesi terbaru. RoleShell memperbarui sesi (dan
  /// bootstrap) saat aplikasi kembali aktif; tanggal operasional tidak
  /// pernah dihitung dari jam HP.
  CurrentShift? get _shift =>
      CurrentShift.fromBootstrap(widget.session.bootstrap);

  @override
  void initState() {
    super.initState();
    if (widget.source != null) _load();
  }

  @override
  void didUpdateWidget(TeamHomeScreen old) {
    super.didUpdateWidget(old);
    final before = CurrentShift.fromBootstrap(old.session.bootstrap)?.key;
    // Shift/tanggal operasional berganti: data hari sebelumnya dibuang.
    if (before != _shift?.key && widget.source != null) {
      setState(() {
        _day = null;
        _dayLoad = null;
      });
      _load();
    }
  }

  Future<void> _load() async {
    final source = widget.source;
    if (source == null) return;
    setState(() {
      _loading = true;
      _error = null;
    });
    final date = _shift?.operationalDate;
    final dayLoad = date == null || date.isEmpty
        ? null
        : _loadDay(source, date);
    try {
      // Halaman 1 aktif; offline jatuh ke cache HP.
      final page = await source.feed(WoFeedScope.active);
      if (mounted) setState(() => _active = page.items);
      await dayLoad;
    } on WorkOrderReadError catch (e) {
      if (e.sessionInvalid && mounted) {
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

  Future<void> _loadDay(WorkOrderSource source, String date) async {
    try {
      final load = await loadTeamDay(source, date);
      // Hasil tanggal lama yang datang terlambat tidak menimpa shift baru.
      if (!mounted || _shift?.operationalDate != date) return;
      setState(() {
        _day = TeamDaySummary.of(_ordered(load.items));
        _dayLoad = load;
        _dayError = null;
      });
    } on WorkOrderReadError catch (e) {
      // Sesi tidak berlaku ditangani pemuatan WO aktif.
      if (mounted) setState(() => _dayError = e.message);
    } on Exception {
      if (mounted) {
        setState(() => _dayError = 'Gagal memuat pekerjaan hari ini.');
      }
    }
  }

  /// Yang masih bisa dikerjakan dulu (urut batas waktu), lalu sisanya.
  static List<WorkOrderItem> _ordered(List<WorkOrderItem> items) {
    int rank(WorkOrderItem wo) => wo.canAct ? 0 : (wo.isClosed ? 2 : 1);
    final list = [...items];
    list.sort((a, b) {
      final r = rank(a).compareTo(rank(b));
      if (r != 0) return r;
      final ad = a.dueAt;
      final bd = b.dueAt;
      if (ad != null && bd != null && ad != bd) return ad.compareTo(bd);
      return a.code.compareTo(b.code);
    });
    return list;
  }

  Future<void> _openDetail(WorkOrderItem item) async {
    await Navigator.of(context).push(
      MaterialPageRoute<void>(
        builder: (_) => DetailWoScreen(item: item, source: widget.source),
      ),
    );
    if (mounted) await _load();
  }

  @override
  Widget build(BuildContext context) {
    final shift = _shift;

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
                  role: widget.role,
                  teamName: widget.session.teamName,
                  shift: shift,
                  fetchedAt: widget.session.bootstrapFetchedAt,
                ),
                Padding(
                  padding: const EdgeInsets.all(AppSizes.screenPadding),
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.stretch,
                    children: [
                      Text(
                        widget.role == FieldRole.inspeksi
                            ? 'TARGET HARI INI'
                            : 'PEKERJAAN TIM',
                        style: AppText.overline,
                      ),
                      const SizedBox(height: 8),
                      if (widget.role == FieldRole.inspeksi)
                        _InspectionCard(onOpen: widget.onOpenWork)
                      else if (_loading)
                        const LoadingCard('Memuat pekerjaan dari server...')
                      else if (_error != null)
                        ErrorCard(message: _error!, onRetry: _load)
                      else ...[
                        _WorkSummaryCard(
                          active: _active,
                          onOpen: widget.onOpenWork,
                        ),
                        if (shift != null) ...[
                          const SizedBox(height: 20),
                          Text(
                            'PEKERJAAN HARI INI · ${shift.dateLabel}'
                                .toUpperCase(),
                            style: AppText.overline,
                          ),
                          const SizedBox(height: 8),
                          if (_dayError != null)
                            ErrorCard(message: _dayError!, onRetry: _load)
                          else if (_day != null) ...[
                            if (_dayLoad?.cachedAt != null) ...[
                              _OfflineNote(cachedAt: _dayLoad!.cachedAt!),
                              const SizedBox(height: 8),
                            ] else if (_dayLoad?.incompleteReason != null) ...[
                              _IncompleteNote(
                                text: _dayLoad!.incompleteReason!,
                                onRetry: _load,
                              ),
                              const SizedBox(height: 8),
                            ],
                            _DaySummaryCard(
                              day: _day!,
                              partial: !(_dayLoad?.complete ?? true),
                            ),
                            for (final wo in _day!.items) ...[
                              const SizedBox(height: 8),
                              _DayItemCard(
                                item: wo,
                                onTap: () => _openDetail(wo),
                              ),
                            ],
                          ],
                        ],
                      ],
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
  const _Header({
    required this.role,
    required this.teamName,
    required this.shift,
    this.fetchedAt,
  });

  final FieldRole role;
  final String teamName;
  final CurrentShift? shift;

  /// Kapan data shift diunduh dari server (lihat
  /// `FieldSession.bootstrapFetchedAt`).
  final DateTime? fetchedAt;

  @override
  Widget build(BuildContext context) {
    final shift = this.shift;
    return Container(
      color: AppColors.primary,
      padding: EdgeInsets.fromLTRB(
        AppSizes.screenPadding,
        MediaQuery.paddingOf(context).top + 20,
        AppSizes.screenPadding,
        20,
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Text(
            role.label.toUpperCase(),
            style: AppText.caption.copyWith(
              color: AppColors.accentLabel,
              letterSpacing: 12 * 0.08,
            ),
          ),
          const SizedBox(height: 2),
          Text(
            teamName,
            style: AppText.title.copyWith(
              color: Colors.white,
              fontWeight: FontWeight.w800,
            ),
          ),
          if (shift != null) ...[
            const SizedBox(height: 16),
            Wrap(
              spacing: 10,
              runSpacing: 8,
              crossAxisAlignment: WrapCrossAlignment.center,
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
                    shift.label,
                    style: AppText.body.copyWith(
                      color: AppColors.onAccent,
                      fontWeight: FontWeight.w800,
                    ),
                  ),
                ),
                Text(
                  shift.dateLabel,
                  style: AppText.body.copyWith(color: AppColors.onPrimaryMuted),
                ),
              ],
            ),
            if (fetchedAt != null) ...[
              const SizedBox(height: 6),
              Text(
                'Data shift dari server, diperbarui '
                '${formatWibDateTime(fetchedAt!.toUtc().add(const Duration(hours: 7)))} WIB',
                style: AppText.caption.copyWith(
                  color: AppColors.onPrimaryMuted,
                ),
              ),
            ],
          ],
        ],
      ),
    );
  }
}

class _Card extends StatelessWidget {
  const _Card({required this.child});
  final Widget child;

  @override
  Widget build(BuildContext context) => Container(
    padding: const EdgeInsets.all(16),
    decoration: BoxDecoration(
      color: AppColors.surface,
      borderRadius: BorderRadius.circular(AppSizes.radiusCard),
      border: Border.all(color: AppColors.border),
    ),
    child: child,
  );
}

class _WorkSummaryCard extends StatelessWidget {
  const _WorkSummaryCard({required this.active, required this.onOpen});

  final List<WorkOrderItem> active;
  final VoidCallback onOpen;

  @override
  Widget build(BuildContext context) {
    final next = active.where((wo) => wo.canAct).firstOrNull;
    return _Card(
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          Row(
            crossAxisAlignment: CrossAxisAlignment.baseline,
            textBaseline: TextBaseline.alphabetic,
            children: [
              Text(
                '${active.length}',
                style: AppText.display.copyWith(
                  fontSize: 36,
                  height: 40 / 36,
                  color: AppColors.primary,
                ),
              ),
              const SizedBox(width: 6),
              Flexible(
                child: Text(
                  'pekerjaan aktif',
                  style: AppText.titleSmall.copyWith(
                    color: AppColors.textSecondary,
                  ),
                ),
              ),
            ],
          ),
          const SizedBox(height: 12),
          if (next == null)
            Text(
              'Belum ada pekerjaan yang perlu dikerjakan.',
              style: AppText.body.copyWith(color: AppColors.textSecondary),
            )
          else
            Row(
              children: [
                Expanded(
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Text('Berikutnya', style: AppText.caption),
                      Text(next.title, style: AppText.label),
                      Text(
                        '${next.workTypeLabel} · ${next.feeder}',
                        style: AppText.caption,
                      ),
                    ],
                  ),
                ),
                const SizedBox(width: 8),
                WoStatusChip(next.displayStatus),
              ],
            ),
          const SizedBox(height: 12),
          FilledButton(
            onPressed: onOpen,
            style: FilledButton.styleFrom(
              minimumSize: const Size.fromHeight(AppSizes.buttonHeightSmall),
              textStyle: AppText.label,
            ),
            child: const Text('Lihat pekerjaan'),
          ),
        ],
      ),
    );
  }
}

class _InspectionCard extends StatelessWidget {
  const _InspectionCard({required this.onOpen});

  final VoidCallback onOpen;

  @override
  Widget build(BuildContext context) {
    return _Card(
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          const Icon(
            Icons.fact_check_outlined,
            size: 28,
            color: AppColors.primary,
          ),
          const SizedBox(height: 10),
          Text('Minimal 1 temuan nyata per hari', style: AppText.titleSmall),
          const SizedBox(height: 6),
          // Target ditampilkan sebagai target, bukan dorongan membuat
          // temuan fiktif (DESIGN_BRIEF §5). Kunjungan tanpa temuan sah.
          Text(
            'Catat hasil kunjungan apa adanya. Kunjungan tanpa temuan tetap '
            'sah dicatat sebagai "Tidak Ada Temuan".',
            style: AppText.body.copyWith(color: AppColors.textSecondary),
          ),
          const SizedBox(height: 12),
          FilledButton(
            onPressed: onOpen,
            style: FilledButton.styleFrom(
              minimumSize: const Size.fromHeight(AppSizes.buttonHeightSmall),
              textStyle: AppText.label,
            ),
            child: const Text('Buka Inspeksi'),
          ),
        ],
      ),
    );
  }
}

class _OfflineNote extends StatelessWidget {
  const _OfflineNote({required this.cachedAt});

  final DateTime cachedAt;

  @override
  Widget build(BuildContext context) => Text(
    'Offline · angka di bawah hanya dari WO yang tersimpan di HP (diunduh '
    '${formatWibDateTime(cachedAt.toUtc().add(const Duration(hours: 7)))} '
    'WIB), bukan total terbaru server. Status terbaru bisa berbeda.',
    style: AppText.caption.copyWith(color: AppColors.textSecondary),
  );
}

/// Jumlah pekerjaan hari ini per jenis tindakan (ditetapkan Admin) dan per
/// status server.
class _DaySummaryCard extends StatelessWidget {
  const _DaySummaryCard({required this.day, required this.partial});

  final TeamDaySummary day;

  /// Angka hanya dari WO yang termuat (bukan total server).
  final bool partial;

  @override
  Widget build(BuildContext context) {
    if (day.total == 0) {
      return _Card(
        child: Text(
          partial
              ? 'Tidak ada pekerjaan hari ini di data yang tersimpan di HP.'
              : 'Belum ada pekerjaan yang dijadwalkan untuk hari ini.',
          style: AppText.body.copyWith(color: AppColors.textSecondary),
        ),
      );
    }
    Widget stat(String label, int value) => Expanded(
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Text(
            '$value',
            style: AppText.title.copyWith(fontWeight: FontWeight.w800),
          ),
          Text(label, style: AppText.caption),
        ],
      ),
    );
    return _Card(
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          Wrap(
            spacing: 8,
            runSpacing: 8,
            children: [
              for (final e in day.workTypes)
                Container(
                  padding: const EdgeInsets.symmetric(
                    horizontal: 10,
                    vertical: 5,
                  ),
                  decoration: BoxDecoration(
                    color: AppColors.primarySoft,
                    borderRadius: BorderRadius.circular(999),
                  ),
                  child: Text(
                    '${workTypeLabelOf(e.key)} ${e.value}',
                    style: AppText.label.copyWith(color: AppColors.primary),
                  ),
                ),
            ],
          ),
          const SizedBox(height: 14),
          Row(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              stat('Belum dikerjakan', day.notStarted),
              stat('Dikerjakan', day.inProgress),
              stat('Menunggu verifikasi', day.awaitingVerification),
              stat('Selesai', day.done),
            ],
          ),
          if (day.forwarded > 0 || day.cancelled > 0 || day.other > 0) ...[
            const SizedBox(height: 8),
            Text(
              [
                if (day.forwarded > 0)
                  '${day.forwarded} diteruskan ke tim lain',
                if (day.cancelled > 0) '${day.cancelled} dibatalkan',
                if (day.other > 0) '${day.other} berstatus reschedule/lainnya',
              ].join(' · '),
              style: AppText.caption,
            ),
          ],
          const SizedBox(height: 8),
          Text(
            partial
                ? 'Sebagian data: ${day.total} WO yang termuat, bukan total '
                      'hari ini.'
                : 'Total ${day.total} WO hari ini. "Selesai" hanya WO yang '
                      'tuntas; diteruskan dan dibatalkan tidak dihitung '
                      'selesai.',
            style: AppText.caption.copyWith(color: AppColors.textMuted),
          ),
        ],
      ),
    );
  }
}

class _DayItemCard extends StatelessWidget {
  const _DayItemCard({required this.item, required this.onTap});

  final WorkOrderItem item;
  final VoidCallback onTap;

  @override
  Widget build(BuildContext context) {
    return Material(
      color: AppColors.surface,
      shape: RoundedRectangleBorder(
        borderRadius: BorderRadius.circular(AppSizes.radiusCard),
        side: const BorderSide(color: AppColors.border),
      ),
      child: InkWell(
        borderRadius: BorderRadius.circular(AppSizes.radiusCard),
        onTap: onTap,
        child: Padding(
          padding: const EdgeInsets.all(14),
          child: Row(
            children: [
              Expanded(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text(
                      item.title,
                      style: AppText.label.copyWith(
                        fontWeight: FontWeight.w800,
                      ),
                    ),
                    const SizedBox(height: 2),
                    Text(
                      [
                        item.workTypeLabel,
                        item.feeder,
                        ?item.shiftName,
                      ].join(' · '),
                      style: AppText.caption,
                    ),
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
              const SizedBox(width: 8),
              WoStatusChip(item.displayStatus),
            ],
          ),
        ),
      ),
    );
  }
}

class _IncompleteNote extends StatelessWidget {
  const _IncompleteNote({required this.text, required this.onRetry});

  final String text;
  final VoidCallback onRetry;

  @override
  Widget build(BuildContext context) => Container(
    padding: const EdgeInsets.all(12),
    decoration: BoxDecoration(
      color: AppColors.syncWaitingBackground,
      borderRadius: BorderRadius.circular(AppSizes.radiusControl),
      border: Border.all(color: AppColors.syncWaitingBorder),
    ),
    child: Row(
      children: [
        Expanded(
          child: Text(
            'Data belum lengkap. $text',
            style: AppText.caption.copyWith(color: AppColors.syncWaitingText),
          ),
        ),
        TextButton(onPressed: onRetry, child: const Text('Muat ulang')),
      ],
    ),
  );
}
