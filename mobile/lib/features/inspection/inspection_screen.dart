import 'dart:math';

import 'package:flutter/material.dart';

import 'package:mobile/app/app_scope.dart';
import 'package:mobile/app/session_gate.dart';
import 'package:mobile/core/api/api_client.dart';
import 'package:mobile/core/location/location_service.dart';
import 'package:mobile/core/media/photo_capture.dart';
import 'package:mobile/features/auth/data/field_auth.dart';
import 'package:mobile/features/inspection/inspection_api.dart';

/// Pencatatan kunjungan inspeksi dan histori dari API mobile.
class InspectionScreen extends StatefulWidget {
  const InspectionScreen({
    super.key,
    required this.session,
    this.history = false,
  });

  final FieldSession session;
  final bool history;

  @override
  State<InspectionScreen> createState() => _InspectionScreenState();
}

class _InspectionScreenState extends State<InspectionScreen> {
  bool _busy = false;
  String? _message;
  List<Map<String, dynamic>> _history = [];
  final _section = TextEditingController();
  final _summary = TextEditingController();
  String? _feeder;
  final Set<String> _personnel = {};
  double? _lat, _lon, _accuracy;
  DateTime _visitedAt = DateTime.now();
  late String _pendingRequestId = _requestId();
  final List<_InspectionFindingDraft> _findings = [];

  Map<String, dynamic> get _bootstrap => widget.session.bootstrap;
  List<Map<String, dynamic>> get _feeders => _maps(_bootstrap['penyulangs']);
  List<Map<String, dynamic>> get _members => _maps(_bootstrap['personnel']);
  List<Map<String, dynamic>> get _codes =>
      _maps((_bootstrap['reference_codes'] as Map?)?['INSPECTION_FINDING']);

  static List<Map<String, dynamic>> _maps(Object? value) => value is List
      ? value.whereType<Map>().map((e) => Map<String, dynamic>.from(e)).toList()
      : [];

  @override
  void initState() {
    super.initState();
    if (widget.history) {
      _loadHistory();
    }
  }

  @override
  void dispose() {
    _section.dispose();
    _summary.dispose();
    for (final finding in _findings) {
      finding.dispose();
    }
    super.dispose();
  }

  Future<void> _loadHistory() async {
    setState(() {
      _busy = true;
      _message = null;
    });
    try {
      final result = await InspectionApi(
        api: AppScope.of(context).fieldApi,
        token: widget.session.token,
      ).history();
      if (!mounted) return;
      setState(
        () => _history = result.data
            .whereType<Map>()
            .map((e) => Map<String, dynamic>.from(e))
            .toList(),
      );
    } on ApiHttpException catch (e) {
      if (!await _endIfSessionInvalid(e) && mounted) {
        setState(() => _message = e.message);
      }
    } on ApiException catch (e) {
      if (mounted) setState(() => _message = e.message);
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  Future<void> _captureLocation() async {
    final result = await AppScope.of(context).location.current();
    if (!mounted) return;
    if (result is LocationFound) {
      setState(() {
        _lat = result.location.point.latitude;
        _lon = result.location.point.longitude;
        _accuracy = result.location.accuracyM;
        _visitedAt = result.location.capturedAt.toLocal();
      });
    } else if (result is LocationFailure) {
      setState(() => _message = result.message);
    }
  }

  Future<bool> _endIfSessionInvalid(ApiHttpException error) async {
    if (error.kind != ApiErrorKind.unauthorized &&
        error.kind != ApiErrorKind.accountDisabled) {
      return false;
    }
    await endSessionAndShowLogin(context, error.message);
    return true;
  }

  String _requestId() {
    final random = Random.secure();
    final bytes = List<int>.generate(16, (_) => random.nextInt(256));
    bytes[6] = (bytes[6] & 0x0f) | 0x40;
    bytes[8] = (bytes[8] & 0x3f) | 0x80;
    final hex = bytes.map((v) => v.toRadixString(16).padLeft(2, '0')).join();
    return '${hex.substring(0, 8)}-${hex.substring(8, 12)}-${hex.substring(12, 16)}-${hex.substring(16, 20)}-${hex.substring(20)}';
  }

  Future<void> _submit() async {
    if (_feeder == null || _personnel.isEmpty || _lat == null || _lon == null) {
      setState(
        () => _message = 'Pilih penyulang, petugas, dan ambil GPS kunjungan.',
      );
      return;
    }
    if (_findings.isNotEmpty && _codes.isEmpty) {
      setState(() => _message = 'Kode jenis temuan belum diatur Admin.');
      return;
    }
    if (_findings.any(
      (f) =>
          f.code == null ||
          f.description.text.trim().length < 5 ||
          f.photo == null ||
          f.latitude == null ||
          f.longitude == null,
    )) {
      setState(
        () => _message = 'Setiap temuan memerlukan jenis, uraian minimal 5 karakter, GPS, dan foto.',
      );
      return;
    }
    setState(() {
      _busy = true;
      _message = null;
    });
    try {
      final fields = <String, Object?>{
        'client_request_id': _pendingRequestId,
        'penyulang_id': _feeder,
        'section_name': _section.text.trim(),
        // ISO-8601 with timezone offset (UTC/Z) is required by the API.
        'visited_at': _visitedAt.toUtc().toIso8601String(),
        'summary': _summary.text.trim(),
        'latitude': _lat,
        'longitude': _lon,
        'gps_accuracy_m': _accuracy,
        'personnel_ids': _personnel.toList(),
      };
      final files = <ApiUploadFile>[];
      for (var i = 0; i < _findings.length; i++) {
        final f = _findings[i];
        fields['findings[$i][finding_code]'] = f.code;
        fields['findings[$i][description]'] = f.description.text.trim();
        fields['findings[$i][latitude]'] = f.latitude;
        fields['findings[$i][longitude]'] = f.longitude;
        fields['findings[$i][suggested_team_type]'] = f.suggestedTeam;
        files.add(
          ApiUploadFile.bytes(
            'findings[$i][photos][0]',
            f.photo!,
            filename: 'inspeksi_$i.jpg',
          ),
        );
      }
      await InspectionApi(
        api: AppScope.of(context).fieldApi,
        token: widget.session.token,
      ).submit(fields: fields, files: files);
      if (!mounted) return;
      setState(
        () => _message =
            'Kunjungan berhasil dikirim. Temuan menunggu validasi Admin.',
      );
      _section.clear();
      _summary.clear();
      _pendingRequestId = _requestId();
      for (final f in _findings) {
        f.dispose();
      }
      setState(() {
        _findings.clear();
        _lat = null;
        _lon = null;
        _accuracy = null;
        _feeder = null;
        _personnel.clear();
      });
    } on ApiHttpException catch (e) {
      if (!await _endIfSessionInvalid(e) && mounted) {
        setState(() => _message = e.firstError);
      }
    } on ApiException catch (e) {
      if (mounted) {
        setState(
          () => _message =
              '${e.message} Pengiriman ulang harus memakai request yang sama.',
        );
      }
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  Future<void> _addFinding() async {
    if (_codes.isEmpty) {
      setState(() => _message = 'Kode jenis temuan belum diatur Admin.');
      return;
    }
    final result = await AppScope.of(context).camera.take();
    if (!mounted) return;
    if (result is Captured) {
      setState(
        () => _findings.add(_InspectionFindingDraft(photo: result.bytes)),
      );
    }
    if (result is CaptureFailed) setState(() => _message = result.message);
  }

  Future<void> _captureFindingLocation(_InspectionFindingDraft finding) async {
    final result = await AppScope.of(context).location.current();
    if (!mounted || !_findings.contains(finding)) return;
    if (result is LocationFound) {
      setState(() {
        finding.latitude = result.location.point.latitude;
        finding.longitude = result.location.point.longitude;
      });
    } else if (result is LocationFailure) {
      setState(() => _message = result.message);
    }
  }

  @override
  Widget build(BuildContext context) =>
      widget.history ? _buildHistory() : _buildForm();

  Widget _buildForm() => Scaffold(
    appBar: AppBar(title: const Text('Kunjungan inspeksi')),
    body: ListView(
      padding: const EdgeInsets.all(16),
      children: [
        if (_message != null) _notice(_message!),
        DropdownButtonFormField<String>(
          initialValue: _feeder,
          decoration: const InputDecoration(labelText: 'Penyulang'),
          items: [
            for (final f in _feeders)
              DropdownMenuItem(
                value: '${f['id']}',
                child: Text('${f['name'] ?? f['code'] ?? f['id']}'),
              ),
          ],
          onChanged: (v) => setState(() => _feeder = v),
        ),
        TextField(
          controller: _section,
          decoration: const InputDecoration(labelText: 'Section'),
        ),
        const SizedBox(height: 12),
        Wrap(
          spacing: 8,
          children: [
            for (final p in _members)
              FilterChip(
                label: Text('${p['name'] ?? p['full_name'] ?? 'Petugas'}'),
                selected: _personnel.contains('${p['id']}'),
                onSelected: (yes) => setState(
                  () => yes
                      ? _personnel.add('${p['id']}')
                      : _personnel.remove('${p['id']}'),
                ),
              ),
          ],
        ),
        OutlinedButton.icon(
          onPressed: _busy ? null : _captureLocation,
          icon: const Icon(Icons.my_location),
          label: Text(
            _lat == null
                ? 'Ambil GPS kunjungan'
                : 'GPS: ${_lat!.toStringAsFixed(5)}, ${_lon!.toStringAsFixed(5)}',
          ),
        ),
        Text('Waktu: ${_visitedAt.toLocal()}'),
        TextField(
          controller: _summary,
          maxLines: 3,
          decoration: const InputDecoration(
            labelText: 'Catatan / area yang diperiksa',
          ),
        ),
        const SizedBox(height: 12),
        for (var i = 0; i < _findings.length; i++) _findingCard(i),
        OutlinedButton.icon(
          onPressed: _busy ? null : _addFinding,
          icon: const Icon(Icons.add_a_photo),
          label: const Text('Tambah temuan (ambil foto)'),
        ),
        if (_codes.isEmpty)
          const Text(
            'Kode jenis temuan belum diatur Admin. Kunjungan tanpa temuan tetap dapat dicatat.',
          ),
        const SizedBox(height: 12),
        FilledButton.icon(
          onPressed: _busy ? null : _submit,
          icon: const Icon(Icons.cloud_upload),
          label: Text(_busy ? 'Mengirim…' : 'Kirim kunjungan'),
        ),
      ],
    ),
  );

  Widget _findingCard(int index) {
    final f = _findings[index];
    return Card(
      child: Padding(
        padding: const EdgeInsets.all(12),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Row(
              children: [
                Text(
                  'Temuan ${index + 1}',
                  style: Theme.of(context).textTheme.titleMedium,
                ),
                const Spacer(),
                IconButton(
                  onPressed: () =>
                      setState(() => _findings.removeAt(index).dispose()),
                  icon: const Icon(Icons.delete_outline),
                ),
              ],
            ),
            DropdownButtonFormField<String>(
              initialValue: f.code,
              decoration: const InputDecoration(labelText: 'Jenis temuan'),
              items: [
                for (final c in _codes)
                  DropdownMenuItem(
                    value: '${c['code']}',
                    child: Text('${c['label'] ?? c['name'] ?? c['code']}'),
                  ),
              ],
              onChanged: (v) => setState(() => f.code = v),
            ),
            TextField(
              controller: f.description,
              maxLines: 2,
              decoration: const InputDecoration(labelText: 'Deskripsi'),
            ),
            DropdownButtonFormField<String>(
              initialValue: f.suggestedTeam,
              decoration: const InputDecoration(
                labelText: 'Rekomendasi tim tindak lanjut (opsional)',
              ),
              items: const [
                DropdownMenuItem(value: null, child: Text('Belum ditentukan')),
                DropdownMenuItem(value: 'POSKO', child: Text('POSKO')),
                DropdownMenuItem(value: 'HARSUS', child: Text('HARSUS')),
                DropdownMenuItem(value: 'ROW', child: Text('ROW')),
              ],
              onChanged: (v) => setState(() => f.suggestedTeam = v),
            ),
            OutlinedButton.icon(
              onPressed: _busy ? null : () => _captureFindingLocation(f),
              icon: const Icon(Icons.my_location),
              label: Text(
                f.latitude == null || f.longitude == null
                    ? 'Ambil GPS temuan'
                    : 'GPS temuan: ${f.latitude!.toStringAsFixed(5)}, ${f.longitude!.toStringAsFixed(5)}',
              ),
            ),
            Text(f.photo == null ? 'Foto belum ada' : 'Foto bukti terlampir'),
          ],
        ),
      ),
    );
  }

  Widget _buildHistory() => Scaffold(
    appBar: AppBar(
      title: const Text('Histori inspeksi'),
      actions: [
        IconButton(
          onPressed: _busy ? null : _loadHistory,
          icon: const Icon(Icons.refresh),
        ),
      ],
    ),
    body: _busy && _history.isEmpty
        ? const Center(child: CircularProgressIndicator())
        : _history.isEmpty
        ? Center(child: Text(_message ?? 'Belum ada kunjungan inspeksi.'))
        : RefreshIndicator(
            onRefresh: _loadHistory,
            child: ListView(
              children: [
                if (_message != null) _notice(_message!),
                for (final item in _history)
                  ListTile(
                    leading: Icon(
                      item['has_finding'] == true
                          ? Icons.warning_amber
                          : Icons.fact_check_outlined,
                    ),
                    title: Text('${item['code'] ?? 'Kunjungan inspeksi'}'),
                    subtitle: Text(
                      '${item['visited_at'] ?? ''}\n${item['finding_count'] ?? 0} temuan',
                    ),
                    isThreeLine: true,
                  ),
              ],
            ),
          ),
  );

  Widget _notice(String text) => Padding(
    padding: const EdgeInsets.only(bottom: 12),
    child: Text(
      text,
      style: TextStyle(color: Theme.of(context).colorScheme.primary),
    ),
  );
}

class _InspectionFindingDraft {
  _InspectionFindingDraft({this.photo});
  final TextEditingController description = TextEditingController();
  String? code;
  String? suggestedTeam;
  double? latitude;
  double? longitude;
  final List<int>? photo;
  void dispose() => description.dispose();
}
