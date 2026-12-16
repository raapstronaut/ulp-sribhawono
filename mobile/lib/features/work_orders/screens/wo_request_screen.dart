import 'dart:async';

import 'package:flutter/material.dart';

import 'package:mobile/core/features/feature_capabilities.dart';
import 'package:mobile/shared/widgets/feature_notice.dart';

import 'package:mobile/app/app_scope.dart';
import 'package:mobile/core/theme/app_colors.dart';
import 'package:mobile/core/theme/app_text.dart';
import 'package:mobile/core/theme/app_theme.dart';
import 'package:mobile/core/time/wib_format.dart';
import 'package:mobile/features/auth/data/field_auth.dart';
import 'package:mobile/features/work_orders/data/wo_request_submitter.dart';
import 'package:mobile/features/work_orders/data/work_order_actions.dart';
import 'package:mobile/features/work_orders/models/wo_request.dart';
import 'package:mobile/features/work_orders/models/work_order.dart';
import 'package:mobile/shared/widgets/subpage_app_bar.dart';

/// Form pengajuan WO ke Admin: reschedule, limpahan, atau kendala.
///
/// Pilihan dropdown dari `bootstrap` (`reference_codes`, `issue_types`,
/// `shifts`); daftar kosong tidak diganti kode buatan. SUBMIT = simpan di
/// outbox HP dengan `client_request_id` stabil, lalu dikirim otomatis.
/// Status pengajuan (menunggu ACC/disetujui/ditolak) hanya dari server.
class WoRequestScreen extends StatefulWidget {
  const WoRequestScreen({
    super.key,
    required this.item,
    required this.kind,
    required this.session,
    this.clock,
  });

  final WorkOrderItem item;
  final WoRequestKind kind;
  final FieldSession session;

  /// Waktu sekarang (tes).
  final DateTime Function()? clock;

  @override
  State<WoRequestScreen> createState() => _WoRequestScreenState();
}

class _WoRequestScreenState extends State<WoRequestScreen> {
  late final _bootstrap = widget.session.bootstrap;
  late final _labels = WoLabels.fromBootstrap(_bootstrap);
  late final _shifts = ShiftOption.fromBootstrap(_bootstrap);

  final _text = TextEditingController();
  String? _reason;
  String? _date;
  String? _shift;
  String? _team;
  String? _workType;
  Map<String, String> _errors = const {};
  bool _submitting = false;

  DateTime _now() => (widget.clock ?? DateTime.now)();

  /// Alasan jenis limpahan belum tersedia (bootstrap `features`).
  String? get _kindReason =>
      widget.session.features.reasonFor(Feature.escalationKind);

  Map<String, String> get _options => switch (widget.kind) {
    WoRequestKind.reschedule => _labels.rescheduleReasons,
    WoRequestKind.escalation => _labels.escalationReasons,
    WoRequestKind.issue => _labels.issueTypes,
  };

  /// Tanggal operasional berjalan dari server (Shift C setelah 00.00 masih
  /// tanggal kemarin), bukan tanggal kalender HP.
  DateTime get _operationalToday {
    final raw = (_bootstrap['current_shift'] as Map?)?['operational_date'];
    final parsed = DateTime.tryParse('${raw ?? ''}');
    if (parsed != null) return parsed;
    final wib = _now().toUtc().add(const Duration(hours: 7));
    return DateTime(wib.year, wib.month, wib.day);
  }

  @override
  void dispose() {
    _text.dispose();
    super.dispose();
  }

  Future<void> _pickDate() async {
    final first = _operationalToday;
    final picked = await showDatePicker(
      context: context,
      initialDate: DateTime.tryParse(_date ?? '') ?? first,
      firstDate: first,
      lastDate: first.add(const Duration(days: 90)),
      helpText: 'Tanggal tujuan',
    );
    if (picked == null || !mounted) return;
    setState(() {
      _date =
          '${picked.year.toString().padLeft(4, '0')}-'
          '${picked.month.toString().padLeft(2, '0')}-'
          '${picked.day.toString().padLeft(2, '0')}';
      _errors = {..._errors}..remove('proposed_work_date');
    });
  }

  String? _escalationKind;

  Map<String, String> _validate() => switch (widget.kind) {
    WoRequestKind.reschedule => WoRequestRules.reschedule(
      _rescheduleInput,
      item: widget.item,
      reasonCodes: _options.keys.toSet(),
      shifts: _shifts,
      now: _now(),
    ),
    WoRequestKind.escalation => WoRequestRules.escalation(
      _escalationInput,
      item: widget.item,
      reasonCodes: _options.keys.toSet(),
    ),
    WoRequestKind.issue => WoRequestRules.issue(
      _issueInput,
      issueTypes: _options.keys.toSet(),
    ),
  };

  RescheduleInput get _rescheduleInput => RescheduleInput(
    reasonCode: _reason,
    note: _text.text,
    proposedDate: _date,
    proposedShift: _shift,
  );

  EscalationInput get _escalationInput => EscalationInput(
    targetTeam: _team,
    targetWorkType: _workType,
    reasonCode: _reason,
    note: _text.text,
    // Fitur dimatikan server: jenis tidak dikirim (TL yang menentukan).
    kind: _kindReason == null ? _escalationKind : null,
  );

  IssueInput get _issueInput =>
      IssueInput(issueType: _reason, description: _text.text);

  Future<void> _submit() async {
    if (_submitting) return;
    final errors = _validate();
    setState(() => _errors = errors);
    if (errors.isNotEmpty) return;

    setState(() => _submitting = true);
    final services = AppScope.of(context);
    final messenger = ScaffoldMessenger.of(context);
    final owner = widget.session.accountKey;
    final submitter = services.woRequests;
    try {
      await switch (widget.kind) {
        WoRequestKind.reschedule => submitter.reschedule(
          ownerKey: owner,
          item: widget.item,
          input: _rescheduleInput,
        ),
        WoRequestKind.escalation => submitter.escalation(
          ownerKey: owner,
          item: widget.item,
          input: _escalationInput,
        ),
        WoRequestKind.issue => submitter.issue(
          ownerKey: owner,
          item: widget.item,
          input: _issueInput,
        ),
      };
    } on Object {
      if (mounted) setState(() => _submitting = false);
      messenger.showSnackBar(
        const SnackBar(
          content: Text('Pengajuan gagal disimpan di HP. Coba lagi.'),
        ),
      );
      return;
    }
    unawaited(services.sync.requestSync());
    messenger
      ..hideCurrentSnackBar()
      ..showSnackBar(
        SnackBar(
          content: Text(
            '${widget.kind.label} tersimpan di HP dan dikirim otomatis. '
            'Keputusan Admin tampil di Detail WO.',
          ),
        ),
      );
    if (mounted) await Navigator.of(context).maybePop(true);
  }

  @override
  Widget build(BuildContext context) {
    final kind = widget.kind;
    final options = _options;
    final title = switch (kind) {
      WoRequestKind.reschedule => 'Ajukan reschedule',
      WoRequestKind.escalation => 'Limpahkan pekerjaan',
      WoRequestKind.issue => 'Laporkan kendala',
    };
    final emptyMessage = switch (kind) {
      WoRequestKind.reschedule =>
        'Alasan reschedule belum diisi Admin di Master Data. Hubungi Admin.',
      WoRequestKind.escalation =>
        'Alasan limpahan belum diisi Admin di Master Data. Hubungi Admin.',
      WoRequestKind.issue => 'Jenis kendala belum tersedia dari server.',
    };
    final targets = escalationTargets(widget.item.teamType);

    return Scaffold(
      appBar: SubpageAppBar(
        title: title,
        subtitle: widget.item.code,
        backTooltip: 'Kembali ke detail WO',
      ),
      body: ListView(
        padding: const EdgeInsets.all(AppSizes.screenPadding),
        children: [
          Text(widget.item.workTypeLabel, style: AppText.caption),
          Text(widget.item.title, style: AppText.titleSmall),
          const SizedBox(height: 10),
          _Info(switch (kind) {
            WoRequestKind.reschedule =>
              'Reschedule langsung berlaku setelah diterima server; tidak '
                  'menunggu ACC. TL Teknik dapat meninjau dan mengoreksi '
                  'jadwal sesudahnya. Jadwal dan status akhir selalu dibaca '
                  'dari server.',
            WoRequestKind.escalation =>
              'Butuh ACC Admin. Selama menunggu, WO tetap tugas tim ini '
                  'dan statusnya tidak berubah.',
            WoRequestKind.issue =>
              'Kendala dicatat untuk ditindaklanjuti Admin. Status WO tidak '
                  'berubah.',
          }),
          const SizedBox(height: 14),
          if (options.isEmpty) ...[
            _Info(emptyMessage, warning: true),
            const SizedBox(height: 14),
          ],
          if (kind == WoRequestKind.escalation) ...[
            _Section(
              title: 'Tim tujuan *',
              errorText: _errors['target_team_type'],
              child: Wrap(
                spacing: 8,
                children: [
                  for (final team in targets.keys)
                    ChoiceChip(
                      label: Text(team),
                      selected: _team == team,
                      onSelected: (_) => setState(() {
                        _team = team;
                        final types = targets[team]!;
                        _workType = types.length == 1 ? types.single : null;
                        _errors = {..._errors}
                          ..remove('target_team_type')
                          ..remove('target_work_type');
                      }),
                    ),
                ],
              ),
            ),
            const SizedBox(height: 12),
            if (_team != null) ...[
              _Section(
                title: 'Jenis pekerjaan tujuan *',
                errorText: _errors['target_work_type'],
                child: DropdownButton<String>(
                  isExpanded: true,
                  value: _workType,
                  hint: const Text('Pilih jenis pekerjaan'),
                  items: [
                    for (final type in targets[_team]!)
                      DropdownMenuItem(
                        value: type,
                        child: Text(workTypeLabel(type)),
                      ),
                  ],
                  onChanged: (value) => setState(() => _workType = value),
                ),
              ),
              const SizedBox(height: 12),
            ],
          ],
          if (kind == WoRequestKind.escalation && _kindReason != null) ...[
            FeatureNotice(
              '$_kindReason Jenis limpahan ditetapkan TL Teknik saat '
              'meninjau.',
              title: 'Pilihan jenis limpahan belum aktif',
            ),
            const SizedBox(height: 12),
          ] else if (kind == WoRequestKind.escalation) ...[
            _Section(
              title: 'Jenis limpahan (opsional)',
              errorText: _errors['escalation_kind'],
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Wrap(
                    spacing: 8,
                    children: [
                      ChoiceChip(
                        key: const ValueKey('kind_none'),
                        label: const Text('TL yang menentukan'),
                        selected: _escalationKind == null,
                        onSelected: (_) =>
                            setState(() => _escalationKind = null),
                      ),
                      for (final entry in escalationKinds.entries)
                        ChoiceChip(
                          key: ValueKey('kind_${entry.key}'),
                          label: Text(entry.key),
                          selected: _escalationKind == entry.key,
                          onSelected: (_) =>
                              setState(() => _escalationKind = entry.key),
                        ),
                    ],
                  ),
                  const SizedBox(height: 6),
                  Text(
                    _escalationKind == null
                        ? 'Pilihan paling aman. TL Teknik menetapkan jenis '
                              'limpahan saat meninjau.'
                        : escalationKinds[_escalationKind]!,
                    style: AppText.caption,
                  ),
                  Text(
                    'Bila server belum mengaktifkan jenis limpahan, pilihan '
                    'ini ditolak; kirim ulang tanpa memilih jenis.',
                    style: AppText.caption,
                  ),
                ],
              ),
            ),
            const SizedBox(height: 12),
          ],
          _Section(
            title: kind == WoRequestKind.issue ? 'Jenis kendala *' : 'Alasan *',
            errorText:
                _errors[kind == WoRequestKind.issue
                    ? 'issue_type'
                    : 'reason_code'],
            child: DropdownButton<String>(
              key: const ValueKey('reason'),
              isExpanded: true,
              value: _reason,
              hint: Text(options.isEmpty ? 'Tidak ada pilihan' : 'Pilih'),
              items: [
                for (final entry in options.entries)
                  DropdownMenuItem(value: entry.key, child: Text(entry.value)),
              ],
              onChanged: options.isEmpty
                  ? null
                  : (value) => setState(() => _reason = value),
            ),
          ),
          const SizedBox(height: 12),
          if (kind == WoRequestKind.reschedule) ...[
            _Section(
              title: 'Tanggal tujuan *',
              errorText: _errors['proposed_work_date'],
              child: Row(
                children: [
                  Expanded(
                    child: Text(
                      _date == null ? 'Belum dipilih' : formatDateLabel(_date!),
                      style: AppText.body,
                    ),
                  ),
                  TextButton(onPressed: _pickDate, child: const Text('Pilih')),
                ],
              ),
            ),
            const SizedBox(height: 12),
            if (widget.item.shiftCode != null) ...[
              _Section(
                title: 'Shift tujuan *',
                errorText: _errors['proposed_shift_code'],
                child: DropdownButton<String>(
                  key: const ValueKey('shift'),
                  isExpanded: true,
                  value: _shift,
                  hint: const Text('Pilih shift'),
                  items: [
                    for (final s in _shifts)
                      DropdownMenuItem(value: s.code, child: Text(s.label)),
                  ],
                  onChanged: (value) => setState(() {
                    _shift = value;
                    _errors = {..._errors}
                      ..remove('proposed_shift_code')
                      ..remove('proposed_work_date');
                  }),
                ),
              ),
              const SizedBox(height: 12),
            ],
          ],
          _Section(
            title: kind == WoRequestKind.issue
                ? 'Uraian kendala * (min. 10 karakter)'
                : 'Catatan * (min. 5 karakter)',
            errorText:
                _errors[kind == WoRequestKind.issue ? 'description' : 'note'],
            child: TextField(
              controller: _text,
              maxLines: 4,
              maxLength: requestTextMax,
              decoration: const InputDecoration(
                hintText: 'Jelaskan kondisi di lapangan',
              ),
            ),
          ),
        ],
      ),
      bottomNavigationBar: SafeArea(
        child: Padding(
          padding: const EdgeInsets.all(AppSizes.screenPadding),
          child: FilledButton.icon(
            onPressed: _submitting || options.isEmpty ? null : _submit,
            icon: const Icon(Icons.send_rounded, size: 20),
            label: Text(_submitting ? 'Menyimpan...' : 'Kirim pengajuan'),
          ),
        ),
      ),
    );
  }
}

class _Info extends StatelessWidget {
  const _Info(this.text, {this.warning = false});

  final String text;
  final bool warning;

  @override
  Widget build(BuildContext context) {
    return Container(
      padding: const EdgeInsets.all(12),
      decoration: BoxDecoration(
        color: warning
            ? AppColors.syncWaitingBackground
            : AppColors.primarySoft,
        borderRadius: BorderRadius.circular(AppSizes.radiusControl),
      ),
      child: Text(
        text,
        style: AppText.caption.copyWith(
          fontWeight: FontWeight.w600,
          color: warning ? AppColors.syncWaitingText : AppColors.primary,
        ),
      ),
    );
  }
}

class _Section extends StatelessWidget {
  const _Section({required this.title, required this.child, this.errorText});

  final String title;
  final Widget child;
  final String? errorText;

  @override
  Widget build(BuildContext context) {
    final hasError = errorText != null;
    return Container(
      padding: const EdgeInsets.all(16),
      decoration: BoxDecoration(
        color: AppColors.surface,
        borderRadius: BorderRadius.circular(AppSizes.radiusCard),
        border: Border.all(
          color: hasError ? AppColors.danger : AppColors.border,
          width: hasError ? 1.5 : 1,
        ),
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          Text(title, style: AppText.label),
          const SizedBox(height: 10),
          child,
          if (hasError) ...[
            const SizedBox(height: 8),
            Text(
              errorText!,
              style: AppText.caption.copyWith(color: AppColors.danger),
            ),
          ],
        ],
      ),
    );
  }
}
