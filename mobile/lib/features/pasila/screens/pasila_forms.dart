import 'dart:async';

import 'package:flutter/material.dart';

import 'package:mobile/app/app_scope.dart';
import 'package:mobile/core/location/location_capture_controller.dart';
import 'package:mobile/core/media/photo_attachment_controller.dart';
import 'package:mobile/core/media/photo_group.dart';
import 'package:mobile/core/theme/app_colors.dart';
import 'package:mobile/core/theme/app_text.dart';
import 'package:mobile/core/theme/app_theme.dart';
import 'package:mobile/core/time/wib_format.dart';
import 'package:mobile/features/auth/data/field_auth.dart';
import 'package:mobile/features/pasila/data/pasila_api.dart';
import 'package:mobile/features/pasila/data/pasila_submitter.dart';
import 'package:mobile/shared/widgets/actual_location_field.dart';
import 'package:mobile/shared/widgets/load_state.dart';
import 'package:mobile/shared/widgets/photo_attachment_field.dart';
import 'package:mobile/shared/widgets/subpage_app_bar.dart';

/// Kunci draf foto temuan per sesi.
String pasilaFindingDraftKey(String sessionId) => 'pasila-$sessionId-finding';

DateTime _wib(DateTime t) => t.toUtc().add(const Duration(hours: 7));
String _wibLabel(DateTime t) => '${formatWibDateTime(_wib(t))} WIB';

/// Dasar ketiga form PASILA: petugas, waktu kejadian, simpan ke outbox.
abstract class _PasilaFormState<T extends StatefulWidget> extends State<T> {
  FieldSession get session;
  PasilaSessionDetail get detail;
  DateTime Function()? get clock;

  final Set<String> personnel = {};
  DateTime? occurredAt;
  Map<String, String> errors = const {};
  bool submitting = false;

  DateTime now() => (clock ?? DateTime.now)();

  /// Petugas aktif tim dari data awal server (`bootstrap.personnel`).
  List<Map<String, dynamic>> get roster {
    final list = session.bootstrap['personnel'];
    return list is List ? list.whereType<Map<String, dynamic>>().toList() : [];
  }

  /// Waktu awal: sekarang bila masih di dalam shift sesi.
  DateTime? defaultTime({bool allowAfterShift = false}) {
    final t = now().toUtc();
    final start = detail.session.startsAt;
    final end = detail.session.endsAt;
    if (start == null || end == null) return t;
    if (t.isBefore(start)) return null;
    if (!allowAfterShift && !t.isBefore(end)) return null;
    return t;
  }

  Future<void> pickTime({bool allowAfterShift = false}) async {
    final start = detail.session.startsAt ?? now().toUtc();
    final end = allowAfterShift
        ? now().toUtc()
        : (detail.session.endsAt ?? now().toUtc());
    final current = _wib(occurredAt ?? start);
    final first = _wib(start);
    final last = _wib(end);
    final date = await showDatePicker(
      context: context,
      initialDate: DateTime(current.year, current.month, current.day),
      firstDate: DateTime(first.year, first.month, first.day),
      lastDate: DateTime(last.year, last.month, last.day),
      helpText: 'Tanggal kejadian',
    );
    if (date == null || !mounted) return;
    final time = await showTimePicker(
      context: context,
      initialTime: TimeOfDay(hour: current.hour, minute: current.minute),
      helpText: 'Jam kejadian (WIB)',
    );
    if (time == null || !mounted) return;
    setState(() {
      // Dipilih dalam jam WIB, disimpan UTC.
      occurredAt = DateTime.utc(
        date.year,
        date.month,
        date.day,
        time.hour,
        time.minute,
      ).subtract(const Duration(hours: 7));
      errors = {...errors}..remove('occurred_at');
    });
  }

  Future<void> save(String label, Future<int> Function() enqueue) async {
    setState(() => submitting = true);
    final services = AppScope.of(context);
    final messenger = ScaffoldMessenger.of(context);
    try {
      await enqueue();
    } on Object catch (error) {
      if (mounted) setState(() => submitting = false);
      messenger.showSnackBar(
        SnackBar(
          content: Text(
            error.toString().contains('Total ukuran foto')
                ? error.toString()
                : '$label gagal disimpan di HP. Coba lagi.',
          ),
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
            '$label tersimpan di HP dan dikirim otomatis saat ada sinyal.',
          ),
        ),
      );
    if (mounted) await Navigator.of(context).maybePop(true);
  }

  Widget personnelSection() => FormSection(
    title: 'Petugas yang melapor *',
    errorText: errors['personnel_ids'],
    child: roster.isEmpty
        ? Text(
            'Belum ada petugas aktif di tim ini. Hubungi Admin.',
            style: AppText.caption,
          )
        : Wrap(
            spacing: 8,
            runSpacing: 8,
            children: [
              for (final person in roster)
                FilterChip(
                  label: Text(
                    '${person['name'] ?? person['code'] ?? person['id']}',
                  ),
                  selected: personnel.contains('${person['id']}'),
                  onSelected: (on) => setState(() {
                    final id = '${person['id']}';
                    on ? personnel.add(id) : personnel.remove(id);
                  }),
                ),
            ],
          ),
  );

  Widget timeSection(String title, {bool allowAfterShift = false}) {
    final s = detail.session;
    return FormSection(
      title: title,
      errorText: errors['occurred_at'],
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Row(
            children: [
              Expanded(
                child: Text(
                  occurredAt == null ? 'Belum diisi' : _wibLabel(occurredAt!),
                  style: AppText.body,
                ),
              ),
              TextButton(
                onPressed: () => pickTime(allowAfterShift: allowAfterShift),
                child: const Text('Ubah'),
              ),
            ],
          ),
          if (s.startsAt != null && s.endsAt != null)
            Text(
              'Shift ${s.shiftCode}: ${_wibLabel(s.startsAt!)} – '
              '${formatWibTime(_wib(s.endsAt!))}',
              style: AppText.caption,
            ),
        ],
      ),
    );
  }

  Widget submitBar(String label, {required VoidCallback onSubmit}) => SafeArea(
    child: Padding(
      padding: const EdgeInsets.all(AppSizes.screenPadding),
      child: FilledButton.icon(
        onPressed: submitting ? null : onSubmit,
        icon: const Icon(Icons.send_rounded, size: 20),
        label: Text(submitting ? 'Menyimpan...' : label),
      ),
    ),
  );
}

// ------------------------------------------------------------------ Temuan

/// Temuan per titik (`POST /pasila/{id}/findings`, multipart): kode dari
/// `finding_codes` sesi, Section milik Posko, 1–10 foto, GPS HP, waktu di
/// dalam shift sesi, dan petugas.
class PasilaFindingScreen extends StatefulWidget {
  const PasilaFindingScreen({
    super.key,
    required this.session,
    required this.detail,
    this.clock,
  });

  final FieldSession session;
  final PasilaSessionDetail detail;
  final DateTime Function()? clock;

  @override
  State<PasilaFindingScreen> createState() => _PasilaFindingScreenState();
}

class _PasilaFindingScreenState extends _PasilaFormState<PasilaFindingScreen> {
  @override
  FieldSession get session => widget.session;
  @override
  PasilaSessionDetail get detail => widget.detail;
  @override
  DateTime Function()? get clock => widget.clock;

  late final PhotoAttachmentController _photos;
  late final LocationCaptureController _location;
  final _description = TextEditingController();
  final _asset = TextEditingController();
  String? _code;

  /// Null = Section sesi.
  String? _section;

  @override
  void initState() {
    super.initState();
    final services = AppScope.of(context);
    occurredAt = defaultTime();
    _section = detail.session.section == null && detail.sections.length == 1
        ? detail.sections.single.section
        : null;
    _photos = PhotoAttachmentController(
      store: services.photos,
      capture: services.camera,
      ownerKey: session.accountKey,
      draftKey: pasilaFindingDraftKey(detail.session.id),
    )..addListener(_refresh);
    _location = LocationCaptureController(service: services.location)
      ..addListener(_refresh);
    _photos.load();
  }

  void _refresh() {
    if (!mounted) return;
    final message = _photos.message;
    if (message != null) {
      _photos.clearMessage();
      ScaffoldMessenger.of(context)
        ..hideCurrentSnackBar()
        ..showSnackBar(SnackBar(content: Text(message)));
    }
    setState(() {});
  }

  @override
  void dispose() {
    _photos
      ..removeListener(_refresh)
      ..dispose();
    _location
      ..removeListener(_refresh)
      ..dispose();
    _description.dispose();
    _asset.dispose();
    super.dispose();
  }

  FindingInput get _input => FindingInput(
    findingCode: _code,
    description: _description.text,
    section: _section,
    assetLabel: _asset.text,
    location: _location.location,
    photos: _photos.photos,
    personnelIds: personnel.toList(),
    occurredAt: occurredAt,
  );

  Future<void> _submit() async {
    final found = PasilaRules.finding(_input, detail: detail, now: now());
    setState(() => errors = found);
    if (found.isNotEmpty) return;
    final submitter = AppScope.of(context).pasilaSubmitter;
    await save(
      'Temuan',
      () => submitter.finding(
        ownerKey: session.accountKey,
        sessionId: detail.session.id,
        draftKey: pasilaFindingDraftKey(detail.session.id),
        input: _input,
      ),
    );
  }

  @override
  Widget build(BuildContext context) {
    final s = detail.session;
    final codes = detail.findingCodes;
    return Scaffold(
      appBar: SubpageAppBar(
        title: 'Temuan PASILA',
        subtitle: s.code,
        backTooltip: 'Kembali ke sesi PASILA',
      ),
      body: ListView(
        padding: const EdgeInsets.all(AppSizes.screenPadding),
        children: [
          if (s.isClosed) ...[
            const InfoBox(
              'Sesi sudah ditutup. Temuan tetap diterima server dan dicatat '
              'sebagai kiriman setelah sesi ditutup.',
              warning: true,
            ),
            const SizedBox(height: 12),
          ],
          if (codes.isEmpty) ...[
            const InfoBox(
              'Kode temuan PASILA belum tersedia; Admin perlu mengisi '
              'Master Data kategori PASILA_FINDING.',
              warning: true,
            ),
            const SizedBox(height: 12),
          ],
          FormSection(
            title: 'Kode temuan *',
            errorText: errors['finding_code'],
            child: DropdownButton<String>(
              key: const ValueKey('finding_code'),
              isExpanded: true,
              value: _code,
              hint: Text(codes.isEmpty ? 'Tidak ada pilihan' : 'Pilih kode'),
              items: [
                for (final e in codes.entries)
                  DropdownMenuItem(value: e.key, child: Text(e.value)),
              ],
              onChanged: codes.isEmpty
                  ? null
                  : (v) => setState(() => _code = v),
            ),
          ),
          const SizedBox(height: 12),
          FormSection(
            title: 'Section *',
            errorText: errors['section'],
            child: DropdownButton<String?>(
              key: const ValueKey('section'),
              isExpanded: true,
              value: _section,
              hint: Text(
                s.section == null
                    ? 'Pilih Section milik Posko'
                    : 'Section sesi: ${s.section!.label}',
              ),
              items: [
                if (s.section != null)
                  DropdownMenuItem<String?>(
                    child: Text('Section sesi: ${s.section!.label}'),
                  ),
                for (final sec in detail.sections)
                  if (sec.section != s.section?.section)
                    DropdownMenuItem<String?>(
                      value: sec.section,
                      child: Text(sec.label),
                    ),
              ],
              onChanged: (v) => setState(() => _section = v),
            ),
          ),
          const SizedBox(height: 12),
          FormSection(
            title: 'Uraian temuan * (min. 5 karakter)',
            errorText: errors['description'],
            child: TextField(
              key: const ValueKey('description'),
              controller: _description,
              maxLines: 3,
              maxLength: pasilaTextMax,
              decoration: const InputDecoration(
                hintText: 'Mis. dahan bambu menyentuh JTM',
              ),
            ),
          ),
          const SizedBox(height: 12),
          FormSection(
            title: 'Label aset (opsional)',
            child: TextField(
              key: const ValueKey('asset'),
              controller: _asset,
              decoration: const InputDecoration(hintText: 'Mis. tiang JP-045'),
            ),
          ),
          const SizedBox(height: 12),
          if (_photos.loading)
            const LoadingCard('Memuat foto tersimpan...')
          else
            PhotoAttachmentField(
              controller: _photos,
              group: PhotoGroup.finding,
              required: true,
              errorText: errors['photos'],
            ),
          const SizedBox(height: 12),
          ActualLocationField(
            controller: _location,
            errorText: errors['latitude'],
          ),
          const SizedBox(height: 12),
          timeSection('Waktu temuan *'),
          const SizedBox(height: 12),
          personnelSection(),
        ],
      ),
      bottomNavigationBar: submitBar('Simpan temuan', onSubmit: _submit),
    );
  }
}

// ------------------------------------------------------------------- Nihil

/// Laporan nihil eksplisit (`POST /pasila/{id}/nil-report`). Nihil tidak
/// pernah disimpulkan dari daftar temuan yang kosong: petugas harus
/// menyatakannya dan menyebut area/rute yang dipatroli.
class PasilaNilScreen extends StatefulWidget {
  const PasilaNilScreen({
    super.key,
    required this.session,
    required this.detail,
    this.clock,
  });

  final FieldSession session;
  final PasilaSessionDetail detail;
  final DateTime Function()? clock;

  @override
  State<PasilaNilScreen> createState() => _PasilaNilScreenState();
}

class _PasilaNilScreenState extends _PasilaFormState<PasilaNilScreen> {
  @override
  FieldSession get session => widget.session;
  @override
  PasilaSessionDetail get detail => widget.detail;
  @override
  DateTime Function()? get clock => widget.clock;

  late final LocationCaptureController _location;
  final _note = TextEditingController();
  bool _confirmed = false;

  @override
  void initState() {
    super.initState();
    occurredAt = defaultTime();
    _location = LocationCaptureController(
      service: AppScope.of(context).location,
    )..addListener(_refresh);
  }

  void _refresh() {
    if (mounted) setState(() {});
  }

  @override
  void dispose() {
    _location
      ..removeListener(_refresh)
      ..dispose();
    _note.dispose();
    super.dispose();
  }

  NilInput get _input => NilInput(
    note: _note.text,
    location: _location.location,
    personnelIds: personnel.toList(),
    occurredAt: occurredAt,
    confirmed: _confirmed,
  );

  Future<void> _submit() async {
    final found = PasilaRules.nil(_input, detail: detail, now: now());
    setState(() => errors = found);
    if (found.isNotEmpty) return;
    final submitter = AppScope.of(context).pasilaSubmitter;
    await save(
      'Laporan nihil',
      () => submitter.nil(
        ownerKey: session.accountKey,
        sessionId: detail.session.id,
        input: _input,
      ),
    );
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: SubpageAppBar(
        title: 'Laporan nihil',
        subtitle: detail.session.code,
        backTooltip: 'Kembali ke sesi PASILA',
      ),
      body: ListView(
        padding: const EdgeInsets.all(AppSizes.screenPadding),
        children: [
          const InfoBox(
            'Nihil = patroli sudah dilakukan dan tidak ada temuan. Bila '
            'kemudian ada temuan, laporan nihil otomatis digantikan oleh '
            'temuan di server.',
          ),
          const SizedBox(height: 12),
          FormSection(
            title: 'Pernyataan *',
            errorText: errors['confirmed'],
            // Material sendiri agar efek sentuh tidak tertutup latar kartu.
            child: Material(
              type: MaterialType.transparency,
              child: CheckboxListTile(
                contentPadding: EdgeInsets.zero,
                value: _confirmed,
                onChanged: (v) => setState(() => _confirmed = v ?? false),
                title: const Text(
                  'Saya menyatakan patroli shift ini selesai tanpa temuan.',
                ),
              ),
            ),
          ),
          const SizedBox(height: 12),
          FormSection(
            title: 'Area/rute yang dipatroli * (min. 10 karakter)',
            errorText: errors['note'],
            child: TextField(
              key: const ValueKey('note'),
              controller: _note,
              maxLines: 3,
              maxLength: pasilaTextMax,
              decoration: const InputDecoration(
                hintText: 'Mis. Penyulang REOG dari LBSM Gunung Mas s.d. GH',
              ),
            ),
          ),
          const SizedBox(height: 12),
          ActualLocationField(
            controller: _location,
            errorText: errors['latitude'],
          ),
          const SizedBox(height: 12),
          timeSection('Waktu laporan *'),
          const SizedBox(height: 12),
          personnelSection(),
        ],
      ),
      bottomNavigationBar: submitBar('Simpan laporan nihil', onSubmit: _submit),
    );
  }
}

// ------------------------------------------------------------------- Tutup

/// Penutupan sesi (`POST /pasila/{id}/close`). Server mensyaratkan laporan
/// patroli (temuan atau nihil) sudah diterima; kiriman di HP dikirim lebih
/// dulu karena satu antrean. Peringatan server ditampilkan di sesi.
class PasilaCloseScreen extends StatefulWidget {
  const PasilaCloseScreen({
    super.key,
    required this.session,
    required this.detail,
    this.clock,
  });

  final FieldSession session;
  final PasilaSessionDetail detail;
  final DateTime Function()? clock;

  @override
  State<PasilaCloseScreen> createState() => _PasilaCloseScreenState();
}

class _PasilaCloseScreenState extends _PasilaFormState<PasilaCloseScreen> {
  @override
  FieldSession get session => widget.session;
  @override
  PasilaSessionDetail get detail => widget.detail;
  @override
  DateTime Function()? get clock => widget.clock;

  late final LocationCaptureController _location;
  final _note = TextEditingController();

  @override
  void initState() {
    super.initState();
    occurredAt = defaultTime(allowAfterShift: true);
    _location = LocationCaptureController(
      service: AppScope.of(context).location,
    )..addListener(_refresh);
  }

  void _refresh() {
    if (mounted) setState(() {});
  }

  @override
  void dispose() {
    _location
      ..removeListener(_refresh)
      ..dispose();
    _note.dispose();
    super.dispose();
  }

  CloseInput get _input => CloseInput(
    personnelIds: personnel.toList(),
    occurredAt: occurredAt,
    note: _note.text,
    location: _location.location,
  );

  Future<void> _submit() async {
    final found = PasilaRules.close(_input, detail: detail, now: now());
    setState(() => errors = found);
    if (found.isNotEmpty) return;
    final submitter = AppScope.of(context).pasilaSubmitter;
    await save(
      'Penutupan sesi',
      () => submitter.close(
        ownerKey: session.accountKey,
        sessionId: detail.session.id,
        input: _input,
      ),
    );
  }

  @override
  Widget build(BuildContext context) {
    final s = detail.session;
    return Scaffold(
      appBar: SubpageAppBar(
        title: 'Tutup sesi PASILA',
        subtitle: s.code,
        backTooltip: 'Kembali ke sesi PASILA',
      ),
      body: ListView(
        padding: const EdgeInsets.all(AppSizes.screenPadding),
        children: [
          InfoBox(
            'Hasil: ${s.findingCount > 0 ? '${s.findingCount} temuan' : s.patrolStatus.label}. '
            'Penutupan tidak menunggu target P0 atau ACC reschedule APKUK; '
            'peringatan dari server tampil di halaman sesi setelah terkirim.',
          ),
          const SizedBox(height: 12),
          timeSection('Waktu penutupan *', allowAfterShift: true),
          const SizedBox(height: 12),
          personnelSection(),
          const SizedBox(height: 12),
          FormSection(
            title: 'Catatan (opsional)',
            errorText: errors['note'],
            child: TextField(
              key: const ValueKey('note'),
              controller: _note,
              maxLines: 2,
              maxLength: pasilaTextMax,
              decoration: const InputDecoration(hintText: 'Patroli selesai'),
            ),
          ),
          const SizedBox(height: 12),
          ActualLocationField(
            controller: _location,
            errorText: errors['latitude'],
          ),
        ],
      ),
      bottomNavigationBar: submitBar('Tutup sesi', onSubmit: _submit),
    );
  }
}

// --------------------------------------------------------------- Komponen

class InfoBox extends StatelessWidget {
  const InfoBox(this.text, {super.key, this.warning = false});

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

class FormSection extends StatelessWidget {
  const FormSection({
    super.key,
    required this.title,
    required this.child,
    this.errorText,
  });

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
