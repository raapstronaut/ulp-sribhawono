import 'dart:async';

import 'package:flutter/material.dart';

import 'package:mobile/app/app_scope.dart';
import 'package:mobile/core/location/location_capture_controller.dart';
import 'package:mobile/core/media/photo_attachment_controller.dart';
import 'package:mobile/core/media/photo_group.dart';
import 'package:mobile/core/theme/app_text.dart';
import 'package:mobile/core/theme/app_theme.dart';
import 'package:mobile/features/auth/data/field_auth.dart';
import 'package:mobile/features/pasila/screens/pasila_forms.dart'
    show FormSection, InfoBox;
import 'package:mobile/features/posko/data/p0_field.dart';
import 'package:mobile/features/posko/data/posko_ops_source.dart';
import 'package:mobile/shared/widgets/actual_location_field.dart';
import 'package:mobile/shared/widgets/photo_attachment_field.dart';
import 'package:mobile/shared/widgets/subpage_app_bar.dart';

/// Kunci draf foto "jadikan temuan" per P0.
String p0FindingDraftKey(String p0Id) => 'p0-$p0Id-finding';

Future<void> _saved(BuildContext context, String message) async {
  final messenger = ScaffoldMessenger.of(context);
  messenger
    ..hideCurrentSnackBar()
    ..showSnackBar(SnackBar(content: Text(message)));
  await Navigator.of(context).maybePop(true);
}

/// Buat P0 lapangan dari WO harian yang sedang dikerjakan atau dari sesi
/// PASILA (`POST /p0`, WP-03). Tidak memerlukan ACC awal; WO P0 baru langsung
/// dikerjakan dan hasilnya diverifikasi TL Teknik. Server dapat menjawab
/// 403 `FIELD_P0_DISABLED` bila fitur belum diaktifkan: kiriman ditahan di HP.
class P0CreateScreen extends StatefulWidget {
  const P0CreateScreen({
    super.key,
    required this.session,
    required this.source,
    required this.sourceId,
    required this.sourceLabel,
    required this.groupKey,
    this.defaultSection,
  });

  final FieldSession session;
  final P0OriginType source;
  final String sourceId;

  /// Kode WO atau sesi PASILA, untuk judul.
  final String sourceLabel;

  /// Grup outbox sumbernya, agar P0 dikirim sesudah mulai/laporan WO itu.
  final String groupKey;
  final String? defaultSection;

  @override
  State<P0CreateScreen> createState() => _P0CreateScreenState();
}

class _P0CreateScreenState extends State<P0CreateScreen> {
  late final LocationCaptureController _location;
  final _description = TextEditingController();
  final _asset = TextEditingController();
  late final TextEditingController _section = TextEditingController(
    text: widget.defaultSection ?? '',
  );
  Map<String, String> _errors = const {};
  bool _submitting = false;

  @override
  void initState() {
    super.initState();
    _location = LocationCaptureController(
      service: AppScope.of(context).location,
    )..addListener(() => mounted ? setState(() {}) : null);
  }

  @override
  void dispose() {
    _location.dispose();
    _description.dispose();
    _asset.dispose();
    _section.dispose();
    super.dispose();
  }

  P0CreateInput get _input => P0CreateInput(
    source: widget.source,
    sourceId: widget.sourceId,
    description: _description.text,
    location: _location.location,
    assetLabel: _asset.text,
    section: _section.text,
  );

  Future<void> _submit() async {
    final found = P0FieldRules.create(_input);
    setState(() => _errors = found);
    if (found.isNotEmpty) return;
    setState(() => _submitting = true);
    final services = AppScope.of(context);
    try {
      await services.p0FieldSubmitter.create(
        ownerKey: widget.session.accountKey,
        input: _input,
        groupKey: widget.groupKey,
      );
    } on Object {
      if (mounted) setState(() => _submitting = false);
      if (!mounted) return;
      ScaffoldMessenger.of(context).showSnackBar(
        const SnackBar(content: Text('P0 gagal disimpan di HP. Coba lagi.')),
      );
      return;
    }
    unawaited(services.sync.requestSync());
    if (!mounted) return;
    await _saved(
      context,
      'P0 tersimpan di HP dan dikirim otomatis saat ada sinyal.',
    );
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: SubpageAppBar(
        title: 'Buat P0',
        subtitle: widget.sourceLabel,
        backTooltip: 'Kembali',
      ),
      body: ListView(
        padding: const EdgeInsets.all(AppSizes.screenPadding),
        children: [
          const InfoBox(
            'P0 lapangan langsung menjadi pekerjaan POSKO tanpa ACC awal. '
            'Hasilnya dikirim sebagai laporan dan diverifikasi TL Teknik. '
            'Fitur ini dapat belum aktif di server; kiriman tetap aman di HP.',
          ),
          const SizedBox(height: 12),
          FormSection(
            title: 'Masalah P0 *',
            errorText: _errors['description'],
            child: TextField(
              controller: _description,
              minLines: 3,
              maxLines: 6,
              decoration: const InputDecoration(
                hintText: 'Uraikan kondisi yang perlu ditangani segera',
                border: OutlineInputBorder(),
              ),
            ),
          ),
          const SizedBox(height: 12),
          ActualLocationField(
            controller: _location,
            title: 'Koordinat P0 *',
            subtitle: 'Posisi GPS HP saat ini di lokasi masalah',
            errorText: _errors['latitude'],
          ),
          const SizedBox(height: 12),
          FormSection(
            title: 'Aset dan Section (opsional)',
            child: Column(
              children: [
                TextField(
                  controller: _asset,
                  decoration: InputDecoration(
                    labelText: 'Label aset / tiang',
                    errorText: _errors['asset_label'],
                    border: const OutlineInputBorder(),
                  ),
                ),
                const SizedBox(height: 10),
                TextField(
                  controller: _section,
                  decoration: InputDecoration(
                    labelText: 'Section',
                    errorText: _errors['section'],
                    border: const OutlineInputBorder(),
                  ),
                ),
              ],
            ),
          ),
          const SizedBox(height: 16),
          FilledButton.icon(
            onPressed: _submitting ? null : _submit,
            icon: const Icon(Icons.send_rounded, size: 20),
            label: Text(_submitting ? 'Menyimpan...' : 'Simpan & kirim P0'),
          ),
        ],
      ),
    );
  }
}

/// P0 yang tidak dapat diselesaikan dijadikan temuan lapangan untuk tindak
/// lanjut TL (`POST /p0/{id}/to-finding`). WO P0 menjadi
/// `SELESAI_DITERUSKAN`, yang bukan selesai fisik.
class P0ToFindingScreen extends StatefulWidget {
  const P0ToFindingScreen({super.key, required this.session, required this.p0});

  final FieldSession session;
  final P0Summary p0;

  @override
  State<P0ToFindingScreen> createState() => _P0ToFindingScreenState();
}

class _P0ToFindingScreenState extends State<P0ToFindingScreen> {
  late final PhotoAttachmentController _before;
  late final PhotoAttachmentController _after;
  late final LocationCaptureController _location;
  final _reason = TextEditingController();
  final _notes = TextEditingController();
  Map<String, String> _errors = const {};
  bool _submitting = false;

  @override
  void initState() {
    super.initState();
    final services = AppScope.of(context);
    final draft = p0FindingDraftKey(widget.p0.id);
    PhotoAttachmentController make(String suffix) => PhotoAttachmentController(
      store: services.photos,
      capture: services.camera,
      ownerKey: widget.session.accountKey,
      draftKey: '$draft-$suffix',
    )..addListener(() => mounted ? setState(() {}) : null);
    _before = make('before');
    _after = make('after');
    unawaited(_before.load());
    unawaited(_after.load());
    _location = LocationCaptureController(service: services.location)
      ..addListener(() => mounted ? setState(() {}) : null);
  }

  @override
  void dispose() {
    _before.dispose();
    _after.dispose();
    _location.dispose();
    _reason.dispose();
    _notes.dispose();
    super.dispose();
  }

  P0ToFindingInput get _input => P0ToFindingInput(
    reason: _reason.text,
    notes: _notes.text,
    location: _location.location,
    photosBefore: _before.of(PhotoGroup.before),
    photosAfter: _after.of(PhotoGroup.after),
  );

  Future<void> _submit() async {
    final found = P0FieldRules.toFinding(_input);
    setState(() => _errors = found);
    if (found.isNotEmpty) return;
    setState(() => _submitting = true);
    final services = AppScope.of(context);
    try {
      // Foto "before" dan "after" memakai draf terpisah; yang kedua dibuang
      // setelah kiriman dibekukan.
      await services.p0FieldSubmitter.toFinding(
        ownerKey: widget.session.accountKey,
        p0Id: widget.p0.id,
        workOrderId: widget.p0.workOrderId,
        draftKey: '${p0FindingDraftKey(widget.p0.id)}-before',
        input: _input,
      );
      await services.photos.deleteDraft(
        widget.session.accountKey,
        '${p0FindingDraftKey(widget.p0.id)}-after',
      );
    } on Object catch (error) {
      if (mounted) setState(() => _submitting = false);
      if (!mounted) return;
      ScaffoldMessenger.of(context).showSnackBar(
        SnackBar(
          content: Text(
            error.toString().contains('Total ukuran foto')
                ? error.toString()
                : 'Gagal menyimpan di HP. Coba lagi.',
          ),
        ),
      );
      return;
    }
    unawaited(services.sync.requestSync());
    if (!mounted) return;
    await _saved(
      context,
      'Temuan tersimpan di HP dan dikirim otomatis saat ada sinyal.',
    );
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: SubpageAppBar(
        title: 'Jadikan temuan',
        subtitle: widget.p0.code,
        backTooltip: 'Kembali',
      ),
      body: ListView(
        padding: const EdgeInsets.all(AppSizes.screenPadding),
        children: [
          const InfoBox(
            'Gunakan hanya bila P0 tidak dapat diselesaikan di lapangan. WO '
            'P0 menjadi "Selesai Diteruskan" (bukan selesai fisik) dan TL '
            'Teknik menentukan tindak lanjut.',
            warning: true,
          ),
          const SizedBox(height: 12),
          FormSection(
            title: 'Alasan tidak dapat diselesaikan *',
            errorText: _errors['reason'],
            child: TextField(
              controller: _reason,
              minLines: 3,
              maxLines: 6,
              decoration: const InputDecoration(border: OutlineInputBorder()),
            ),
          ),
          const SizedBox(height: 12),
          FormSection(
            title: 'Catatan (opsional)',
            errorText: _errors['notes'],
            child: TextField(
              controller: _notes,
              minLines: 2,
              maxLines: 4,
              decoration: const InputDecoration(border: OutlineInputBorder()),
            ),
          ),
          const SizedBox(height: 12),
          ActualLocationField(
            controller: _location,
            title: 'Koordinat (opsional)',
            subtitle: 'Posisi GPS HP saat ini',
            errorText: _errors['latitude'],
          ),
          const SizedBox(height: 12),
          PhotoAttachmentField(controller: _before, group: PhotoGroup.before),
          const SizedBox(height: 12),
          PhotoAttachmentField(
            controller: _after,
            group: PhotoGroup.after,
            errorText: _errors['photos'],
          ),
          const SizedBox(height: 8),
          Text(
            'Tidak ada ACC awal. Diterima server belum berarti divalidasi TL.',
            style: AppText.caption,
          ),
          const SizedBox(height: 16),
          FilledButton.icon(
            onPressed: _submitting ? null : _submit,
            icon: const Icon(Icons.flag_outlined, size: 20),
            label: Text(_submitting ? 'Menyimpan...' : 'Simpan & kirim temuan'),
          ),
        ],
      ),
    );
  }
}
