import 'package:flutter/material.dart';
import 'package:flutter/services.dart';

import 'package:mobile/app/session_gate.dart';
import 'package:mobile/core/theme/app_colors.dart';
import 'package:mobile/core/theme/app_text.dart';
import 'package:mobile/core/theme/app_theme.dart';
import 'package:mobile/features/auth/data/field_auth.dart';
import 'package:mobile/features/posko/home/beranda_data.dart';
import 'package:mobile/features/work_orders/data/work_order_read_api.dart';
import 'package:mobile/features/work_orders/data/work_order_source.dart';
import 'package:mobile/features/work_orders/models/work_order.dart';
import 'package:mobile/shared/widgets/load_state.dart';
import 'package:mobile/shared/widgets/wo_status_chip.dart';

/// Beranda HARSUS, ROW, dan INSPEKSI. Gaya header sama dengan Beranda POSKO.
///
/// - HARSUS/ROW: ringkasan pekerjaan aktif tim dari `work-feed`.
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

  @override
  void initState() {
    super.initState();
    if (widget.source != null) _load();
  }

  Future<void> _load() async {
    final source = widget.source;
    if (source == null) return;
    setState(() {
      _loading = true;
      _error = null;
    });
    try {
      final items = await source.active();
      if (mounted) setState(() => _active = items);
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

  @override
  Widget build(BuildContext context) {
    final shift = CurrentShift.fromBootstrap(widget.session.bootstrap);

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
                      else
                        _WorkSummaryCard(
                          active: _active,
                          onOpen: widget.onOpenWork,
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
  const _Header({
    required this.role,
    required this.teamName,
    required this.shift,
  });

  final FieldRole role;
  final String teamName;
  final CurrentShift? shift;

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
