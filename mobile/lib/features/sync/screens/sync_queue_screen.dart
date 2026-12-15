import 'package:flutter/material.dart';

import 'package:mobile/core/api/api_client.dart';

import 'package:mobile/app/app_scope.dart';
import 'package:mobile/app/session_gate.dart';
import 'package:mobile/core/storage/outbox_repository.dart';
import 'package:mobile/core/sync/outbox_sync_engine.dart';
import 'package:mobile/core/theme/app_colors.dart';
import 'package:mobile/core/theme/app_text.dart';
import 'package:mobile/core/theme/app_theme.dart';
import 'package:mobile/core/time/wib_format.dart';
import 'package:mobile/shared/widgets/load_state.dart';
import 'package:mobile/shared/widgets/subpage_app_bar.dart';

/// Antrean kiriman akun yang login (spec §4.8): laporan yang belum
/// diterima server, statusnya, dan tombol Kirim Ulang.
class SyncQueueScreen extends StatefulWidget {
  const SyncQueueScreen({super.key, required this.ownerKey});

  /// `FieldSession.accountKey`: hanya antrean akun ini yang tampil.
  final String ownerKey;

  @override
  State<SyncQueueScreen> createState() => _SyncQueueScreenState();
}

class _SyncQueueScreenState extends State<SyncQueueScreen> {
  late final _services = AppScope.of(context);
  late final _outbox = OutboxRepository(_services.local, widget.ownerKey);
  List<OutboxEntry> _items = const [];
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
    if (mounted) setState(() {});
    if (!_services.sync.running) _load();
  }

  Future<void> _load() async {
    try {
      final items = await _outbox.pending();
      if (mounted) {
        setState(() {
          _items = items;
          _error = null;
          _loading = false;
        });
      }
    } on Object {
      if (mounted) {
        setState(() {
          _error = 'Antrean di HP tidak dapat dibaca. Coba lagi.';
          _loading = false;
        });
      }
    }
  }

  Future<void> _syncNow() async {
    final report = await _services.sync.requestSync();
    if (!mounted) return;
    if (report?.stop == SyncStop.sessionInvalid) {
      await endSessionAndShowLogin(
        context,
        'Sesi berakhir. Silakan login ulang dengan akun yang sama.',
      );
      return;
    }
    final message = switch (report?.stop) {
      SyncStop.offline => 'Belum ada sinyal ke server. Dicoba lagi otomatis.',
      SyncStop.misconfigured => 'Alamat server belum diatur di aplikasi.',
      _ when report != null && report.synced > 0 =>
        '${report.synced} laporan diterima server.',
      _ => null,
    };
    if (message != null) {
      ScaffoldMessenger.of(context)
        ..hideCurrentSnackBar()
        ..showSnackBar(SnackBar(content: Text(message)));
    }
    await _load();
  }

  Future<void> _retry(OutboxEntry entry) async {
    if (entry.uncertain) {
      await _outbox.requestReconciliationNow(entry.id);
    } else {
      await _outbox.retryNow(entry.id);
    }
    await _syncNow();
  }

  @override
  Widget build(BuildContext context) {
    final sync = _services.sync;
    final lastRun = sync.lastRunAt;
    return Scaffold(
      appBar: SubpageAppBar(
        title: 'Antrean kiriman',
        subtitle: lastRun == null
            ? 'Laporan tersimpan di HP ini'
            : 'Dicek ${formatWibTime(lastRun.toUtc().add(const Duration(hours: 7)))}',
        backTooltip: 'Kembali',
      ),
      body: RefreshIndicator(
        onRefresh: _syncNow,
        child: ListView(
          padding: const EdgeInsets.all(AppSizes.screenPadding),
          children: [
            if (_loading)
              const LoadingCard('Membaca antrean...')
            else if (_error != null)
              ErrorCard(message: _error!, onRetry: _load)
            else if (_items.isEmpty)
              Text(
                'Semua laporan sudah diterima server.',
                style: AppText.body.copyWith(color: AppColors.textSecondary),
              )
            else
              for (final entry in _items) ...[
                _EntryCard(entry: entry, onRetry: () => _retry(entry)),
                const SizedBox(height: 10),
              ],
          ],
        ),
      ),
      bottomNavigationBar: SafeArea(
        child: Padding(
          padding: const EdgeInsets.all(AppSizes.screenPadding),
          child: FilledButton.icon(
            onPressed: sync.running ? null : _syncNow,
            icon: const Icon(Icons.sync_rounded, size: 20),
            label: Text(sync.running ? 'Mengirim...' : 'Kirim sekarang'),
          ),
        ),
      ),
    );
  }
}

const _kindLabels = {
  'WO_START': 'Mulai pekerjaan',
  'WO_REPORT': 'Laporan pekerjaan',
  'WO_RESCHEDULE': 'Pengajuan reschedule',
  'WO_ESCALATION': 'Pengajuan limpahan',
  'WO_ISSUE': 'Laporan kendala',
  'PASILA_FINDING': 'Temuan PASILA',
  'PASILA_NIL': 'Laporan nihil PASILA',
  'PASILA_CLOSE': 'Penutupan PASILA',
  'INCIDENT_CREATE': 'Laporan gangguan',
  'INCIDENT_RECOVERY': 'Pelaporan pemulihan gangguan',
  'INCIDENT_CORRECTION': 'Koreksi laporan gangguan',
  'P0_CREATE': 'P0 lapangan',
  'P0_TO_FINDING': 'P0 dijadikan temuan',
};

class _EntryCard extends StatelessWidget {
  const _EntryCard({required this.entry, required this.onRetry});

  final OutboxEntry entry;
  final VoidCallback onRetry;

  (Color, Color) get _colors => switch (entry.state.submissionStatus) {
    SubmissionStatus.queued => (
      const Color(0xFFFEF3C7),
      const Color(0xFF92400E),
    ),
    SubmissionStatus.sending => (AppColors.primarySoft, AppColors.primary),
    SubmissionStatus.synced => (
      const Color(0xFFDCFCE7),
      const Color(0xFF166534),
    ),
    SubmissionStatus.failed => (const Color(0xFFFEE2E2), AppColors.danger),
  };

  /// 409 WP-04: bukan untuk dicoba ulang.
  bool get _isStale =>
      entry.state == OutboxState.actionRequired &&
      staleWorkOrderCodes.contains(
        (entry.fieldErrors['code'] is List &&
                (entry.fieldErrors['code'] as List).isNotEmpty)
            ? '${(entry.fieldErrors['code'] as List).first}'
            : null,
      );

  @override
  Widget build(BuildContext context) {
    final status = entry.state.submissionStatus;
    final (background, foreground) = _colors;
    final created = entry.createdAt.add(const Duration(hours: 7));
    final type = entry.payload['report_type'];
    return Container(
      padding: const EdgeInsets.all(14),
      decoration: BoxDecoration(
        color: AppColors.surface,
        borderRadius: BorderRadius.circular(AppSizes.radiusCard),
        border: Border.all(color: AppColors.border),
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Row(
            children: [
              Expanded(
                child: Text(
                  _kindLabels[entry.kind] ?? entry.kind,
                  style: AppText.label,
                ),
              ),
              Container(
                padding: const EdgeInsets.symmetric(horizontal: 8, vertical: 4),
                decoration: BoxDecoration(
                  color: background,
                  borderRadius: BorderRadius.circular(6),
                ),
                child: Text(
                  entry.needsAdmin
                      ? 'Perlu Pemeriksaan Admin'
                      : entry.uncertain
                      ? 'Hasil belum pasti'
                      : status.label,
                  style: AppText.caption.copyWith(
                    color: foreground,
                    fontWeight: FontWeight.w700,
                  ),
                ),
              ),
            ],
          ),
          const SizedBox(height: 4),
          Text(
            [
              if (type != null) '$type',
              'Disimpan ${formatWibDateTime(created)}',
              if (entry.lastAttemptAt != null)
                'Kirim ${formatWibDateTime(entry.lastAttemptAt!.add(const Duration(hours: 7)))}',
              if (entry.media.isNotEmpty) '${entry.media.length} foto',
            ].join(' · '),
            style: AppText.caption,
          ),
          Text(
            entry.state.label,
            style: AppText.caption.copyWith(color: AppColors.textMuted),
          ),
          if (entry.uncertain) ...[
            const SizedBox(height: 6),
            SelectableText(
              'client_request_id: ${entry.clientRequestId}',
              style: AppText.caption,
            ),
            if (entry.path.startsWith('work-orders/') ||
                entry.path.startsWith('pasila/'))
              SelectableText(
                'Target: ${entry.path.split('/')[1]}',
                style: AppText.caption,
              ),
          ],
          if (entry.lastError != null) ...[
            const SizedBox(height: 6),
            Text(
              entry.lastError!,
              style: AppText.caption.copyWith(
                color: status == SubmissionStatus.failed
                    ? AppColors.danger
                    : AppColors.textSecondary,
              ),
            ),
          ],
          if (_isStale) ...[
            const SizedBox(height: 8),
            Text(
              'Kiriman ini tidak dikirim ulang dan tidak dipindahkan ke '
              'target/siklus baru. Foto dan isian tetap tersimpan untuk '
              'ditinjau. Buka WO yang bersangkutan untuk membuat kiriman baru.',
              style: AppText.caption,
            ),
          ] else if (entry.state == OutboxState.actionRequired ||
              entry.state == OutboxState.retryableError) ...[
            const SizedBox(height: 8),
            OutlinedButton.icon(
              onPressed: onRetry,
              icon: const Icon(Icons.refresh_rounded, size: 18),
              label: Text(
                entry.uncertain
                    ? 'Periksa status (tanpa upload)'
                    : 'Kirim ulang',
              ),
            ),
          ],
          if (entry.state == OutboxState.rejectedValidation) ...[
            const SizedBox(height: 8),
            Text(
              'Data ditolak server dan tetap tersimpan di HP. Buat laporan '
              'baru dari Detail WO sesuai pesan di atas.',
              style: AppText.caption,
            ),
          ],
        ],
      ),
    );
  }
}
