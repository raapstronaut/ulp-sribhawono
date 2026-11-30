import 'dart:async';

import 'package:flutter/material.dart';

import 'package:mobile/app/app_scope.dart';
import 'package:mobile/core/location/location_capture_controller.dart';
import 'package:mobile/core/media/photo_attachment_controller.dart';
import 'package:mobile/core/media/photo_group.dart';
import 'package:mobile/core/theme/app_colors.dart';
import 'package:mobile/core/theme/app_text.dart';
import 'package:mobile/core/theme/app_theme.dart';
import 'package:mobile/features/auth/data/field_auth.dart';
import 'package:mobile/features/reports/data/photo_rules.dart';
import 'package:mobile/features/reports/data/report_submitter.dart';
import 'package:mobile/features/work_orders/models/work_order.dart';
import 'package:mobile/shared/widgets/actual_location_field.dart';
import 'package:mobile/shared/widgets/load_state.dart';
import 'package:mobile/shared/widgets/photo_attachment_field.dart';
import 'package:mobile/shared/widgets/subpage_app_bar.dart';

/// Form laporan WO: foto sesuai jenis laporan ([PhotoRequirement]), lokasi
/// GPS aktual, petugas pelaksana, jumlah APKUK terpasang, dan catatan.
///
/// SUBMIT = simpan aman di HP (outbox SQLite + salinan foto) lalu dikirim
/// otomatis; status "terkirim" hanya setelah server menerima.
class WorkReportScreen extends StatefulWidget {
  const WorkReportScreen({
    super.key,
    required this.item,
    required this.reportType,
    this.ownerKey,
  });

  final WorkOrderItem item;

  /// Salah satu `item.reportTypes`, mis. `PEMASANGAN_SELESAI`.
  final String reportType;

  /// `FieldSession.accountKey`. Null = dibaca dari sesi tersimpan.
  final String? ownerKey;

  static String draftKeyFor(WorkOrderItem item, String reportType) =>
      'wo-${item.id}-$reportType';

  @override
  State<WorkReportScreen> createState() => _WorkReportScreenState();
}

class _WorkReportScreenState extends State<WorkReportScreen> {
  late final PhotoRequirement? _requirement = PhotoRequirement.forReportType(
    widget.reportType,
  );
  PhotoAttachmentController? _photos;
  LocationCaptureController? _location;
  Map<PhotoGroup, String> _errors = const {};
  String? _locationError;
  String? _fatal;
  FieldSession? _session;
  final Set<String> _personnel = {};
  String? _personnelError;
  final _quantity = TextEditingController();
  String? _quantityError;
  final _notes = TextEditingController();
  bool _submitting = false;

  bool get _needsQuantity => widget.reportType == 'PEMASANGAN_SELESAI';

  /// Petugas aktif tim dari data awal server (`bootstrap.personnel`).
  List<Map<String, dynamic>> get _roster {
    final list = _session?.bootstrap['personnel'];
    return list is List ? list.whereType<Map<String, dynamic>>().toList() : [];
  }

  @override
  void initState() {
    super.initState();
    _init();
  }

  Future<void> _init() async {
    final services = AppScope.of(context);
    if (_requirement == null ||
        !widget.item.reportTypes.contains(widget.reportType)) {
      setState(() => _fatal = 'Jenis laporan ini tidak berlaku untuk WO ini.');
      return;
    }
    final session = FieldSession.fromJson(await services.sessions.read());
    final owner = widget.ownerKey ?? session?.accountKey;
    if (!mounted) return;
    _session = session;
    if (owner == null || session == null) {
      setState(() => _fatal = 'Sesi tidak ditemukan. Silakan login ulang.');
      return;
    }
    final controller = PhotoAttachmentController(
      store: services.photos,
      capture: services.camera,
      ownerKey: owner,
      draftKey: WorkReportScreen.draftKeyFor(widget.item, widget.reportType),
    )..addListener(_onPhotosChanged);
    final location = LocationCaptureController(
      service: services.location,
      target: widget.item.targetLocation,
    )..addListener(_onLocationChanged);
    setState(() {
      _photos = controller;
      _location = location;
    });
    await controller.load();
  }

  void _onPhotosChanged() {
    final controller = _photos;
    if (controller == null || !mounted) return;
    final message = controller.message;
    if (message != null) {
      controller.clearMessage();
      ScaffoldMessenger.of(context)
        ..hideCurrentSnackBar()
        ..showSnackBar(SnackBar(content: Text(message)));
    }
    setState(() {
      // Perbarui galat yang sudah tampil saat foto ditambah/dihapus.
      if (_errors.isNotEmpty) {
        _errors = _requirement!.validate(controller.photos);
      }
    });
  }

  void _onLocationChanged() {
    if (mounted && _location?.location != null) {
      setState(() => _locationError = null);
    }
  }

  Future<void> _submit() async {
    final controller = _photos;
    final session = _session;
    if (controller == null || session == null || _submitting) return;
    final errors = _requirement!.validate(controller.photos);
    // Kontrak: latitude/longitude laporan wajib = GPS HP saat melapor.
    final location = _location?.location;
    final locationError = location == null
        ? 'Lokasi pelaksanaan wajib diambil dari GPS HP.'
        : null;
    final personnelError = _personnel.isEmpty
        ? 'Pilih minimal satu petugas pelaksana.'
        : null;
    final quantity = int.tryParse(_quantity.text.trim());
    final quantityError =
        _needsQuantity && (quantity == null || quantity < 1 || quantity > 1000)
        ? 'Isi jumlah APKUK terpasang (1–1000).'
        : null;
    setState(() {
      _errors = errors;
      _locationError = locationError;
      _personnelError = personnelError;
      _quantityError = quantityError;
    });
    if (errors.isNotEmpty ||
        location == null ||
        personnelError != null ||
        quantityError != null) {
      return;
    }

    setState(() => _submitting = true);
    final services = AppScope.of(context);
    final messenger = ScaffoldMessenger.of(context);
    try {
      await services.reportSubmitter.submitWorkReport(
        ownerKey: widget.ownerKey ?? session.accountKey,
        item: widget.item,
        draftKey: WorkReportScreen.draftKeyFor(widget.item, widget.reportType),
        input: WorkReportInput(
          reportType: widget.reportType,
          personnelIds: _personnel.toList(),
          location: location,
          photos: controller.photos,
          occurredAt: DateTime.now(),
          installedQuantity: _needsQuantity ? quantity : null,
          notes: _notes.text,
        ),
      );
    } on Object {
      if (mounted) setState(() => _submitting = false);
      messenger.showSnackBar(
        const SnackBar(
          content: Text(
            'Laporan gagal disimpan di HP. Foto tetap ada; tekan Kirim lagi.',
          ),
        ),
      );
      return;
    }
    // Sudah aman di HP. Pengiriman berjalan di belakang; tidak menunggu.
    unawaited(services.sync.requestSync());
    messenger
      ..hideCurrentSnackBar()
      ..showSnackBar(
        const SnackBar(
          content: Text(
            'Laporan tersimpan di HP dan dikirim otomatis saat ada sinyal. '
            'Pantau di Antrean kiriman.',
          ),
        ),
      );
    if (mounted) await Navigator.of(context).maybePop(true);
  }

  @override
  void dispose() {
    _photos?.removeListener(_onPhotosChanged);
    _photos?.dispose();
    _location?.removeListener(_onLocationChanged);
    _location?.dispose();
    _quantity.dispose();
    _notes.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final requirement = _requirement;
    final controller = _photos;
    return Scaffold(
      appBar: SubpageAppBar(
        title: requirement?.title ?? 'Laporan',
        subtitle: widget.item.code,
        backTooltip: 'Kembali ke detail WO',
      ),
      body: ListView(
        padding: const EdgeInsets.all(AppSizes.screenPadding),
        children: [
          Text(widget.item.workTypeLabel, style: AppText.caption),
          Text(widget.item.title, style: AppText.titleSmall),
          const SizedBox(height: 14),
          if (_fatal != null)
            ErrorCard(
              message: _fatal!,
              onRetry: () => Navigator.of(context).pop(),
            )
          else if (controller == null || controller.loading)
            const LoadingCard('Memuat foto tersimpan...')
          else ...[
            for (final group in requirement!.groups) ...[
              PhotoAttachmentField(
                controller: controller,
                group: group,
                required: requirement.required.contains(group),
                errorText: _errors[group],
              ),
              const SizedBox(height: 12),
            ],
            ActualLocationField(
              controller: _location!,
              errorText: _locationError,
            ),
            const SizedBox(height: 12),
            _Section(
              title: 'Petugas pelaksana *',
              errorText: _personnelError,
              child: _roster.isEmpty
                  ? Text(
                      'Belum ada petugas aktif di tim ini. Hubungi Admin.',
                      style: AppText.caption,
                    )
                  : Wrap(
                      spacing: 8,
                      runSpacing: 8,
                      children: [
                        for (final person in _roster)
                          FilterChip(
                            label: Text(
                              '${person['name'] ?? person['code'] ?? person['id']}',
                            ),
                            selected: _personnel.contains('${person['id']}'),
                            onSelected: (on) => setState(() {
                              final id = '${person['id']}';
                              on ? _personnel.add(id) : _personnel.remove(id);
                              if (_personnel.isNotEmpty) _personnelError = null;
                            }),
                          ),
                      ],
                    ),
            ),
            const SizedBox(height: 12),
            if (_needsQuantity) ...[
              _Section(
                title: 'Jumlah APKUK terpasang *',
                child: TextField(
                  controller: _quantity,
                  keyboardType: TextInputType.number,
                  decoration: InputDecoration(
                    hintText: widget.item.targetQuantity == null
                        ? 'mis. 3'
                        : 'Kekurangan menurut data: ${widget.item.targetQuantity}',
                    errorText: _quantityError,
                  ),
                ),
              ),
              const SizedBox(height: 12),
            ],
            _Section(
              title: 'Catatan (opsional)',
              child: TextField(
                controller: _notes,
                maxLines: 3,
                maxLength: 2000,
                decoration: const InputDecoration(
                  hintText: 'Kondisi lapangan, kendala kecil, dsb.',
                ),
              ),
            ),
            const SizedBox(height: 12),
            Row(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                const Icon(
                  Icons.lock_outline_rounded,
                  size: 16,
                  color: AppColors.textMuted,
                ),
                const SizedBox(width: 6),
                Expanded(
                  child: Text(
                    'Laporan dan foto disimpan di HP lebih dulu, lalu dikirim '
                    'otomatis. Tidak hilang saat sinyal putus, aplikasi '
                    'ditutup, atau kiriman gagal.',
                    style: AppText.caption,
                  ),
                ),
              ],
            ),
          ],
        ],
      ),
      bottomNavigationBar: _fatal != null || controller == null
          ? null
          : SafeArea(
              child: Padding(
                padding: const EdgeInsets.all(AppSizes.screenPadding),
                child: FilledButton.icon(
                  onPressed: _submitting ? null : _submit,
                  icon: const Icon(Icons.send_rounded, size: 20),
                  label: Text(_submitting ? 'Menyimpan...' : 'Kirim laporan'),
                ),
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
