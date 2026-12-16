import 'dart:async';

import 'package:flutter/material.dart';

import 'package:mobile/core/features/feature_capabilities.dart';
import 'package:mobile/shared/widgets/feature_notice.dart';
import 'package:mobile/shared/widgets/server_photos.dart';
import 'package:mobile/core/api/api_client.dart';

import 'package:mobile/app/app_scope.dart';
import 'package:mobile/app/session_gate.dart';
import 'package:mobile/core/theme/app_colors.dart';
import 'package:mobile/core/theme/app_text.dart';
import 'package:mobile/core/theme/app_theme.dart';
import 'package:mobile/core/time/wib_format.dart';
import 'package:mobile/features/auth/data/field_auth.dart';
import 'package:mobile/features/pasila/data/pasila_api.dart';
import 'package:mobile/features/pasila/screens/pasila_forms.dart' show InfoBox;
import 'package:mobile/features/pasila/screens/pasila_screens.dart';
import 'package:mobile/features/posko/data/p0_source.dart';
import 'package:mobile/features/posko/home/p0_field_forms.dart';
import 'package:mobile/features/posko/data/posko_ops_source.dart';
import 'package:mobile/features/posko/home/beranda_data.dart';
import 'package:mobile/features/work_orders/data/work_order_read_api.dart';
import 'package:mobile/features/work_orders/data/work_order_source.dart';
import 'package:mobile/features/work_orders/screens/detail_wo_screen.dart';
import 'package:mobile/shared/widgets/load_state.dart';
import 'package:mobile/shared/widgets/subpage_app_bar.dart';
import 'package:mobile/shared/widgets/wo_status_chip.dart';

DateTime _wib(DateTime t) => t.toUtc().add(const Duration(hours: 7));

const _rulesNote =
    'P0 hanya dikerjakan POSKO, tidak termasuk kuota enam WO APKUK, dan '
    'tidak dapat dilimpahkan. Hasil pekerjaan diverifikasi Admin di Web.';

/// Tab P0 (khusus POSKO).
///
/// Daftar dari `GET /p0`: hanya P0 yang sudah sah menjadi WO P0 milik Posko
/// tim (usulan yang menunggu ACC atau ditolak tidak dikirim server).
/// Detail, pelaksanaan, foto BEFORE/AFTER, GPS, personel, reschedule, dan
/// kendala memakai Detail WO bersama (`/work-orders/{id}`). Aplikasi tidak
/// menyetujui, menolak, atau melimpahkan P0.
class P0Screen extends StatefulWidget {
  const P0Screen({
    super.key,
    required this.session,
    this.source,
    this.workOrders,
    this.pasila,
  });

  final FieldSession session;

  /// Bawaan `AppServices.p0For`.
  final P0Source? source;

  /// Bawaan `AppServices.workOrdersFor`.
  final WorkOrderSource? workOrders;

  /// Bawaan `AppServices.pasilaFor`.
  final PasilaSource? pasila;

  @override
  State<P0Screen> createState() => _P0ScreenState();
}

class _P0ScreenState extends State<P0Screen> {
  late final _services = AppScope.of(context);
  late final P0Source _source =
      widget.source ?? _services.p0For(widget.session);
  late final WorkOrderSource _workOrders =
      widget.workOrders ?? _services.workOrdersFor(widget.session);

  /// Shift dari bootstrap sesi terbaru (diperbarui RoleShell).
  CurrentShift? get _shift =>
      CurrentShift.fromBootstrap(widget.session.bootstrap);

  List<P0Summary> _items = const [];
  int _page = 0;
  int _lastPage = 1;
  DateTime? _cachedAt;
  bool _loading = true;
  bool _loadingMore = false;
  String? _error;
  P0Filter _filter = P0Filter.active;

  @override
  void didUpdateWidget(P0Screen old) {
    super.didUpdateWidget(old);
    final before = CurrentShift.fromBootstrap(old.session.bootstrap)?.key;
    if (before != _shift?.key) _load();
  }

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
      final page = await _source.page();
      if (!mounted) return;
      setState(() {
        _items = page.items;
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
      final page = await _source.page(page: _page + 1);
      if (!mounted) return;
      final seen = {for (final p0 in _items) p0.id};
      setState(() {
        _items = [..._items, ...page.items.where((p) => !seen.contains(p.id))];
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

  Future<void> _open(P0Summary p0) async {
    await Navigator.of(context).push(
      MaterialPageRoute<void>(
        builder: (_) => DetailWoScreen(
          item: workOrderFromP0(p0),
          source: _workOrders,
          header: P0ContextCard(
            p0: p0,
            onOpenPasila: isWorkOrderId(p0.sessionId)
                ? () => _openPasila(p0)
                : null,
            onConvertToFinding: p0.isActive ? () => _convert(p0) : null,
            convertUnavailableReason: widget.session.features.reasonFor(
              Feature.fieldP0,
            ),
            token: widget.session.token,
          ),
        ),
      ),
    );
    if (mounted) unawaited(_load());
  }

  Future<void> _convert(P0Summary p0) async {
    await Navigator.of(context).push<bool>(
      MaterialPageRoute(
        builder: (_) => P0ToFindingScreen(session: widget.session, p0: p0),
      ),
    );
  }

  Future<void> _openPasila(P0Summary p0) => Navigator.of(context).push(
    MaterialPageRoute<void>(
      builder: (_) => PasilaSessionScreen(
        session: widget.session,
        sessionId: p0.sessionId,
        source: widget.pasila ?? _services.pasilaFor(widget.session),
      ),
    ),
  );

  /// Null bila semua halaman `/p0` sudah termuat dari server. `/p0`
  /// berhalaman 30 dan belum punya ringkasan server, jadi angka dari daftar
  /// parsial tidak boleh tampil sebagai total shift.
  String? get _partialNote {
    if (_cachedAt != null) {
      return 'Offline: dihitung dari ${_items.length} P0 yang tersimpan di '
          'HP, bukan data terbaru server.';
    }
    if (_page < _lastPage) {
      return 'Sebagian data: dihitung dari ${_items.length} P0 yang sudah '
          'dimuat (halaman $_page dari $_lastPage). Muat P0 sebelumnya '
          'untuk melengkapi.';
    }
    return null;
  }

  @override
  Widget build(BuildContext context) {
    final visible = _items.where(_filter.matches).toList();
    return Scaffold(
      appBar: const SubpageAppBar(
        title: 'P0',
        subtitle: 'Pekerjaan POSKO dari PASILA atau WO harian',
      ),
      body: RefreshIndicator(
        onRefresh: _load,
        child: ListView(
          physics: const AlwaysScrollableScrollPhysics(),
          padding: const EdgeInsets.all(AppSizes.screenPadding),
          children: [
            if (_cachedAt != null) ...[
              InfoBox(
                'Offline · daftar P0 tersimpan di HP, diunduh '
                '${formatWibDateTime(_wib(_cachedAt!))} WIB. Status terbaru '
                'bisa berbeda.',
                warning: true,
              ),
              const SizedBox(height: 12),
            ],
            if (_loading && _items.isEmpty)
              const LoadingCard('Memuat P0...')
            else if (_error != null)
              ErrorCard(message: _error!, onRetry: _load)
            else ...[
              _ShiftProgressCard(
                shift: _shift,
                count: P0ShiftCount.of(
                  _items,
                  operationalDate: _shift?.operationalDate,
                  shiftCode: _shift?.code,
                ),
                partialNote: _partialNote,
              ),
              const SizedBox(height: 12),
              _FilterBar(
                selected: _filter,
                counts: {
                  for (final f in P0Filter.values)
                    f: _items.where(f.matches).length,
                },
                onSelected: (f) => setState(() => _filter = f),
              ),
              if (_partialNote != null) ...[
                const SizedBox(height: 6),
                Text(
                  'Jumlah per kelompok dari P0 yang sudah dimuat di HP.',
                  style: AppText.caption.copyWith(color: AppColors.textMuted),
                ),
              ],
              const SizedBox(height: 12),
              if (_items.isEmpty)
                const _EmptyState(
                  title: 'Belum ada P0 yang ditugaskan',
                  body:
                      'P0 tampil setelah sah menjadi pekerjaan POSKO (P0 '
                      'manual Admin atau usulan yang sudah di-ACC). Tarik '
                      'layar ke bawah untuk memuat ulang.',
                )
              else if (visible.isEmpty)
                _EmptyState(
                  title: 'Tidak ada P0 ${_filter.label.toLowerCase()}',
                  body: 'Pilih kelompok lain untuk melihat P0 lainnya.',
                ),
              for (final p0 in visible) ...[
                _P0Card(p0: p0, onTap: () => _open(p0)),
                const SizedBox(height: 10),
              ],
              if (_cachedAt == null && _page < _lastPage)
                OutlinedButton(
                  onPressed: _loadingMore ? null : _loadMore,
                  child: Text(
                    _loadingMore ? 'Memuat...' : 'Muat P0 sebelumnya',
                  ),
                ),
            ],
          ],
        ),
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
    ),
    child: child,
  );
}

/// Progres P0 shift berjalan. Tanpa target minimal: penyebut adalah P0 yang
/// benar-benar ditugaskan di shift ini.
class _ShiftProgressCard extends StatelessWidget {
  const _ShiftProgressCard({
    required this.shift,
    required this.count,
    this.partialNote,
  });

  final CurrentShift? shift;
  final P0ShiftCount count;

  /// Terisi bila angka dihitung dari data yang belum lengkap.
  final String? partialNote;

  @override
  Widget build(BuildContext context) {
    final s = shift;
    return _Card(
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Text('PROGRES P0 SHIFT INI', style: AppText.overline),
          const SizedBox(height: 4),
          Text(
            s == null
                ? 'Shift berjalan belum diketahui'
                : '${s.label} · ${s.dateLabel}',
            style: AppText.caption,
          ),
          const SizedBox(height: 12),
          if (s == null)
            Text(
              'Data shift belum dikirim server. Login ulang untuk memuat '
              'shift berjalan.',
              style: AppText.body.copyWith(color: AppColors.textSecondary),
            )
          else if (count.total == 0)
            Text(
              partialNote == null
                  ? 'Belum ada P0 ditugaskan pada shift ini.'
                  : 'Belum ada P0 shift ini di data yang sudah dimuat.',
              style: AppText.body.copyWith(color: AppColors.textSecondary),
            )
          else ...[
            Text(
              partialNote == null
                  ? '${count.done}/${count.total} selesai'
                  : '${count.done}/${count.total} selesai (data termuat)',
              style: AppText.title.copyWith(fontWeight: FontWeight.w800),
            ),
            const SizedBox(height: 8),
            ClipRRect(
              borderRadius: BorderRadius.circular(4),
              child: LinearProgressIndicator(
                value: count.done / count.total,
                minHeight: 8,
                backgroundColor: AppColors.background,
              ),
            ),
            const SizedBox(height: 10),
            Wrap(
              spacing: 16,
              runSpacing: 4,
              children: [
                Text('Aktif ${count.active}', style: AppText.caption),
                Text(
                  'Menunggu verifikasi ${count.awaitingVerification}',
                  style: AppText.caption,
                ),
              ],
            ),
          ],
          if (count.notContinued > 0) ...[
            const SizedBox(height: 6),
            Text(
              '${count.notContinued} WO P0 dibatalkan/diteruskan (tidak '
              'dihitung).',
              style: AppText.caption,
            ),
          ],
          if (partialNote != null) ...[
            const SizedBox(height: 8),
            Text(
              partialNote!,
              style: AppText.caption.copyWith(
                color: AppColors.syncWaitingText,
                fontWeight: FontWeight.w600,
              ),
            ),
          ],
          const SizedBox(height: 10),
          Text(
            'Selesai = sudah diverifikasi Admin. P0 tidak punya target '
            'minimal dan tidak termasuk kuota enam WO APKUK.',
            style: AppText.caption.copyWith(color: AppColors.textMuted),
          ),
        ],
      ),
    );
  }
}

class _FilterBar extends StatelessWidget {
  const _FilterBar({
    required this.selected,
    required this.counts,
    required this.onSelected,
  });

  final P0Filter selected;
  final Map<P0Filter, int> counts;
  final ValueChanged<P0Filter> onSelected;

  @override
  Widget build(BuildContext context) => Wrap(
    spacing: 8,
    runSpacing: 8,
    children: [
      for (final f in P0Filter.values)
        ChoiceChip(
          label: Text('${f.label} (${counts[f] ?? 0})'),
          selected: f == selected,
          onSelected: (_) => onSelected(f),
        ),
    ],
  );
}

class _EmptyState extends StatelessWidget {
  const _EmptyState({required this.title, required this.body});

  final String title;
  final String body;

  @override
  Widget build(BuildContext context) => Padding(
    padding: const EdgeInsets.symmetric(vertical: 24),
    child: Column(
      children: [
        const Icon(
          Icons.task_alt_outlined,
          size: 48,
          color: AppColors.textMuted,
        ),
        const SizedBox(height: 12),
        Text(title, textAlign: TextAlign.center, style: AppText.title),
        const SizedBox(height: 8),
        Text(body, textAlign: TextAlign.center, style: AppText.body),
      ],
    ),
  );
}

class _P0Card extends StatelessWidget {
  const _P0Card({required this.p0, required this.onTap});

  final P0Summary p0;
  final VoidCallback onTap;

  @override
  Widget build(BuildContext context) {
    final schedule = [
      if (p0.workDate != null) formatDateLabel(p0.workDate!),
      if (p0.shiftCode != null) 'Shift ${p0.shiftCode}',
    ].join(' · ');
    return Material(
      color: AppColors.surface,
      borderRadius: BorderRadius.circular(AppSizes.radiusCard),
      child: InkWell(
        borderRadius: BorderRadius.circular(AppSizes.radiusCard),
        onTap: onTap,
        child: Padding(
          padding: const EdgeInsets.all(16),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Row(
                children: [
                  Expanded(child: Text(p0.code, style: AppText.title)),
                  const Icon(Icons.chevron_right),
                ],
              ),
              const SizedBox(height: 8),
              WoStatusChip(WoStatus.fromApi(p0.workOrderStatus)),
              const SizedBox(height: 10),
              Text(
                p0.description.isEmpty ? '-' : p0.description,
                style: AppText.body,
              ),
              const SizedBox(height: 8),
              Text(
                'Section ${p0.section.isEmpty ? '-' : p0.section} · '
                '${p0.feeder.isEmpty ? '-' : p0.feeder}',
                style: AppText.caption,
              ),
              Text(
                p0.hasPasilaSession
                    ? '${p0.sourceLabel} · PASILA ${p0.sessionCode}'
                    : 'P0 dari WO harian'
                          '${p0.sourceWorkOrderCode.isEmpty ? '' : ' ${p0.sourceWorkOrderCode}'}',
                style: AppText.caption,
              ),
              if (schedule.isNotEmpty || p0.workOrderCode.isNotEmpty)
                Text(
                  [
                    if (p0.workOrderCode.isNotEmpty) p0.workOrderCode,
                    if (schedule.isNotEmpty) schedule,
                  ].join(' · '),
                  style: AppText.caption,
                ),
            ],
          ),
        ),
      ),
    );
  }
}

/// Konteks P0 di Detail WO: sesi PASILA, Section, dan sumber temuan.
/// Hanya dibaca; tidak ada aksi persetujuan di aplikasi.
class P0ContextCard extends StatelessWidget {
  const P0ContextCard({
    super.key,
    required this.p0,
    this.onOpenPasila,
    this.onConvertToFinding,
    this.convertUnavailableReason,
    this.token,
  });

  final P0Summary p0;

  /// Token akun untuk mengambil foto temuan sumber dari server; null = tanpa foto.
  final String? token;

  /// Null bila ID sesi PASILA tidak tersedia.
  final VoidCallback? onOpenPasila;

  /// Mengubah P0 yang tidak dapat diselesaikan menjadi temuan lapangan
  /// (WP-03). Null = tidak ditawarkan.
  final VoidCallback? onConvertToFinding;

  /// Alasan (bootstrap `features.field_p0`) tombol dinonaktifkan; null = aktif.
  final String? convertUnavailableReason;

  @override
  Widget build(BuildContext context) {
    Widget field(String label, String value) => Padding(
      padding: const EdgeInsets.only(top: 10),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Text(
            label,
            style: AppText.caption.copyWith(color: AppColors.textMuted),
          ),
          const SizedBox(height: 2),
          Text(
            value.isEmpty ? '-' : value,
            style: AppText.body.copyWith(fontWeight: FontWeight.w700),
          ),
        ],
      ),
    );
    return _Card(
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          Text('P0 · SUMBER & SESI PASILA', style: AppText.overline),
          field('Kode P0', p0.code),
          field('Tahap', p0.stageLabel),
          field('Sumber temuan', p0.sourceLabel),
          field('Uraian', p0.description),
          if (token != null && p0.id.isNotEmpty)
            ServerPhotoSection(
              key: ValueKey('p0_photos_${p0.id}'),
              token: token!,
              title: 'Foto temuan sumber',
              load: (api, token) async {
                final response = await api.get(
                  'p0/${Uri.encodeComponent(p0.id)}',
                  token: token,
                  parse: asJsonObject,
                );
                final finding = response.data['finding'];
                return ServerPhotoRef.p0Photos(
                  p0.id,
                  finding is Map ? finding['photos'] : null,
                );
              },
            ),
          field(
            'Section · Penyulang',
            '${p0.section.isEmpty ? '-' : p0.section} · '
                '${p0.feeder.isEmpty ? '-' : p0.feeder}',
          ),
          if (p0.hasPasilaSession)
            field('Sesi PASILA', p0.sessionCode)
          else
            field(
              'Asal',
              p0.sourceWorkOrderCode.isEmpty
                  ? 'WO harian (tanpa sesi PASILA)'
                  : 'WO harian ${p0.sourceWorkOrderCode} (tanpa sesi PASILA)',
            ),
          const SizedBox(height: 12),
          if (p0.hasPasilaSession) ...[
            OutlinedButton.icon(
              onPressed: onOpenPasila,
              icon: const Icon(Icons.shield_outlined, size: 20),
              label: const Text('Buka sesi PASILA'),
            ),
            const SizedBox(height: 12),
          ],
          if (p0.isActive && onConvertToFinding != null) ...[
            OutlinedButton.icon(
              onPressed: convertUnavailableReason == null
                  ? onConvertToFinding
                  : null,
              icon: const Icon(Icons.flag_outlined, size: 20),
              label: const Text('Tidak dapat diselesaikan: jadikan temuan'),
            ),
            if (convertUnavailableReason != null) ...[
              const SizedBox(height: 8),
              FeatureNotice(
                convertUnavailableReason!,
                title: 'P0 lapangan belum aktif',
              ),
            ],
            const SizedBox(height: 12),
          ],
          const InfoBox(_rulesNote),
        ],
      ),
    );
  }
}
