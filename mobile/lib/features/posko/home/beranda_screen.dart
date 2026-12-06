import 'package:flutter/material.dart';
import 'package:flutter/services.dart';

import 'package:mobile/app/app_scope.dart';
import 'package:mobile/app/session_gate.dart';
import 'package:mobile/core/storage/outbox_store.dart';
import 'package:mobile/core/theme/app_colors.dart';
import 'package:mobile/core/theme/app_text.dart';
import 'package:mobile/core/theme/app_theme.dart';
import 'package:mobile/core/time/wib_format.dart';
import 'package:mobile/features/auth/data/field_auth.dart';
import 'package:mobile/features/posko/data/posko_ops_source.dart';
import 'package:mobile/features/posko/home/beranda_data.dart';
import 'package:mobile/features/sync/screens/sync_queue_screen.dart';
import 'package:mobile/features/work_orders/data/work_order_read_api.dart';
import 'package:mobile/features/work_orders/data/work_order_source.dart';
import 'package:mobile/features/work_orders/models/work_order.dart';
import 'package:mobile/features/work_orders/screens/daftar_wo_screen.dart';
import 'package:mobile/features/work_orders/screens/detail_wo_screen.dart';
import 'package:mobile/shared/widgets/load_state.dart';
import 'package:mobile/shared/widgets/not_ready.dart';
import 'package:mobile/shared/widgets/wo_status_chip.dart';

/// Beranda POSKO (artboard "2 · Beranda Shift") sebagai dashboard shift.
///
/// Semua angka dari API Laravel, tidak ada angka contoh:
/// - identitas dan shift: `bootstrap` (sesi login);
/// - progres WO APKUK dan pekerjaan aktif: `work-feed` (active + history);
/// - PASILA: `GET /pasila`; P0: `GET /p0`;
/// - status sinkronisasi: outbox SQLite akun ini.
///
/// Tiap bagian dimuat terpisah: bila PASILA gagal, WO tetap tampil. Saat
/// server tidak terjangkau, angka terakhir yang tersimpan di HP tampil
/// dengan waktu unduhnya. Navigasi bawah milik `RoleShell`.
class BerandaScreen extends StatefulWidget {
  const BerandaScreen({
    super.key,
    required this.session,
    required this.auth,
    this.source,
    this.ops,
    this.onOpenWorkOrders,
    this.onOpenPasila,
    this.onOpenP0,
    this.clock,
  });

  final FieldSession session;
  final FieldAuth auth;

  /// Diisi palsu di tes; bawaan membaca API dengan token sesi.
  final WorkOrderSource? source;

  /// PASILA dan P0. Bawaan `AppServices.poskoOpsFor`.
  final PoskoOpsSource? ops;

  /// Di dalam `RoleShell`: pindah ke tab Work Order. Null = buka Daftar WO
  /// sebagai halaman baru.
  final VoidCallback? onOpenWorkOrders;

  /// Di dalam `RoleShell`: pindah ke tab PASILA. Null = belum tersedia.
  final VoidCallback? onOpenPasila;

  /// Di dalam `RoleShell`: pindah ke tab P0. Null = belum tersedia.
  final VoidCallback? onOpenP0;

  /// Waktu sekarang (tes).
  final DateTime Function()? clock;

  @override
  State<BerandaScreen> createState() => _BerandaScreenState();
}

/// Hasil satu permintaan: nilai atau galat, tidak keduanya.
typedef _Result<T> = (T?, WorkOrderReadError?);

class _BerandaScreenState extends State<BerandaScreen> {
  late final _services = AppScope.of(context);
  late final WorkOrderSource _source =
      widget.source ?? _services.workOrdersFor(widget.session);
  late final PoskoOpsSource _ops =
      widget.ops ?? _services.poskoOpsFor(widget.session.token);

  /// Shift dari bootstrap sesi terbaru (diperbarui RoleShell).
  CurrentShift? get _shift =>
      CurrentShift.fromBootstrap(widget.session.bootstrap);

  late BerandaData _data = BerandaData.identity(
    poskoName: _poskoName,
    teamName: widget.session.teamName,
    shift: _shift,
  );

  /// Belum pernah ada data WO (server atau snapshot) untuk ditampilkan.
  bool _hasData = false;
  bool _loading = true;
  String? _woError;
  String? _pasilaError;
  String? _p0Error;

  /// Server tidak terjangkau; [_data] berasal dari snapshot bila
  /// [_snapshotAt] terisi.
  bool _offline = false;
  DateTime? _snapshotAt;

  /// Kiriman outbox akun ini yang belum diterima server.
  OutboxCounts? _outbox;

  DateTime _now() => (widget.clock ?? DateTime.now)();

  String get _poskoName => widget.session.poskoName ?? widget.session.teamName;

  @override
  void didUpdateWidget(BerandaScreen old) {
    super.didUpdateWidget(old);
    final before = CurrentShift.fromBootstrap(old.session.bootstrap)?.key;
    if (before != _shift?.key) {
      // Shift baru: angka shift lama tidak ditampilkan sebagai shift baru.
      setState(() {
        _data = BerandaData.identity(
          poskoName: _poskoName,
          teamName: widget.session.teamName,
          shift: _shift,
        );
        _hasData = false;
      });
      _load();
    }
  }

  @override
  void initState() {
    super.initState();
    _services.sync.addListener(_loadOutbox);
    _load();
  }

  @override
  void dispose() {
    _services.sync.removeListener(_loadOutbox);
    super.dispose();
  }

  Future<void> _loadOutbox() async {
    try {
      final counts = await _services.outbox.counts(widget.session.accountKey);
      if (mounted) setState(() => _outbox = counts);
    } on Object {
      // Hitungan hanya informasi; antrean tetap aman di SQLite.
      if (mounted) setState(() => _outbox = null);
    }
  }

  Future<_Result<T>> _try<T>(Future<T> Function() read) async {
    try {
      return (await read(), null);
    } on Object catch (e) {
      return (null, readErrorFrom(e));
    }
  }

  Future<void> _load() async {
    setState(() => _loading = true);
    _loadOutbox();

    final results = await Future.wait<Object>([
      _try(() => Future.wait([_source.active(), _source.history()])),
      _try(_ops.pasilaSessions),
      _try(_ops.p0Items),
    ]);
    if (!mounted) return;
    final (wo, woErr) = results[0] as _Result<List<List<WorkOrderItem>>>;
    final (pasila, pasilaErr) =
        results[1] as _Result<List<PasilaSessionSummary>>;
    final (p0, p0Err) = results[2] as _Result<List<P0Summary>>;

    final invalid = [
      woErr,
      pasilaErr,
      p0Err,
    ].where((e) => e?.sessionInvalid ?? false).firstOrNull;
    if (invalid != null) {
      // Token tidak berlaku / akun nonaktif: akhiri sesi, kembali ke Login.
      await endSessionAndShowLogin(context, invalid.message);
      return;
    }

    if (wo != null) {
      final data = BerandaData.fromApi(
        poskoName: _poskoName,
        teamName: widget.session.teamName,
        shift: _shift,
        active: wo[0],
        history: wo[1],
        pasilaSessions: pasila,
        p0Items: p0,
      );
      setState(() {
        _data = data;
        _hasData = true;
        _woError = null;
        _pasilaError = pasilaErr?.message;
        _p0Error = p0Err?.message;
        _offline = false;
        _snapshotAt = null;
        _loading = false;
      });
      _saveSnapshot(data);
      return;
    }

    if (woErr!.offline) {
      final snapshot = await _readSnapshot();
      if (!mounted) return;
      setState(() {
        _offline = true;
        if (snapshot != null) {
          _data = snapshot.$1;
          _snapshotAt = snapshot.$2;
          _hasData = true;
        }
        _woError = woErr.message;
        _pasilaError = null;
        _p0Error = null;
        _loading = false;
      });
      return;
    }

    setState(() {
      _woError = woErr.message;
      _offline = false;
      _pasilaError = pasilaErr?.message;
      _p0Error = p0Err?.message;
      // PASILA dan P0 tetap tampil walau work-feed gagal.
      _data = _data.copyWith(
        pasila: pasila == null
            ? null
            : PasilaCardData.fromSessions(_shift, pasila),
        p0: p0 == null ? null : P0ShiftProgress.fromItems(_shift, p0),
      );
      _loading = false;
    });
  }

  Future<void> _saveSnapshot(BerandaData data) async {
    final shift = _shift;
    if (shift == null) return;
    try {
      await _services.dashboardSnapshots.save(
        widget.session.accountKey,
        data.toSnapshot(shift: shift, fetchedAt: _now()),
      );
    } on Object {
      // Snapshot hanya pelengkap tampilan offline.
    }
  }

  /// Snapshot shift yang sama saja; angka shift lain menyesatkan.
  Future<(BerandaData, DateTime)?> _readSnapshot() async {
    final shift = _shift;
    if (shift == null) return null;
    try {
      final json = await _services.dashboardSnapshots.load(
        widget.session.accountKey,
      );
      final fetchedAt = DateTime.tryParse('${json?['fetched_at']}');
      if (json == null || json['shift'] != shift.key || fetchedAt == null) {
        return null;
      }
      return (
        BerandaData.fromSnapshot(
          json,
          poskoName: _poskoName,
          teamName: widget.session.teamName,
          shift: shift,
        ),
        fetchedAt,
      );
    } on Object {
      return null;
    }
  }

  void _openQueue() {
    Navigator.of(context).push(
      MaterialPageRoute<void>(
        builder: (_) => SyncQueueScreen(ownerKey: widget.session.accountKey),
      ),
    );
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

  String _wibTime(DateTime time) =>
      formatWibTime(time.toUtc().add(const Duration(hours: 7)));

  @override
  Widget build(BuildContext context) {
    final data = _data;
    final firstLoad = _loading && !_hasData;
    final p0 = data.p0;
    final pasilaUnavailable = data.pasila == null;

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
                      child: _ProgressCard(
                        progress: data.apkuk,
                        loading: firstLoad,
                        unavailable: !_hasData && !_loading,
                      ),
                    ),
                  ],
                ),
                Padding(
                  padding: const EdgeInsets.all(AppSizes.screenPadding),
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.stretch,
                    children: [
                      if (_offline) ...[
                        _OfflineBanner(
                          snapshotTime: _snapshotAt == null
                              ? null
                              : _wibTime(_snapshotAt!),
                          onRetry: _load,
                        ),
                        const SizedBox(height: 14),
                      ] else if (_woError != null) ...[
                        ErrorCard(message: _woError!, onRetry: _load),
                        const SizedBox(height: 14),
                      ],
                      IntrinsicHeight(
                        child: Row(
                          crossAxisAlignment: CrossAxisAlignment.stretch,
                          children: [
                            Expanded(
                              child: _StatTile(
                                label: 'Aktif',
                                value: _hasData ? '${data.activeCount}' : '–',
                                caption: _hasData
                                    ? '${data.activeInProgress} sedang dikerjakan'
                                    : firstLoad
                                    ? 'Memuat...'
                                    : 'Belum tersedia',
                                onTap: _openWorkOrders,
                              ),
                            ),
                            const SizedBox(width: 10),
                            Expanded(
                              child: _StatTile(
                                label: 'P0 selesai',
                                value: p0 == null || p0.total == 0
                                    ? '–'
                                    : '${p0.done}/${p0.total}',
                                caption: switch (p0) {
                                  null when firstLoad => 'Memuat...',
                                  null when _offline => 'Belum tersimpan di HP',
                                  null => _p0Error ?? 'Belum tersedia',
                                  P0ShiftProgress(total: 0) =>
                                    'Belum ada P0 shift ini',
                                  P0ShiftProgress(:final awaitingVerification)
                                      when awaitingVerification > 0 =>
                                    '$awaitingVerification menunggu verifikasi',
                                  _ => 'Diverifikasi Admin',
                                },
                                error: p0 == null && _p0Error != null,
                                onTap:
                                    widget.onOpenP0 ??
                                    () => showNotReady(context, 'P0'),
                              ),
                            ),
                          ],
                        ),
                      ),
                      const SizedBox(height: 10),
                      _PasilaCard(
                        data: data.pasila,
                        message: !pasilaUnavailable
                            ? null
                            : firstLoad
                            ? 'Memuat status patroli...'
                            : _offline
                            ? 'Status patroli belum tersimpan di HP'
                            : _pasilaError ?? 'Belum tersedia',
                        error: pasilaUnavailable && _pasilaError != null,
                        onTap:
                            widget.onOpenPasila ??
                            () => showNotReady(context, 'PASILA'),
                      ),
                      const SizedBox(height: 10),
                      _SyncStatusCard(counts: _outbox, onTap: _openQueue),
                      const SizedBox(height: 18),
                      Text('TUGAS BERIKUTNYA', style: AppText.overline),
                      const SizedBox(height: 8),
                      if (firstLoad)
                        const LoadingCard('Memuat pekerjaan dari server...')
                      else if (_offline)
                        const _InfoCard(
                          'Detail tugas perlu sinyal. Laporan yang dibuat '
                          'tetap tersimpan di HP.',
                        )
                      else if (_woError != null)
                        const _InfoCard('Daftar pekerjaan belum dapat dimuat.')
                      else
                        _NextTaskCard(
                          task: data.nextTask,
                          onContinue: _openNextTask,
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
    final showTeam = data.teamName != data.poskoName && data.teamName != '-';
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
                      data.poskoName,
                      style: AppText.title.copyWith(
                        color: Colors.white,
                        fontWeight: FontWeight.w800,
                      ),
                    ),
                    if (showTeam)
                      Text(
                        data.teamName,
                        style: AppText.body.copyWith(
                          color: AppColors.onPrimaryMuted,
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
  const _ProgressCard({
    required this.progress,
    required this.loading,
    required this.unavailable,
  });

  final ApkukProgress progress;
  final bool loading;
  final bool unavailable;

  @override
  Widget build(BuildContext context) {
    final mutedStyle = AppText.caption.copyWith(fontSize: 13);
    final empty = !loading && !unavailable && progress.total == 0;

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
              if (!loading && !unavailable)
                Text('${progress.total} WO shift ini', style: mutedStyle),
            ],
          ),
          const SizedBox(height: 14),
          if (loading)
            Text(
              'Memuat progres dari server...',
              style: AppText.body.copyWith(color: AppColors.textSecondary),
            )
          else if (unavailable)
            Text(
              'Progres belum dapat dimuat.',
              style: AppText.body.copyWith(color: AppColors.textSecondary),
            )
          else if (empty)
            Text(
              'Belum ada WO APKUK untuk shift ini.',
              style: AppText.body.copyWith(color: AppColors.textSecondary),
            )
          else ...[
            Row(
              crossAxisAlignment: CrossAxisAlignment.baseline,
              textBaseline: TextBaseline.alphabetic,
              children: [
                Text(
                  '${progress.done}',
                  style: AppText.display.copyWith(
                    fontSize: 36,
                    height: 40 / 36,
                    color: AppColors.primary,
                  ),
                ),
                const SizedBox(width: 6),
                Text(
                  '/ ${progress.total} selesai',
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
                  for (var i = 0; i < progress.total; i++) ...[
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
                _LegendItem(AppColors.progressDone, 'Selesai ${progress.done}'),
                _LegendItem(
                  AppColors.progressActive,
                  'Dikerjakan ${progress.inProgress}',
                ),
                _LegendItem(
                  AppColors.progressPending,
                  'Belum ${progress.notStarted}',
                ),
              ],
            ),
          ],
        ],
      ),
    );
  }

  Color _segmentColor(int index) {
    if (index < progress.done) return AppColors.progressDone;
    if (index < progress.done + progress.inProgress) {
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

/// Kartu angka (Aktif, P0 selesai).
class _StatTile extends StatelessWidget {
  const _StatTile({
    required this.label,
    required this.value,
    required this.caption,
    required this.onTap,
    this.error = false,
  });

  final String label;
  final String value;
  final String caption;
  final VoidCallback onTap;
  final bool error;

  @override
  Widget build(BuildContext context) {
    final borderRadius = BorderRadius.circular(AppSizes.radiusCard);
    return Material(
      color: AppColors.surface,
      shape: RoundedRectangleBorder(
        borderRadius: borderRadius,
        side: const BorderSide(color: AppColors.border),
      ),
      child: InkWell(
        borderRadius: borderRadius,
        onTap: onTap,
        child: Padding(
          padding: const EdgeInsets.all(14),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Text(label, style: AppText.label),
              const SizedBox(height: 6),
              Text(
                value,
                style: AppText.title.copyWith(
                  color: AppColors.primary,
                  fontWeight: FontWeight.w800,
                ),
              ),
              const SizedBox(height: 4),
              Text(
                caption,
                style: AppText.caption.copyWith(
                  fontWeight: FontWeight.w500,
                  color: error ? AppColors.danger : null,
                ),
              ),
            ],
          ),
        ),
      ),
    );
  }
}

class _PasilaCard extends StatelessWidget {
  const _PasilaCard({
    required this.data,
    required this.message,
    required this.onTap,
    this.error = false,
  });

  /// Null = data tidak tersedia; [message] menjelaskan sebabnya.
  final PasilaCardData? data;
  final String? message;
  final VoidCallback onTap;
  final bool error;

  @override
  Widget build(BuildContext context) {
    final borderRadius = BorderRadius.circular(AppSizes.radiusCard);
    final data = this.data;
    final detail = data?.detail;
    return Material(
      color: AppColors.surface,
      shape: RoundedRectangleBorder(
        borderRadius: borderRadius,
        side: const BorderSide(color: AppColors.border),
      ),
      child: InkWell(
        borderRadius: borderRadius,
        onTap: onTap,
        child: Padding(
          padding: const EdgeInsets.all(14),
          child: Row(
            children: [
              Icon(
                data?.done ?? false
                    ? Icons.task_alt_rounded
                    : Icons.location_on_outlined,
                size: 24,
                color: data?.done ?? false
                    ? AppColors.progressDone
                    : AppColors.primary,
              ),
              const SizedBox(width: 12),
              Expanded(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text('PASILA', style: AppText.label),
                    const SizedBox(height: 2),
                    Text(
                      data?.status ?? message ?? '',
                      style: AppText.body.copyWith(
                        color: error
                            ? AppColors.danger
                            : AppColors.textSecondary,
                      ),
                    ),
                    if (detail != null) Text(detail, style: AppText.caption),
                  ],
                ),
              ),
              const Icon(
                Icons.chevron_right_rounded,
                color: AppColors.textMuted,
              ),
            ],
          ),
        ),
      ),
    );
  }
}

/// Status outbox akun ini: menunggu, gagal, atau semua terkirim.
class _SyncStatusCard extends StatelessWidget {
  const _SyncStatusCard({required this.counts, required this.onTap});

  /// Null = antrean di HP tidak dapat dibaca.
  final OutboxCounts? counts;
  final VoidCallback onTap;

  @override
  Widget build(BuildContext context) {
    final counts = this.counts;
    final (
      IconData icon,
      Color bg,
      Color border,
      Color fg,
      String title,
      String subtitle,
    ) = switch (counts) {
      null => (
        Icons.help_outline_rounded,
        AppColors.surface,
        AppColors.border,
        AppColors.textSecondary,
        'Status kiriman tidak dapat dibaca',
        'Laporan di HP tidak dihapus. Buka antrean untuk memeriksa.',
      ),
      OutboxCounts(:final failed) when failed > 0 => (
        Icons.error_outline_rounded,
        const Color(0xFFFEF2F2),
        const Color(0xFFFECACA),
        AppColors.danger,
        '$failed laporan gagal terkirim',
        [
          'Perlu tindakan di Antrean kiriman',
          if (counts.waiting > 0) '${counts.waiting} lainnya menunggu',
        ].join(' · '),
      ),
      OutboxCounts(:final waiting) when waiting > 0 => (
        Icons.cloud_upload_outlined,
        AppColors.syncWaitingBackground,
        AppColors.syncWaitingBorder,
        AppColors.syncWaitingText,
        '$waiting laporan menunggu sinkronisasi',
        'Tersimpan aman, dikirim otomatis saat ada sinyal',
      ),
      _ => (
        Icons.cloud_done_outlined,
        AppColors.surface,
        AppColors.border,
        AppColors.progressDone,
        'Semua laporan sudah terkirim',
        'Tidak ada laporan tertunda di HP ini',
      ),
    };
    final borderRadius = BorderRadius.circular(14);

    return Material(
      color: bg,
      shape: RoundedRectangleBorder(
        borderRadius: borderRadius,
        side: BorderSide(color: border),
      ),
      child: InkWell(
        borderRadius: borderRadius,
        onTap: onTap,
        child: Padding(
          padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 12),
          child: Row(
            children: [
              Icon(icon, size: 22, color: fg),
              const SizedBox(width: 12),
              Expanded(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text(
                      title,
                      style: AppText.body.copyWith(
                        fontWeight: FontWeight.w700,
                        color: fg == AppColors.progressDone
                            ? AppColors.textPrimary
                            : fg,
                      ),
                    ),
                    Text(
                      subtitle,
                      style: AppText.caption.copyWith(
                        fontWeight: FontWeight.w500,
                      ),
                    ),
                  ],
                ),
              ),
              const SizedBox(width: 12),
              Icon(Icons.chevron_right_rounded, size: 20, color: fg),
            ],
          ),
        ),
      ),
    );
  }
}

class _OfflineBanner extends StatelessWidget {
  const _OfflineBanner({required this.snapshotTime, required this.onRetry});

  /// `14:05 WIB`, atau null bila belum ada data tersimpan untuk shift ini.
  final String? snapshotTime;
  final VoidCallback onRetry;

  @override
  Widget build(BuildContext context) {
    return Container(
      padding: const EdgeInsets.fromLTRB(14, 12, 6, 12),
      decoration: BoxDecoration(
        color: const Color(0xFFF1F5F9),
        borderRadius: BorderRadius.circular(14),
        border: Border.all(color: AppColors.borderStrong),
      ),
      child: Row(
        children: [
          const Icon(
            Icons.wifi_off_rounded,
            size: 22,
            color: AppColors.textSecondary,
          ),
          const SizedBox(width: 12),
          Expanded(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text(
                  'Offline · server tidak terjangkau',
                  style: AppText.body.copyWith(fontWeight: FontWeight.w700),
                ),
                Text(
                  snapshotTime == null
                      ? 'Belum ada data shift ini yang tersimpan di HP.'
                      : 'Menampilkan data terakhir pukul $snapshotTime.',
                  style: AppText.caption.copyWith(fontWeight: FontWeight.w500),
                ),
              ],
            ),
          ),
          TextButton(onPressed: onRetry, child: const Text('Coba lagi')),
        ],
      ),
    );
  }
}

class _InfoCard extends StatelessWidget {
  const _InfoCard(this.message);

  final String message;

  @override
  Widget build(BuildContext context) {
    return Container(
      padding: const EdgeInsets.all(16),
      decoration: BoxDecoration(
        color: AppColors.surface,
        borderRadius: BorderRadius.circular(AppSizes.radiusCard),
        border: Border.all(color: AppColors.border),
      ),
      child: Text(
        message,
        style: AppText.body.copyWith(color: AppColors.textSecondary),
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
