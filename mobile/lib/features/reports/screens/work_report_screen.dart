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
import 'package:mobile/features/reports/data/row_condition.dart';
import 'package:mobile/features/reports/data/vegetation_report.dart';
import 'package:mobile/core/storage/draft_repository.dart';
import 'package:mobile/core/storage/local_database.dart';
import 'package:mobile/core/time/wib_format.dart';
import 'package:mobile/features/work_orders/data/work_order_actions.dart';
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
    this.clock,
  });

  /// Waktu sekarang (tes).
  final DateTime Function()? clock;

  final WorkOrderItem item;

  /// Salah satu `item.reportTypes`, mis. `PEMASANGAN_SELESAI`.
  final String reportType;

  /// `FieldSession.accountKey`. Null = dibaca dari sesi tersimpan.
  final String? ownerKey;

  /// Kunci draf per WO + jenis laporan. Setelah target diganti atau WO
  /// dibuka kembali (WP-04), draf memakai kunci baru agar isian dan foto
  /// target/siklus lama tidak diam-diam menjadi laporan yang baru. Revisi 1
  /// siklus 1 memakai kunci lama, jadi draf yang sudah ada tetap terbaca.
  static String draftKeyFor(WorkOrderItem item, String reportType) {
    final revision = item.targetRevision ?? 1;
    final cycle = item.workCycle ?? 1;
    final base = 'wo-${item.id}-$reportType';
    return revision > 1 || cycle > 1 ? '$base-r${revision}c$cycle' : base;
  }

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

  /// ROW: kondisi vegetasi sebelum dan sesudah tindakan (lihat
  /// [RowCondition]).
  final _before = TextEditingController();
  final _after = TextEditingController();
  String? _beforeError;
  String? _afterError;

  /// ROW (WP-05): jarak hasil ukur, satuan, dan ID POHON opsional.
  final _distance = TextEditingController();
  final _idPohon = TextEditingController();
  String? _unit;
  Map<String, String> _vegErrors = const {};

  /// Draf versi target/siklus lama untuk WO dan jenis laporan ini (WP-04).
  List<Draft> _oldDrafts = const [];

  /// ROW: galat panjang gabungan kondisi + catatan draf lama.
  String? _legacyNoteError;
  final _quantity = TextEditingController();
  String? _quantityError;
  final _notes = TextEditingController();
  bool _submitting = false;

  /// Waktu pelaksanaan pilihan petugas. Null = waktu saat menekan Kirim.
  DateTime? _occurredAt;
  String? _occurredError;

  /// Draf isian (SQLite `drafts`), disimpan sesaat setelah diubah.
  DraftRepository? _drafts;
  Timer? _draftTimer;
  bool _restoring = false;

  String get _draftKey =>
      WorkReportScreen.draftKeyFor(widget.item, widget.reportType);

  bool get _needsQuantity => widget.reportType == 'PEMASANGAN_SELESAI';

  bool get _needsRowCondition =>
      widget.item.isRow && widget.reportType == 'PEKERJAAN_SELESAI';

  DateTime _now() => (widget.clock ?? DateTime.now)();

  /// Jam dinding WIB untuk ditampilkan (lihat `formatWibDateTime`).
  static DateTime _wib(DateTime t) => t.toUtc().add(const Duration(hours: 7));

  /// Peringatan (tidak memblokir): terpasang melebihi kekurangan data.
  String? get _quantityWarning {
    final target = widget.item.targetQuantity;
    final value = int.tryParse(_quantity.text.trim());
    if (target == null || value == null || value <= target) return null;
    return 'Melebihi kekurangan menurut data ($target bh). Pastikan jumlah '
        'sesuai yang benar-benar terpasang.';
  }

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
    _drafts = services.localStoreFor(owner).drafts;
    setState(() {
      _photos = controller;
      _location = location;
    });
    await _restoreDraft();
    if (!mounted) return;
    _quantity.addListener(_scheduleDraftSave);
    _notes.addListener(_scheduleDraftSave);
    _before.addListener(_scheduleDraftSave);
    _after.addListener(_scheduleDraftSave);
    _distance.addListener(_scheduleDraftSave);
    _idPohon.addListener(_scheduleDraftSave);
    await _loadOldDrafts();
    await controller.load();
  }

  /// Draf WO ini untuk jenis laporan yang sama tetapi bukan kunci sekarang:
  /// dibuat untuk target/siklus sebelumnya. Tidak dihapus dan tidak dipakai
  /// otomatis; petugas meninjau lalu memilih.
  Future<void> _loadOldDrafts() async {
    try {
      final all = await _drafts?.list() ?? const <Draft>[];
      final prefix = 'wo-${widget.item.id}-${widget.reportType}';
      final old = [
        for (final d in all)
          if (d.draftKey != _draftKey &&
              (d.draftKey == prefix || d.draftKey.startsWith('$prefix-r')))
            d,
      ];
      if (mounted) setState(() => _oldDrafts = old);
    } on Object {
      // Informasi tambahan saja.
    }
  }

  /// Salin isian teks draf lama ke form. Foto draf lama tidak dipindahkan
  /// (foto itu milik target/siklus lama dan tetap tersimpan di HP).
  void _useOldDraft(Draft draft) {
    final data = draft.payload;
    _restoring = true;
    setState(() {
      _quantity.text = '${data['installed_quantity'] ?? ''}';
      _notes.text = '${data['notes'] ?? ''}';
      _before.text = '${data['condition_before'] ?? ''}';
      _after.text = '${data['condition_after'] ?? ''}';
      _distance.text = '${data['vegetation_distance_value'] ?? ''}';
      _idPohon.text = '${data['vegetation_id_pohon'] ?? ''}';
      final unit = data['vegetation_distance_unit'];
      _unit = unit is String && VegetationReport.units.contains(unit)
          ? unit
          : null;
    });
    _restoring = false;
    _scheduleDraftSave();
  }

  Future<void> _discardOldDraft(Draft draft) async {
    final confirmed = await showDialog<bool>(
      context: context,
      builder: (context) => AlertDialog(
        title: const Text('Buang draf lama?'),
        content: const Text(
          'Isian dan foto draf untuk target/siklus sebelumnya akan dihapus '
          'dari HP. Tindakan ini tidak dapat dibatalkan.',
        ),
        actions: [
          TextButton(
            onPressed: () => Navigator.pop(context, false),
            child: const Text('Batal'),
          ),
          TextButton(
            onPressed: () => Navigator.pop(context, true),
            child: const Text('Buang'),
          ),
        ],
      ),
    );
    if (confirmed != true || !mounted) return;
    final session = _session;
    final photos = AppScope.of(context).photos;
    await _drafts?.delete(draft.draftKey);
    if (session != null) {
      await photos.deleteDraft(
        widget.ownerKey ?? session.accountKey,
        draft.draftKey,
      );
    }
    await _loadOldDrafts();
  }

  /// Pulihkan isian draf. Lokasi tidak dipulihkan: GPS wajib diambil
  /// ulang saat melapor. Petugas yang tidak lagi aktif dibuang.
  Future<void> _restoreDraft() async {
    final Draft? draft;
    try {
      draft = await _drafts?.get(_draftKey);
    } on Object {
      return; // Draf hanya pelengkap; form tetap bisa diisi.
    }
    if (draft == null || !mounted) return;
    if (draft.formVersion != workReportFormVersion) return;
    final data = draft.payload;
    final active = {for (final p in _roster) '${p['id']}'};
    _restoring = true;
    setState(() {
      _personnel
        ..clear()
        ..addAll([
          for (final id in (data['personnel_ids'] as List?) ?? const [])
            if (active.contains('$id')) '$id',
        ]);
      _quantity.text = '${data['installed_quantity'] ?? ''}';
      _notes.text = '${data['notes'] ?? ''}';
      _before.text = '${data['condition_before'] ?? ''}';
      _after.text = '${data['condition_after'] ?? ''}';
      _distance.text = '${data['vegetation_distance_value'] ?? ''}';
      _idPohon.text = '${data['vegetation_id_pohon'] ?? ''}';
      final unit = data['vegetation_distance_unit'];
      _unit = unit is String && VegetationReport.units.contains(unit)
          ? unit
          : null;
      _occurredAt = parseIso(data['occurred_at']);
    });
    _restoring = false;
  }

  void _scheduleDraftSave() {
    if (_restoring) return;
    if (mounted) {
      setState(() {
        // Galat kondisi ROW yang sudah tampil diperbarui saat diketik.
        if (_beforeError != null) {
          _beforeError = RowCondition.validate(
            _before.text,
            RowCondition.beforeLabel,
          );
        }
        if (_afterError != null) {
          _afterError = RowCondition.validate(
            _after.text,
            RowCondition.afterLabel,
          );
        }
      }); // peringatan jumlah dan galat kondisi ikut diperbarui
    }
    if (_drafts == null) return;
    _draftTimer?.cancel();
    _draftTimer = Timer(const Duration(milliseconds: 400), _saveDraft);
  }

  Future<void> _saveDraft() async {
    final drafts = _drafts;
    if (drafts == null || _submitting) return;
    try {
      await drafts.save(
        Draft(
          draftKey: _draftKey,
          kind: woReportKind,
          workOrderId: widget.item.id,
          formVersion: workReportFormVersion,
          payload: {
            'report_type': widget.reportType,
            'personnel_ids': _personnel.toList(),
            if (_quantity.text.trim().isNotEmpty)
              'installed_quantity': _quantity.text.trim(),
            if (_notes.text.trim().isNotEmpty) 'notes': _notes.text,
            if (_before.text.trim().isNotEmpty)
              'condition_before': _before.text,
            if (_after.text.trim().isNotEmpty) 'condition_after': _after.text,
            if (_distance.text.trim().isNotEmpty)
              'vegetation_distance_value': _distance.text.trim(),
            'vegetation_distance_unit': ?_unit,
            if (_idPohon.text.trim().isNotEmpty)
              'vegetation_id_pohon': _idPohon.text.trim(),
            // WP-04: draf mengingat target/siklus saat dibuat.
            ...widget.item.revisionFields,
            if (_occurredAt != null) 'occurred_at': isoUtc(_occurredAt!),
          },
        ),
        now: _now(),
      );
    } on Object {
      // Draf hanya pelengkap.
    }
  }

  Future<void> _pickOccurredAt() async {
    final now = _now();
    final current = (_occurredAt ?? now).toLocal();
    final date = await showDatePicker(
      context: context,
      initialDate: current,
      firstDate: now.subtract(const Duration(days: 30)),
      lastDate: now,
      helpText: 'Tanggal pelaksanaan',
    );
    if (date == null || !mounted) return;
    final time = await showTimePicker(
      context: context,
      initialTime: TimeOfDay.fromDateTime(current),
      helpText: 'Jam pelaksanaan',
    );
    if (time == null || !mounted) return;
    setState(() {
      _occurredAt = DateTime(
        date.year,
        date.month,
        date.day,
        time.hour,
        time.minute,
      );
      _occurredError = null;
    });
    _scheduleDraftSave();
  }

  /// Sama dengan server: tidak boleh lebih dari 10 menit ke depan.
  String? _validateOccurredAt(DateTime value) =>
      value.isAfter(_now().add(const Duration(minutes: 10)))
      ? 'Waktu pelaksanaan tidak boleh di masa depan.'
      : null;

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
    final beforeError = _needsRowCondition
        ? RowCondition.validate(_before.text, RowCondition.beforeLabel)
        : null;
    final afterError = _needsRowCondition
        ? RowCondition.validate(_after.text, RowCondition.afterLabel)
        : null;
    final legacyNoteError =
        _needsRowCondition && beforeError == null && afterError == null
        ? RowCondition.validateTotal(
            before: _before.text,
            after: _after.text,
            note: _notes.text,
          )
        : null;
    final vegetation = _needsRowCondition
        ? VegetationReport(
            conditionNote: _after.text,
            distanceValue: _distance.text,
            distanceUnit: _unit,
            // ID POHON terkunci: server mengisinya dari target, jadi tidak
            // dikirim dari HP.
            idPohon: widget.item.vegetationIdLocked ? '' : _idPohon.text,
            idPohonRequired: widget.item.vegetationIdRequired,
          )
        : null;
    final vegErrors = vegetation?.validate() ?? const <String, String>{};
    final quantity = int.tryParse(_quantity.text.trim());
    final quantityError =
        _needsQuantity && (quantity == null || quantity < 1 || quantity > 1000)
        ? 'Isi jumlah APKUK terpasang (1–1000).'
        : null;
    final occurredAt = _occurredAt ?? _now();
    final occurredError = _validateOccurredAt(occurredAt);
    setState(() {
      _errors = errors;
      _locationError = locationError;
      _personnelError = personnelError;
      _beforeError = beforeError;
      _afterError = afterError;
      _legacyNoteError = legacyNoteError;
      _quantityError = quantityError;
      _occurredError = occurredError;
      // Kondisi dilaporkan lewat "Kondisi sesudah"; galatnya sudah tampil di sana.
      _vegErrors = {...vegErrors}..remove('vegetation_condition_note');
    });
    if (errors.isNotEmpty ||
        _vegErrors.isNotEmpty ||
        location == null ||
        personnelError != null ||
        beforeError != null ||
        afterError != null ||
        legacyNoteError != null ||
        quantityError != null ||
        occurredError != null) {
      return;
    }

    _draftTimer?.cancel();
    setState(() => _submitting = true);
    final services = AppScope.of(context);
    final messenger = ScaffoldMessenger.of(context);
    try {
      await services.reportSubmitter.submitWorkReport(
        ownerKey: widget.ownerKey ?? session.accountKey,
        item: widget.item,
        draftKey: _draftKey,
        input: WorkReportInput(
          reportType: widget.reportType,
          personnelIds: _personnel.toList(),
          location: location,
          photos: controller.photos,
          occurredAt: occurredAt,
          installedQuantity: _needsQuantity ? quantity : null,
          vegetation: vegetation,
          notes: _needsRowCondition
              ? RowCondition.compose(
                  before: _before.text,
                  after: _after.text,
                  note: _notes.text,
                )
              : _notes.text,
        ),
      );
    } on Object catch (error) {
      if (mounted) setState(() => _submitting = false);
      messenger.showSnackBar(
        SnackBar(
          content: Text(
            error.toString().contains('Total ukuran foto') ? error.toString() : 'Laporan gagal disimpan di HP. Foto tetap ada; tekan Kirim lagi.',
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
    // Simpan perubahan terakhir yang belum sempat tersimpan.
    if (_draftTimer?.isActive ?? false) {
      _draftTimer!.cancel();
      unawaited(_saveDraft());
    }
    _photos?.removeListener(_onPhotosChanged);
    _photos?.dispose();
    _location?.removeListener(_onLocationChanged);
    _location?.dispose();
    _quantity.dispose();
    _notes.dispose();
    _before.dispose();
    _after.dispose();
    _distance.dispose();
    _idPohon.dispose();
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
          const SizedBox(height: 10),
          _ResultBanner(reportType: widget.reportType),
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
                            onSelected: (on) {
                              setState(() {
                                final id = '${person['id']}';
                                on ? _personnel.add(id) : _personnel.remove(id);
                                if (_personnel.isNotEmpty) {
                                  _personnelError = null;
                                }
                              });
                              _scheduleDraftSave();
                            },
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
                    helperText: _quantityWarning,
                    helperMaxLines: 2,
                  ),
                ),
              ),
              const SizedBox(height: 12),
            ],
            for (final old in _oldDrafts) ...[
              _OldDraftNotice(
                draft: old,
                onUse: () => _useOldDraft(old),
                onDiscard: () => _discardOldDraft(old),
              ),
              const SizedBox(height: 12),
            ],
            _Section(
              title: 'Waktu pelaksanaan *',
              errorText: _occurredError,
              child: Row(
                children: [
                  Expanded(
                    child: Text(
                      _occurredAt == null
                          ? 'Sekarang (saat laporan dikirim)'
                          : '${formatWibDateTime(_wib(_occurredAt!))} WIB',
                      style: AppText.body,
                    ),
                  ),
                  TextButton(
                    onPressed: _pickOccurredAt,
                    child: const Text('Ubah'),
                  ),
                ],
              ),
            ),
            const SizedBox(height: 12),
            if (_needsRowCondition) ...[
              // Draf versi lama hanya punya satu catatan: ditampilkan dan
              // ikut dikirim, tidak dipecah otomatis menjadi kondisi.
              if (_notes.text.trim().isNotEmpty) ...[
                _Section(
                  title: 'Catatan dari draf sebelumnya',
                  errorText: _legacyNoteError,
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.stretch,
                    children: [
                      Text(
                        'Draf ini dibuat sebelum ada isian kondisi sebelum/'
                        'sesudah. Catatan tetap disimpan dan ikut dikirim. '
                        'Lengkapi kondisi di bawah sesuai keadaan lapangan.',
                        style: AppText.caption,
                      ),
                      const SizedBox(height: 8),
                      TextField(
                        key: const ValueKey('row_legacy_note'),
                        controller: _notes,
                        maxLines: 3,
                        maxLength: RowCondition.notesMaxLength,
                      ),
                    ],
                  ),
                ),
                const SizedBox(height: 12),
              ],
              _Section(
                title: '${RowCondition.beforeLabel} *',
                errorText: _beforeError,
                child: TextField(
                  key: const ValueKey('row_condition_before'),
                  controller: _before,
                  maxLines: 3,
                  maxLength: RowCondition.maxLength,
                  decoration: const InputDecoration(
                    hintText:
                        'mis. dahan bambu menyentuh JTM, jarak ±0,5 m dari '
                        'kawat.',
                  ),
                ),
              ),
              const SizedBox(height: 12),
              _Section(
                title: '${RowCondition.afterLabel} *',
                errorText: _afterError,
                child: TextField(
                  key: const ValueKey('row_condition_after'),
                  controller: _after,
                  maxLines: 3,
                  maxLength: RowCondition.maxLength,
                  decoration: InputDecoration(
                    hintText:
                        'mis. dahan dipangkas, jarak aman ±2 m dari kawat. '
                        '(Tindakan: ${widget.item.workTypeLabel})',
                  ),
                ),
              ),
              const SizedBox(height: 12),
              _Section(
                title: 'Jarak hasil pengukuran *',
                errorText:
                    _vegErrors['vegetation_distance_value'] ??
                    _vegErrors['vegetation_distance_unit'],
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.stretch,
                  children: [
                    Text(
                      'Jarak aktual antara vegetasi dan jaringan setelah '
                      'pekerjaan, sesuai pengukuran di lapangan. Aplikasi '
                      'tidak menilai aman atau tidaknya jarak ini.',
                      style: AppText.caption,
                    ),
                    const SizedBox(height: 8),
                    Row(
                      children: [
                        Expanded(
                          child: TextField(
                            key: const ValueKey('row_distance_value'),
                            controller: _distance,
                            keyboardType: const TextInputType.numberWithOptions(
                              decimal: true,
                            ),
                            decoration: const InputDecoration(
                              hintText: 'mis. 2,5',
                            ),
                          ),
                        ),
                        const SizedBox(width: 12),
                        SegmentedButton<String>(
                          key: const ValueKey('row_distance_unit'),
                          emptySelectionAllowed: true,
                          segments: const [
                            ButtonSegment(value: 'M', label: Text('M')),
                            ButtonSegment(value: 'CM', label: Text('CM')),
                          ],
                          selected: {?_unit},
                          onSelectionChanged: (v) {
                            setState(() => _unit = v.isEmpty ? null : v.first);
                            _scheduleDraftSave();
                          },
                        ),
                      ],
                    ),
                  ],
                ),
              ),
              const SizedBox(height: 12),
              _Section(
                title: widget.item.vegetationIdLocked
                    ? 'ID POHON (dari target WO)'
                    : widget.item.vegetationIdRequired
                    ? 'ID POHON (wajib)'
                    : 'ID POHON (opsional)',
                errorText: _vegErrors['vegetation_id_pohon'],
                child: widget.item.vegetationIdLocked
                    ? _LockedIdPohon(
                        idPohon: widget.item.idPohon!,
                        originLabel: widget.item.treeOriginLabel,
                      )
                    : TextField(
                        key: const ValueKey('row_id_pohon'),
                        controller: _idPohon,
                        decoration: InputDecoration(
                          helperText: widget.item.vegetationIdRequired
                              ? 'Target WO berupa lokasi temuan. Isi ID '
                                    'POHON yang diamati di lokasi ini.'
                              : 'Kosongkan bila target WO sudah berupa '
                                    'pohon. Isi bila WO bertarget lokasi '
                                    'temuan.',
                          helperMaxLines: 3,
                        ),
                      ),
              ),
            ] else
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

/// Hasil pekerjaan yang dilaporkan dan apa yang terjadi setelah server
/// menerima. Status WO hanya diubah server.
class _ResultBanner extends StatelessWidget {
  const _ResultBanner({required this.reportType});

  final String reportType;

  @override
  Widget build(BuildContext context) {
    final (title, next) = switch (reportType) {
      'PEMASANGAN_SELESAI' => (
        'Hasil: APKUK terpasang',
        'Status WO diperbarui server setelah laporan diterima.',
      ),
      'TEMUAN_SUDAH_LENGKAP' => (
        'Hasil: APKUK sudah lengkap, tidak perlu dipasang',
        'Setelah diterima server, WO menunggu verifikasi Admin.',
      ),
      'PEKERJAAN_SELESAI' => (
        'Hasil: pekerjaan selesai',
        'Setelah diterima server, WO menunggu verifikasi Admin.',
      ),
      _ => (reportType, ''),
    };
    return Container(
      padding: const EdgeInsets.all(12),
      decoration: BoxDecoration(
        color: AppColors.primarySoft,
        borderRadius: BorderRadius.circular(AppSizes.radiusControl),
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Text(title, style: AppText.label.copyWith(color: AppColors.primary)),
          if (next.isNotEmpty) Text(next, style: AppText.caption),
        ],
      ),
    );
  }
}

/// Draf untuk target/siklus WO sebelumnya (WP-04). Tidak dipakai atau
/// dikirim otomatis; petugas memilih memakai isian teksnya atau membuangnya.
class _OldDraftNotice extends StatelessWidget {
  const _OldDraftNotice({
    required this.draft,
    required this.onUse,
    required this.onDiscard,
  });

  final Draft draft;
  final VoidCallback onUse;
  final VoidCallback onDiscard;

  @override
  Widget build(BuildContext context) {
    return Container(
      padding: const EdgeInsets.all(12),
      decoration: BoxDecoration(
        color: AppColors.syncWaitingBackground,
        borderRadius: BorderRadius.circular(AppSizes.radiusControl),
        border: Border.all(color: AppColors.syncWaitingBorder),
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Text(
            'Ada draf untuk target atau siklus kerja WO sebelumnya',
            style: AppText.label.copyWith(color: AppColors.syncWaitingText),
          ),
          const SizedBox(height: 4),
          Text(
            'Draf itu tidak dikirim dan tidak dianggap laporan baru. Foto '
            'lama tetap tersimpan di HP. Tinjau, lalu salin isian teksnya '
            'bila masih berlaku, atau buang.',
            style: AppText.caption.copyWith(color: AppColors.syncWaitingText),
          ),
          Wrap(
            spacing: 8,
            children: [
              TextButton(onPressed: onUse, child: const Text('Salin isian')),
              TextButton(onPressed: onDiscard, child: const Text('Buang draf')),
            ],
          ),
        ],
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

/// ID POHON dari target WO (server). Hanya baca; bukan hasil tebakan label.
class _LockedIdPohon extends StatelessWidget {
  const _LockedIdPohon({required this.idPohon, this.originLabel});

  final String idPohon;
  final String? originLabel;

  @override
  Widget build(BuildContext context) {
    return Column(
      key: const ValueKey('row_id_pohon_locked'),
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        Row(
          children: [
            const Icon(
              Icons.lock_outline_rounded,
              size: 18,
              color: AppColors.textMuted,
            ),
            const SizedBox(width: 8),
            Expanded(
              child: Text(
                idPohon,
                style: AppText.body.copyWith(fontWeight: FontWeight.w700),
              ),
            ),
          ],
        ),
        const SizedBox(height: 4),
        Text(
          [
            ?originLabel,
            'Diisi server dari target WO dan tidak dapat diubah.',
          ].join(' · '),
          style: AppText.caption,
        ),
      ],
    );
  }
}
