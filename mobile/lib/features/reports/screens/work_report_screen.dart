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
import 'package:mobile/features/work_orders/models/work_order.dart';
import 'package:mobile/shared/widgets/actual_location_field.dart';
import 'package:mobile/shared/widgets/load_state.dart';
import 'package:mobile/shared/widgets/photo_attachment_field.dart';
import 'package:mobile/shared/widgets/subpage_app_bar.dart';

/// Form laporan WO: bagian foto sesuai jenis laporan ([PhotoRequirement]).
///
/// Foto tersimpan permanen per akun dan per draf (`wo-<id>-<report_type>`),
/// jadi aman saat aplikasi ditutup atau kiriman gagal. Pengiriman laporan
/// (GPS, petugas, jumlah terpasang, antrean offline) dibuat di modul
/// berikutnya; tombol kirim saat ini memeriksa kelengkapan foto.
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
    final owner =
        widget.ownerKey ??
        FieldSession.fromJson(await services.sessions.read())?.accountKey;
    if (!mounted) return;
    if (owner == null) {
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

  void _submit() {
    final controller = _photos;
    if (controller == null) return;
    final errors = _requirement!.validate(controller.photos);
    // Kontrak: latitude/longitude laporan wajib = GPS HP saat melapor.
    final locationError = _location?.location == null
        ? 'Lokasi pelaksanaan wajib diambil dari GPS HP.'
        : null;
    setState(() {
      _errors = errors;
      _locationError = locationError;
    });
    if (errors.isNotEmpty || locationError != null) return;
    ScaffoldMessenger.of(context)
      ..hideCurrentSnackBar()
      ..showSnackBar(
        const SnackBar(
          content: Text(
            'Foto dan lokasi lengkap. Pengiriman laporan (petugas, jumlah '
            'terpasang, antrean offline) belum tersedia di aplikasi.',
          ),
        ),
      );
  }

  @override
  void dispose() {
    _photos?.removeListener(_onPhotosChanged);
    _photos?.dispose();
    _location?.removeListener(_onLocationChanged);
    _location?.dispose();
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
                    'Foto disimpan di HP ini dan tidak hilang saat aplikasi '
                    'ditutup atau kiriman gagal. Foto dihapus setelah laporan '
                    'diterima server.',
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
                  onPressed: _submit,
                  icon: const Icon(Icons.send_rounded, size: 20),
                  label: const Text('Kirim laporan'),
                ),
              ),
            ),
    );
  }
}
