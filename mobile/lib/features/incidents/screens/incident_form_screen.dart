import 'dart:async';

import 'package:flutter/material.dart';

import 'package:mobile/app/app_scope.dart';
import 'package:mobile/core/location/location_capture_controller.dart';
import 'package:mobile/core/media/photo_attachment_controller.dart';
import 'package:mobile/core/media/photo_group.dart';
import 'package:mobile/core/storage/draft_repository.dart';
import 'package:mobile/core/storage/local_database.dart';
import 'package:mobile/core/theme/app_text.dart';
import 'package:mobile/core/theme/app_theme.dart';
import 'package:mobile/core/time/wib_format.dart';
import 'package:mobile/features/auth/data/field_auth.dart';
import 'package:mobile/features/incidents/data/incident_models.dart';
import 'package:mobile/features/incidents/data/incident_submitter.dart';
import 'package:mobile/features/pasila/screens/pasila_forms.dart'
    show FormSection, InfoBox;
import 'package:mobile/shared/widgets/actual_location_field.dart';
import 'package:mobile/shared/widgets/photo_attachment_field.dart';
import 'package:mobile/shared/widgets/subpage_app_bar.dart';

enum IncidentFormMode { create, recovery, correction }

/// Form laporan gangguan baru, pelaporan pemulihan, dan koreksi.
///
/// Semua mode menyimpan ke outbox (tahan offline). Isian dan foto disimpan
/// sebagai draf di HP sampai dikirim. Tidak ada WO yang dibuat dari sini.
class IncidentFormScreen extends StatefulWidget {
  const IncidentFormScreen({
    super.key,
    required this.session,
    this.mode = IncidentFormMode.create,
    this.report,
    this.clock,
  });

  final FieldSession session;
  final IncidentFormMode mode;

  /// Wajib untuk pemulihan dan koreksi.
  final IncidentReport? report;
  final DateTime Function()? clock;

  @override
  State<IncidentFormScreen> createState() => _IncidentFormScreenState();
}

class _IncidentFormScreenState extends State<IncidentFormScreen> {
  late final PhotoAttachmentController _photos;
  late final LocationCaptureController _location;
  late final DraftRepository _drafts;
  final _description = TextEditingController();
  final _actions = TextEditingController();
  final _causeNote = TextEditingController();
  final _noTiang = TextEditingController();
  final _asset = TextEditingController();
  final _apkt = TextEditingController();
  final _note = TextEditingController();

  String? _penyulang;
  String? _cause;
  DateTime? _occurredAt;
  DateTime? _recoveredAt;
  bool _recovered = false;
  Map<String, String> _errors = const {};
  bool _submitting = false;
  bool _restoring = true;
  bool _submitted = false;
  Timer? _saveTimer;

  FieldSession get _session => widget.session;
  IncidentFormMode get _mode => widget.mode;

  String get _draftKey => switch (_mode) {
    IncidentFormMode.create => incidentCreateDraftKey,
    IncidentFormMode.recovery => incidentRecoveryDraftKey(widget.report!.id),
    IncidentFormMode.correction => incidentCorrectionDraftKey(
      widget.report!.id,
    ),
  };

  DateTime _now() => (widget.clock ?? DateTime.now)();

  List<Map<String, dynamic>> _list(Object? value) => value is List
      ? [
          for (final e in value)
            if (e is Map) Map<String, dynamic>.from(e),
        ]
      : const [];

  List<Map<String, dynamic>> get _penyulangs =>
      _list(_session.bootstrap['penyulangs']);

  List<Map<String, dynamic>> get _causes {
    final refs = _session.bootstrap['reference_codes'];
    return refs is Map ? _list(refs['INCIDENT_CAUSE']) : const [];
  }

  @override
  void initState() {
    super.initState();
    final services = AppScope.of(context);
    _drafts = DraftRepository(services.local, _session.accountKey);
    _photos = PhotoAttachmentController(
      store: services.photos,
      capture: services.camera,
      ownerKey: _session.accountKey,
      draftKey: _draftKey,
    )..addListener(_onPhotos);
    _location = LocationCaptureController(service: services.location)
      ..addListener(_scheduleSave);
    for (final c in [
      _description,
      _actions,
      _causeNote,
      _noTiang,
      _asset,
      _apkt,
      _note,
    ]) {
      c.addListener(_scheduleSave);
    }
    _seed();
    unawaited(_restore());
  }

  /// Nilai awal: laporan baru = sekarang; koreksi = isi laporan saat ini.
  void _seed() {
    final r = widget.report;
    switch (_mode) {
      case IncidentFormMode.create:
        _occurredAt = _now().toUtc();
      case IncidentFormMode.recovery:
        _recoveredAt = _now().toUtc();
      case IncidentFormMode.correction:
        _penyulang = r?.penyulangId;
        _cause = r?.causeCode;
        _occurredAt = r?.occurredAt?.toUtc();
        _recoveredAt = r?.recoveredAt?.toUtc();
        _recovered = _recoveredAt != null;
        _description.text = r?.description ?? '';
        _actions.text = r?.actionsTaken ?? '';
        _causeNote.text = r?.causeNote ?? '';
        _noTiang.text = r?.noTiang ?? '';
        _asset.text = r?.assetLabel ?? '';
        _apkt.text = r?.apktNumber ?? '';
    }
  }

  Future<void> _restore() async {
    try {
      await _photos.load();
      final draft = await _drafts.get(_draftKey);
      if (draft != null && mounted) {
        final f = draft.payload;
        setState(() {
          _penyulang = f['penyulang_id'] as String? ?? _penyulang;
          _cause = f['cause_code'] as String?;
          _occurredAt =
              DateTime.tryParse('${f['occurred_at'] ?? ''}')?.toUtc() ??
              _occurredAt;
          _recoveredAt = DateTime.tryParse('${f['recovered_at'] ?? ''}')
              ?.toUtc();
          _recovered = f['recovered'] == true;
          _description.text = f['description'] as String? ?? '';
          _actions.text = f['actions_taken'] as String? ?? '';
          _causeNote.text = f['cause_note'] as String? ?? '';
          _noTiang.text = f['no_tiang'] as String? ?? '';
          _asset.text = f['asset_label'] as String? ?? '';
          _apkt.text = f['apkt_number'] as String? ?? '';
          _note.text = f['note'] as String? ?? '';
        });
      }
    } on Object {
      // Draf tidak terbaca: form kosong; draf lama tidak ditimpa sampai
      // petugas mengubah isian.
    } finally {
      if (mounted) setState(() => _restoring = false);
    }
  }

  void _onPhotos() {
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

  void _scheduleSave() {
    if (_restoring || _submitted) return;
    _saveTimer?.cancel();
    _saveTimer = Timer(const Duration(milliseconds: 500), _saveNow);
  }

  Future<void> _saveNow() async {
    if (_restoring || _submitted) return;
    try {
      await _drafts.save(
        Draft(
          draftKey: _draftKey,
          kind: switch (_mode) {
            IncidentFormMode.create => incidentCreateKind,
            IncidentFormMode.recovery => incidentRecoveryKind,
            IncidentFormMode.correction => incidentCorrectionKind,
          },
          formVersion: incidentFormVersion,
          payload: {
            'penyulang_id': _penyulang,
            'cause_code': _cause,
            'occurred_at': _occurredAt?.toIso8601String(),
            'recovered_at': _recoveredAt?.toIso8601String(),
            'recovered': _recovered,
            'description': _description.text,
            'actions_taken': _actions.text,
            'cause_note': _causeNote.text,
            'no_tiang': _noTiang.text,
            'asset_label': _asset.text,
            'apkt_number': _apkt.text,
            'note': _note.text,
          },
        ),
      );
    } on Object {
      // Penyimpanan draf gagal tidak boleh menghentikan petugas mengisi.
    }
  }

  @override
  void dispose() {
    _saveTimer?.cancel();
    if (!_restoring && !_submitted) unawaited(_saveNow());
    _photos
      ..removeListener(_onPhotos)
      ..dispose();
    _location
      ..removeListener(_scheduleSave)
      ..dispose();
    for (final c in [
      _description,
      _actions,
      _causeNote,
      _noTiang,
      _asset,
      _apkt,
      _note,
    ]) {
      c.dispose();
    }
    super.dispose();
  }

  DateTime _wib(DateTime t) => t.toUtc().add(const Duration(hours: 7));
  String _wibLabel(DateTime t) => '${formatWibDateTime(_wib(t))} WIB';

  Future<DateTime?> _pick(DateTime? initial, String help) async {
    final current = _wib(initial ?? _now());
    final date = await showDatePicker(
      context: context,
      initialDate: DateTime(current.year, current.month, current.day),
      firstDate: DateTime(2020),
      lastDate: _wib(_now()).add(const Duration(days: 1)),
      helpText: help,
    );
    if (date == null || !mounted) return null;
    final time = await showTimePicker(
      context: context,
      initialTime: TimeOfDay(hour: current.hour, minute: current.minute),
      helpText: '$help (WIB)',
    );
    if (time == null) return null;
    return DateTime.utc(
      date.year,
      date.month,
      date.day,
      time.hour,
      time.minute,
    ).subtract(const Duration(hours: 7));
  }

  IncidentInput get _input => IncidentInput(
    penyulangId: _penyulang,
    occurredAt: _occurredAt,
    recoveredAt: _recovered ? _recoveredAt : null,
    description: _description.text,
    actionsTaken: _actions.text,
    causeCode: _cause,
    causeNote: _causeNote.text,
    noTiang: _noTiang.text,
    assetLabel: _asset.text,
    apktNumber: _apkt.text,
    location: _location.location,
    photos: _photos.photos,
  );

  Set<String> get _penyulangIds => {for (final p in _penyulangs) '${p['id']}'};
  Set<String> get _causeCodes => {for (final c in _causes) '${c['code']}'};

  Future<void> _submit() async {
    final services = AppScope.of(context);
    final submitter = services.incidentSubmitter;
    final owner = _session.accountKey;
    final Map<String, String> found;
    Future<int> Function() enqueue;
    switch (_mode) {
      case IncidentFormMode.create:
        found = IncidentRules.create(
          _input,
          penyulangIds: _penyulangIds,
          causeCodes: _causeCodes,
          now: _now(),
        );
        enqueue = () => submitter.create(
          ownerKey: owner,
          draftKey: _draftKey,
          input: _input,
        );
      case IncidentFormMode.recovery:
        final recovery = RecoveryInput(
          recoveredAt: _recoveredAt,
          actionsTaken: _actions.text,
          photos: _photos.photos,
        );
        found = IncidentRules.recovery(
          recovery,
          occurredAt: widget.report?.occurredAt,
          now: _now(),
        );
        enqueue = () => submitter.recovery(
          ownerKey: owner,
          incidentId: widget.report!.id,
          draftKey: _draftKey,
          input: recovery,
        );
      case IncidentFormMode.correction:
        final changes = _changes();
        found = IncidentRules.correction(
          _input,
          penyulangIds: _penyulangIds,
          causeCodes: _causeCodes,
          now: _now(),
        );
        if (changes.isEmpty && _photos.photos.isEmpty) {
          found['description'] =
              'Belum ada isian yang diubah. Ubah data yang perlu dikoreksi.';
        }
        enqueue = () => submitter.correction(
          ownerKey: owner,
          incidentId: widget.report!.id,
          draftKey: _draftKey,
          changes: changes,
          note: _note.text,
          photoList: _photos.photos,
        );
    }
    setState(() => _errors = found);
    if (found.isNotEmpty) return;

    setState(() => _submitting = true);
    final messenger = ScaffoldMessenger.of(context);
    try {
      await enqueue();
    } on Object catch (error) {
      if (mounted) setState(() => _submitting = false);
      messenger.showSnackBar(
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
    _submitted = true;
    unawaited(services.sync.requestSync());
    messenger
      ..hideCurrentSnackBar()
      ..showSnackBar(
        const SnackBar(
          content: Text(
            'Tersimpan di HP dan dikirim otomatis saat ada sinyal. '
            'Diterima server belum berarti tervalidasi TL.',
          ),
        ),
      );
    if (mounted) await Navigator.of(context).maybePop(true);
  }

  /// Hanya field yang berbeda dari laporan saat ini.
  Map<String, dynamic> _changes() {
    final r = widget.report!;
    final out = <String, dynamic>{};
    void text(String key, String value, String? old) {
      if (value.trim() != (old ?? '')) out[key] = value.trim();
    }

    if (_penyulang != null && _penyulang != r.penyulangId) {
      out['penyulang_id'] = _penyulang;
    }
    if (_occurredAt != null && _occurredAt != r.occurredAt?.toUtc()) {
      out['occurred_at'] = isoUtc(_occurredAt!);
    }
    if (_recovered &&
        _recoveredAt != null &&
        _recoveredAt != r.recoveredAt?.toUtc()) {
      out['recovered_at'] = isoUtc(_recoveredAt!);
    }
    if (_cause != null && _cause != r.causeCode) out['cause_code'] = _cause;
    text('description', _description.text, r.description);
    text('actions_taken', _actions.text, r.actionsTaken);
    text('cause_note', _causeNote.text, r.causeNote);
    text('no_tiang', _noTiang.text, r.noTiang);
    text('asset_label', _asset.text, r.assetLabel);
    text('apkt_number', _apkt.text, r.apktNumber);
    final loc = _location.location;
    if (loc != null) out.addAll(loc.toApiFields());
    // Field kosong tidak dikirim: server tidak boleh menerima string kosong
    // sebagai "hapus"; penghapusan data dilakukan TL.
    out.removeWhere((_, v) => v is String && v.isEmpty);
    return out;
  }

  String get _title => switch (_mode) {
    IncidentFormMode.create => 'Lapor gangguan',
    IncidentFormMode.recovery => 'Laporkan pemulihan',
    IncidentFormMode.correction => 'Koreksi laporan',
  };

  Widget _timeRow(
    String title,
    DateTime? value,
    ValueChanged<DateTime?> onPicked, {
    String? error,
  }) => FormSection(
    title: title,
    errorText: error,
    child: Row(
      children: [
        Expanded(
          child: Text(
            value == null ? 'Belum diisi' : _wibLabel(value),
            style: AppText.body,
          ),
        ),
        TextButton(
          onPressed: () async {
            final picked = await _pick(value, title);
            if (picked != null && mounted) {
              setState(() => onPicked(picked));
              _scheduleSave();
            }
          },
          child: const Text('Ubah'),
        ),
      ],
    ),
  );

  Widget _text(
    String label,
    TextEditingController c, {
    String? errorKey,
    int lines = 1,
    String? hint,
  }) => Padding(
    padding: const EdgeInsets.only(bottom: 12),
    child: TextField(
      controller: c,
      minLines: lines,
      maxLines: lines == 1 ? 1 : lines + 3,
      decoration: InputDecoration(
        labelText: label,
        hintText: hint,
        errorText: errorKey == null ? null : _errors[errorKey],
        border: const OutlineInputBorder(),
      ),
    ),
  );

  @override
  Widget build(BuildContext context) {
    final isCreate = _mode == IncidentFormMode.create;
    final isRecovery = _mode == IncidentFormMode.recovery;
    final isCorrection = _mode == IncidentFormMode.correction;
    final report = widget.report;
    return Scaffold(
      appBar: SubpageAppBar(
        title: _title,
        subtitle: report?.code ?? 'Berdiri sendiri, tanpa WO atau PASILA',
        backTooltip: 'Kembali',
      ),
      body: _restoring
          ? const Center(child: CircularProgressIndicator())
          : ListView(
              padding: const EdgeInsets.all(AppSizes.screenPadding),
              children: [
                const InfoBox(
                  'Isian disimpan di HP dan dikirim otomatis. "Diterima" '
                  'server tidak sama dengan "tervalidasi TL". Data yang belum '
                  'diketahui boleh dikosongkan; jangan diisi perkiraan.',
                ),
                const SizedBox(height: 12),
                if (isCorrection && report?.validationNote != null) ...[
                  InfoBox(
                    'Catatan TL: ${report!.validationNote}',
                    warning: true,
                  ),
                  const SizedBox(height: 12),
                ],
                if (!isRecovery) ...[
                  FormSection(
                    title: 'Penyulang *',
                    errorText: _errors['penyulang_id'],
                    child: _penyulangs.isEmpty
                        ? Text(
                            'Daftar penyulang belum tersedia. Muat ulang '
                            'sesi saat online.',
                            style: AppText.caption,
                          )
                        : DropdownButtonFormField<String>(
                            initialValue: _penyulangIds.contains(_penyulang)
                                ? _penyulang
                                : null,
                            isExpanded: true,
                            hint: const Text('Pilih penyulang'),
                            items: [
                              for (final p in _penyulangs)
                                DropdownMenuItem(
                                  value: '${p['id']}',
                                  child: Text(
                                    '${p['name'] ?? p['code']}',
                                    overflow: TextOverflow.ellipsis,
                                  ),
                                ),
                            ],
                            onChanged: (v) {
                              setState(() => _penyulang = v);
                              _scheduleSave();
                            },
                          ),
                  ),
                  const SizedBox(height: 12),
                  _timeRow(
                    'Waktu kejadian *',
                    _occurredAt,
                    (v) => _occurredAt = v,
                    error: _errors['occurred_at'],
                  ),
                  const SizedBox(height: 12),
                  FormSection(
                    title: 'Status pemulihan',
                    child: SegmentedButton<bool>(
                      segments: const [
                        ButtonSegment(value: false, label: Text('Berlangsung')),
                        ButtonSegment(value: true, label: Text('Sudah pulih')),
                      ],
                      selected: {_recovered},
                      onSelectionChanged: (v) {
                        setState(() {
                          _recovered = v.first;
                          if (_recovered) _recoveredAt ??= _now().toUtc();
                        });
                        _scheduleSave();
                      },
                    ),
                  ),
                  if (_recovered) ...[
                    const SizedBox(height: 12),
                    _timeRow(
                      'Waktu pulih *',
                      _recoveredAt,
                      (v) => _recoveredAt = v,
                      error: _errors['recovered_at'],
                    ),
                  ],
                  const SizedBox(height: 12),
                  _text(
                    'Uraian kejadian *',
                    _description,
                    errorKey: 'description',
                    lines: 3,
                  ),
                  _text('Tindakan yang dilakukan', _actions, lines: 2),
                  FormSection(
                    title: 'Penyebab (opsional)',
                    errorText: _errors['cause_code'],
                    child: DropdownButtonFormField<String?>(
                      initialValue: _causeCodes.contains(_cause)
                          ? _cause
                          : null,
                      isExpanded: true,
                      items: [
                        const DropdownMenuItem<String?>(
                          value: null,
                          child: Text('Belum diketahui'),
                        ),
                        for (final c in _causes)
                          DropdownMenuItem<String?>(
                            value: '${c['code']}',
                            child: Text('${c['label'] ?? c['code']}'),
                          ),
                      ],
                      onChanged: (v) {
                        setState(() => _cause = v);
                        _scheduleSave();
                      },
                    ),
                  ),
                  if (_causes.isEmpty) ...[
                    const SizedBox(height: 6),
                    Text(
                      'Daftar penyebab resmi belum ditetapkan TL/PLN, jadi '
                      'penyebab cukup ditulis sebagai catatan.',
                      style: AppText.caption,
                    ),
                  ],
                  const SizedBox(height: 12),
                  _text('Catatan penyebab', _causeNote, errorKey: 'cause_note'),
                  _text(
                    'Nomor tiang (bila diketahui)',
                    _noTiang,
                    errorKey: 'no_tiang',
                  ),
                  _text(
                    'Aset / lokasi (bila diketahui)',
                    _asset,
                    errorKey: 'asset_label',
                  ),
                  _text(
                    'Nomor APKT (hanya bila sudah ada)',
                    _apkt,
                    errorKey: 'apkt_number',
                    hint: 'Jangan diisi bila belum ada dari APKT',
                  ),
                  ActualLocationField(
                    controller: _location,
                    title: 'Koordinat kejadian (opsional)',
                    subtitle:
                        'Posisi GPS HP saat ini; hanya bila Anda di lokasi',
                    errorText: _errors['latitude'],
                  ),
                  const SizedBox(height: 12),
                ],
                if (isRecovery) ...[
                  Text(
                    '${report?.code ?? ''} · kejadian '
                    '${report?.occurredAt == null ? '-' : _wibLabel(report!.occurredAt!)}',
                    style: AppText.caption,
                  ),
                  const SizedBox(height: 12),
                  _timeRow(
                    'Waktu pulih *',
                    _recoveredAt,
                    (v) => _recoveredAt = v,
                    error: _errors['recovered_at'],
                  ),
                  const SizedBox(height: 12),
                  _text(
                    'Tindakan pemulihan',
                    _actions,
                    errorKey: 'actions_taken',
                    lines: 2,
                  ),
                ],
                if (isCorrection) ...[
                  _text('Catatan koreksi', _note, lines: 2),
                ],
                PhotoAttachmentField(
                  controller: _photos,
                  group: PhotoGroup.finding,
                  errorText: _errors['photos'],
                ),
                const SizedBox(height: 16),
                FilledButton.icon(
                  onPressed: _submitting ? null : _submit,
                  icon: const Icon(Icons.send_rounded, size: 20),
                  label: Text(
                    _submitting
                        ? 'Menyimpan...'
                        : isCreate
                        ? 'Simpan & kirim laporan'
                        : isRecovery
                        ? 'Simpan & kirim pemulihan'
                        : 'Simpan & kirim koreksi',
                  ),
                ),
                const SizedBox(height: 24),
              ],
            ),
    );
  }
}
