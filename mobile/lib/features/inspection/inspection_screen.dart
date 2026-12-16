import 'dart:async';

import 'package:flutter/material.dart';

import 'package:mobile/app/app_scope.dart';
import 'package:mobile/app/session_gate.dart';
import 'package:mobile/core/api/api_client.dart';
import 'package:mobile/core/location/location_service.dart';
import 'package:mobile/core/media/photo_attachment_controller.dart';
import 'package:mobile/core/media/photo_compressor.dart';
import 'package:mobile/core/media/photo_group.dart';
import 'package:mobile/core/media/photo_store.dart';
import 'package:mobile/core/storage/local_database.dart';
import 'package:mobile/core/time/wib_format.dart';
import 'package:mobile/features/auth/data/field_auth.dart';
import 'package:mobile/core/features/feature_capabilities.dart';
import 'package:mobile/features/inspection/inspection_api.dart';
import 'package:mobile/features/reports/data/vegetation_report.dart';
import 'package:mobile/features/vegetation/vegetation_observations.dart';
import 'package:mobile/shared/widgets/feature_notice.dart';
import 'package:mobile/features/inspection/data/inspection_draft_store.dart';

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

class _InspectionScreenState extends State<InspectionScreen>
    with WidgetsBindingObserver {
  bool _busy = false;
  bool _draftLoading = true;
  bool _draftBlocked = false;
  bool _retryLocked = false;
  int _reconcileAttempts = 0;
  DateTime? _nextReconcileAt;
  DateTime? _lastAttemptAt;
  bool _needsAdminCheck = false;
  String? _message;
  List<Map<String, dynamic>> _history = [];
  final _section = TextEditingController();
  final _summary = TextEditingController();
  String? _feeder;
  final Set<String> _personnel = {};
  double? _lat, _lon, _accuracy;
  DateTime _visitedAt = DateTime.now();
  String _pendingRequestId = newClientRequestId();
  final List<_InspectionFindingDraft> _findings = [];
  late final InspectionDraftStore _draftStore;
  late final PhotoAttachmentController _photoAttachments;
  Future<void> _saveQueue = Future<void>.value();

  Map<String, dynamic> get _bootstrap => widget.session.bootstrap;
  List<Map<String, dynamic>> get _feeders => _maps(_bootstrap['penyulangs']);
  List<Map<String, dynamic>> get _members => _maps(_bootstrap['personnel']);
  List<Map<String, dynamic>> get _codes =>
      _maps((_bootstrap['reference_codes'] as Map?)?['INSPECTION_FINDING']);
  bool get _canEdit =>
      !_busy && !_retryLocked && !_draftLoading && !_draftBlocked;

  static List<Map<String, dynamic>> _maps(Object? value) => value is List
      ? value.whereType<Map>().map((e) => Map<String, dynamic>.from(e)).toList()
      : [];

  @override
  void initState() {
    super.initState();
    final services = AppScope.of(context);
    final role = widget.session.role ?? FieldRole.inspeksi;
    _draftStore = InspectionDraftStore(
      local: services.local,
      photos: services.photos,
      ownerKey: widget.session.accountKey,
      role: role,
    );
    _photoAttachments = PhotoAttachmentController(
      store: services.photos,
      capture: services.camera,
      ownerKey: widget.session.accountKey,
      draftKey: _draftStore.draftKey,
      maxPhotosPerGroup: 30,
    );
    WidgetsBinding.instance.addObserver(this);
    if (widget.history) {
      _draftLoading = false;
      _loadHistory();
    } else {
      unawaited(_restoreDraft());
    }
  }

  @override
  void didChangeAppLifecycleState(AppLifecycleState state) {
    if (!widget.history &&
        (state == AppLifecycleState.inactive ||
            state == AppLifecycleState.paused ||
            state == AppLifecycleState.detached)) {
      unawaited(_flushDraft());
    }
  }

  @override
  void dispose() {
    WidgetsBinding.instance.removeObserver(this);
    if (!widget.history && !_draftBlocked && !_draftLoading) {
      unawaited(_flushDraft());
    }
    _photoAttachments.dispose();
    _section.dispose();
    _summary.dispose();
    for (final finding in _findings) {
      finding.dispose();
    }
    super.dispose();
  }

  Future<void> _restoreDraft() async {
    try {
      await _photoAttachments.load();
      final draft = await _draftStore.load();
      if (!mounted) return;
      if (draft?.serverAccepted == true) {
        await _draftStore.clearAfterServerAccepted();
        if (!mounted) return;
        setState(() {
          _message = 'Kunjungan sebelumnya sudah diterima server.';
          _draftLoading = false;
        });
        return;
      }
      if (draft != null) {
        final fields = draft.fields;
        _pendingRequestId = draft.clientRequestId;
        _retryLocked = draft.retryLocked;
        _reconcileAttempts = draft.reconcileAttempts;
        _nextReconcileAt = draft.nextReconcileAt;
        _lastAttemptAt = draft.lastAttemptAt;
        _needsAdminCheck = draft.needsAdminCheck;
        _feeder = fields['penyulang_id']?.toString();
        _section.text = fields['section_name']?.toString() ?? '';
        _summary.text = fields['summary']?.toString() ?? '';
        _lat = (fields['latitude'] as num?)?.toDouble();
        _lon = (fields['longitude'] as num?)?.toDouble();
        _accuracy = (fields['gps_accuracy_m'] as num?)?.toDouble();
        _visitedAt =
            DateTime.tryParse(fields['visited_at']?.toString() ?? '')
                ?.toLocal() ??
            DateTime.now();
        _personnel.addAll(
          (fields['personnel_ids'] as List? ?? const []).map(
            (value) => value.toString(),
          ),
        );
        final savedFindings = fields['findings'];
        if (savedFindings is List) {
          final photos = _photoAttachments.of(PhotoGroup.finding);
          final usedPhotoIds = <String>{};
          for (final value in savedFindings.whereType<Map>()) {
            final item = Map<String, dynamic>.from(value);
            var photoId = item['photo_id']?.toString();
            if (photoId == null || !photos.any((p) => p.id == photoId)) {
              photoId = photos
                  .where((p) => !usedPhotoIds.contains(p.id))
                  .firstOrNull
                  ?.id;
            }
            if (photoId != null) usedPhotoIds.add(photoId);
            _findings.add(
              _InspectionFindingDraft(
                id: item['local_id']?.toString() ?? newClientRequestId(),
                code: item['finding_code']?.toString(),
                description: item['description']?.toString() ?? '',
                suggestedTeam: item['suggested_team_type']?.toString(),
                latitude: (item['latitude'] as num?)?.toDouble(),
                longitude: (item['longitude'] as num?)?.toDouble(),
                photoId: photoId,
                vegetation: item['vegetation'] is Map
                    ? Map<String, dynamic>.from(item['vegetation'] as Map)
                    : null,
              ),
            );
          }
        }
        _message = _retryLocked
            ? 'Respons kiriman belum pasti. Kirim ulang dengan data yang sama untuk mencegah duplikasi.'
            : 'Draft kunjungan dipulihkan dari perangkat.';
      }
      setState(() => _draftLoading = false);
      if (draft != null) {
        _scheduleDraftSave();
      }
    } on UnsupportedInspectionDraftException {
      if (!mounted) return;
      setState(() {
        _draftBlocked = true;
        _draftLoading = false;
        _message = 'Draft dibuat oleh versi aplikasi lain. Data dipertahankan dan tidak ditimpa.';
      });
    } on Object catch (error) {
      if (!mounted) return;
      setState(() {
        _draftBlocked = true;
        _draftLoading = false;
        _message = 'Draft tidak dapat dibaca dan tidak ditimpa: $error';
      });
    }
  }

  InspectionVisitDraft _snapshot({
    bool? retryLocked,
    bool serverAccepted = false,
  }) => InspectionVisitDraft(
    clientRequestId: _pendingRequestId,
    retryLocked: retryLocked ?? _retryLocked,
    serverAccepted: serverAccepted,
    reconcileAttempts: _reconcileAttempts,
    nextReconcileAt: _nextReconcileAt,
    lastAttemptAt: _lastAttemptAt,
    needsAdminCheck: _needsAdminCheck,
    fields: {
      'penyulang_id': _feeder,
      'section_name': _section.text,
      'visited_at': _visitedAt.toIso8601String(),
      'summary': _summary.text,
      'latitude': _lat,
      'longitude': _lon,
      'gps_accuracy_m': _accuracy,
      'personnel_ids': _personnel.toList(),
      'findings': [
        for (final finding in _findings)
          {
            'local_id': finding.id,
            'finding_code': finding.code,
            'description': finding.description.text,
            'suggested_team_type': finding.suggestedTeam,
            'latitude': finding.latitude,
            'longitude': finding.longitude,
            'photo_id': finding.photoId,
            // Observasi vegetasi (WP-05); kunci opsional, draf lama tetap sah.
            if (finding.vegetationEnabled) 'vegetation': finding.vegetationJson,
          },
      ],
    },
  );

  void _scheduleDraftSave() {
    if (!_draftLoading && !_draftBlocked && !widget.history) {
      final snapshot = _snapshot();
      _saveQueue = _saveQueue
          .catchError((Object _) {})
          .then((_) => _draftStore.save(snapshot))
          .catchError((Object error) {
            if (mounted) {
              setState(() => _message = 'Draft gagal disimpan: $error');
            }
          });
    }
  }

  Future<void> _flushDraft({bool? retryLocked}) async {
    if (_draftLoading || _draftBlocked || widget.history) return;
    final snapshot = _snapshot(retryLocked: retryLocked);
    await _saveQueue.catchError((Object _) {});
    await _draftStore.save(snapshot);
  }

  void _edit(VoidCallback update) {
    if (_busy || _retryLocked || _draftLoading || _draftBlocked) return;
    setState(() {
      update();
    });
    _scheduleDraftSave();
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
    if (_busy || _retryLocked || _draftBlocked || _draftLoading) return;
    final result = await AppScope.of(context).location.current();
    if (!mounted) return;
    if (result is LocationFound) {
      _edit(() {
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

  Future<void> _reconcilePendingVisit() async {
    if (_busy || !_retryLocked || _draftBlocked || _draftLoading) return;
    if (_needsAdminCheck) {
      setState(
        () => _message = 'Perlu Pemeriksaan Admin. Sampaikan ID kiriman dan waktu percobaan terakhir; tidak ada pengiriman ulang otomatis.',
      );
      return;
    }
    final eligibleAt = _nextReconcileAt;
    if (eligibleAt != null && DateTime.now().isBefore(eligibleAt)) {
      final wait = eligibleAt.difference(DateTime.now()).inSeconds;
      setState(
        () => _message =
            'Pemeriksaan berikutnya tersedia dalam $wait detik. Data dan ID tetap disimpan.',
      );
      return;
    }
    final fieldApi = AppScope.of(context).fieldApi;
    setState(() {
      _busy = true;
      _message = 'Memeriksa status kiriman tanpa mengunggah foto…';
    });
    try {
      _reconcileAttempts++;
      final response = await InspectionApi(
        api: fieldApi,
        token: widget.session.token,
      ).reconcile(_pendingRequestId);
      _nextReconcileAt = DateTime.now().add(
        _reconcileDelay(_reconcileAttempts),
      );
      final data = response.data;
      if (response.statusCode != 200 ||
          !response.hasEnvelope ||
          !response.contentType.toLowerCase().startsWith('application/json') ||
          response.meta['server_time'] == null ||
          data['client_request_id'] != _pendingRequestId ||
          data['submission_status'] != 'DITERIMA' ||
          data['id'] == null ||
          data['code'] == null ||
          data['visited_at'] == null ||
          data['findings'] is! List) {
        throw const ApiFormatException();
      }
      await _draftStore.clearAfterServerAccepted();
      for (final finding in _findings) {
        finding.dispose();
      }
      if (!mounted) return;
      setState(() {
        _findings.clear();
        _feeder = null;
        _section.clear();
        _summary.clear();
        _personnel.clear();
        _lat = null;
        _lon = null;
        _accuracy = null;
        _pendingRequestId = newClientRequestId();
        _retryLocked = false;
        _reconcileAttempts = 0;
        _nextReconcileAt = null;
        _lastAttemptAt = null;
        _needsAdminCheck = false;
        _message =
            'Kunjungan ${data['code']} sudah diterima server (${data['visited_at']}).';
      });
    } on ApiHttpException catch (e) {
      if (e.statusCode == 404) {
        _recordReconciliationFailure();
        await _flushDraft(retryLocked: true);
        if (mounted) {
          setState(
            () => _message = _needsAdminCheck
                ? 'Perlu Pemeriksaan Admin. HTTP 404 bukan bukti kiriman gagal; ID dan waktu kirim terakhir tetap tersedia.'
                : 'Belum ditemukan. HTTP 404 bukan bukti kiriman gagal; periksa lagi sesuai jadwal. ID dan data tetap disimpan.',
          );
        }
      } else if (e.statusCode == 429) {
        _recordReconciliationFailure(
          delay: e.retryAfter ?? const Duration(minutes: 1),
        );
        await _flushDraft(retryLocked: true);
        if (mounted) {
          setState(
            () => _message =
                'Server membatasi pemeriksaan. Coba lagi setelah ${e.retryAfter?.inSeconds ?? 60} detik.',
          );
        }
      } else if (e.statusCode == 403) {
        _needsAdminCheck = true;
        await _flushDraft(retryLocked: true);
        if (mounted) {
          setState(
            () => _message = 'Perlu Pemeriksaan Admin: akses rekonsiliasi ditolak. Draft tetap tersimpan.',
          );
        }
      } else {
        if (!mounted) return;
        final handled = await _endIfSessionInvalid(e);
        if (!handled) {
          _recordReconciliationFailure();
          await _flushDraft(retryLocked: true);
          if (mounted) {
            setState(
              () => _message =
                  'Status kiriman belum dapat dipastikan: ${e.message}',
            );
          }
        }
      }
    } on ApiException catch (e) {
      _recordReconciliationFailure();
      await _flushDraft(retryLocked: true);
      if (mounted) {
        setState(
          () => _message =
              'Status kiriman belum dapat dipastikan: ${e.message}. Data dan ID tetap disimpan.',
        );
      }
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  void _recordReconciliationFailure({Duration? delay}) {
    _needsAdminCheck = _reconcileAttempts >= 6;
    _nextReconcileAt = _needsAdminCheck
        ? null
        : DateTime.now().add(delay ?? _reconcileDelay(_reconcileAttempts));
  }

  Duration _reconcileDelay(int attempt) => switch (attempt) {
    <= 0 => Duration.zero,
    1 => const Duration(seconds: 5),
    2 => const Duration(seconds: 15),
    3 => const Duration(seconds: 45),
    4 => const Duration(minutes: 2),
    _ => const Duration(minutes: 5),
  };

  Future<void> _submit() async {
    if (_busy || _draftLoading || _draftBlocked) return;
    final fieldApi = AppScope.of(context).fieldApi;
    if (_retryLocked) {
      for (final finding in _findings) {
        final photo = _photoFor(finding);
        if (photo == null || !await photo.file.exists()) {
          await _reconcilePendingVisit();
          return;
        }
      }
    }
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
          _photoFor(f) == null ||
          f.latitude == null ||
          f.longitude == null,
    )) {
      setState(
        () => _message = 'Setiap temuan memerlukan jenis, uraian minimal 5 karakter, GPS, dan foto.',
      );
      return;
    }
    if (!_retryLocked &&
        _vegetationReason != null &&
        _findings.any((f) => f.vegetationEnabled)) {
      // Isian vegetasi di draf tidak dibuang dan tidak dikirim diam-diam.
      setState(
        () => _message =
            'Draf memuat observasi vegetasi, tetapi server belum '
            'mendukungnya. $_vegetationReason Data draf tetap tersimpan.',
      );
      return;
    }
    for (final (i, finding) in _findings.indexed) {
      final errors = finding.vegetationErrors();
      if (errors.isNotEmpty) {
        setState(
          () => _message =
              'Observasi vegetasi temuan ${i + 1}: ${errors.values.first}',
        );
        return;
      }
    }
    for (final finding in _findings) {
      final photo = _photoFor(finding);
      if (photo == null || !await photo.file.exists()) {
        setState(
          () => _message =
              'Foto temuan tidak tersedia. Ambil ulang foto sebelum mengirim.',
        );
        return;
      }
    }
    final totalPhotoBytes = _findings.fold<int>(
      0,
      (sum, finding) => sum + (_photoFor(finding)?.sizeBytes ?? 0),
    );
    if (totalPhotoBytes > PhotoLimits.maxBytesPerRequest) {
      setState(
        () => _message = 'Ukuran total foto melebihi batas aman 6 MB per kiriman. Kurangi jumlah foto sebelum mengirim.',
      );
      return;
    }
    var requestStarted = false;
    var serverAccepted = false;
    final retryingFrozenRequest = _retryLocked;
    setState(() {
      _busy = true;
      _retryLocked = true;
      _message = null;
    });
    try {
      // Persist the exact payload and stable id before making the request.
      await _flushDraft(retryLocked: true);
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
        final photo = _photoFor(f)!;
        fields['findings[$i][finding_code]'] = f.code;
        fields['findings[$i][description]'] = f.description.text.trim();
        fields['findings[$i][latitude]'] = f.latitude;
        fields['findings[$i][longitude]'] = f.longitude;
        fields['findings[$i][suggested_team_type]'] = f.suggestedTeam;
        if (f.vegetationEnabled) {
          for (final entry in f.vegetationPayload().entries) {
            fields['findings[$i][${entry.key}]'] = entry.value;
          }
        }
        files.add(
          ApiUploadFile.path(
            'findings[$i][photos][0]',
            photo.path,
            filename: photo.path.split(RegExp(r'[\\/]')).last,
          ),
        );
      }
      requestStarted = true;
      _lastAttemptAt = DateTime.now().toUtc();
      await InspectionApi(
        api: fieldApi,
        token: widget.session.token,
      ).submit(fields: fields, files: files);
      serverAccepted = true;
      if (!mounted) return;
      await _draftStore.save(
        _snapshot(retryLocked: true, serverAccepted: true),
      );
      await _draftStore.clearAfterServerAccepted();
      setState(
        () => _message =
            'Kunjungan berhasil dikirim. Temuan menunggu validasi Admin.',
      );
      _section.clear();
      _summary.clear();
      _pendingRequestId = newClientRequestId();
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
        _retryLocked = false;
      });
    } on ApiHttpException catch (e) {
      if (!mounted) return;
      final ambiguous =
          e.kind == ApiErrorKind.server ||
          e.kind == ApiErrorKind.tooManyRequests;
      final tooLarge = e.kind == ApiErrorKind.payloadTooLarge;
      final retainRequestId = ambiguous || retryingFrozenRequest || tooLarge;
      setState(() {
        _retryLocked = retryingFrozenRequest || ambiguous;
        if (!retainRequestId) _pendingRequestId = newClientRequestId();
        _message = tooLarge && !retryingFrozenRequest
            ? 'Ukuran unggahan melebihi batas. Kurangi/perbaiki foto lalu kirim ulang dengan ID yang sama.'
            : retainRequestId
            ? '${e.message} Data dan ID kiriman dipertahankan; kirim ulang hanya dengan request yang sama.'
            : e.firstError;
      });
      await _flushDraft(retryLocked: retainRequestId);
      if (e.kind == ApiErrorKind.unauthorized ||
          e.kind == ApiErrorKind.accountDisabled) {
        if (!mounted) return;
        await _endIfSessionInvalid(e);
      }
    } on ApiException catch (e) {
      if (mounted) {
        final retainRequestId =
            requestStarted &&
            (retryingFrozenRequest ||
                e is ApiTimeoutException ||
                e is ApiConnectionException ||
                e is ApiFormatException);
        setState(() {
          _retryLocked = retainRequestId;
          _message = _retryLocked
              ? '${e.message} Data dan ID kiriman dipertahankan; kirim ulang hanya dengan request yang sama.'
              : e.message;
        });
        if (!retainRequestId && !retryingFrozenRequest) {
          _pendingRequestId = newClientRequestId();
        }
        await _flushDraft(retryLocked: retainRequestId);
      }
    } on Object catch (error) {
      if (mounted) {
        setState(() {
          // A local error after the request may have reached the server is
          // treated as ambiguous; only retry the same frozen request.
          _retryLocked =
              serverAccepted || requestStarted || retryingFrozenRequest;
          _message = serverAccepted
              ? 'Server telah menerima kunjungan; data lokal akan dibersihkan saat aplikasi dibuka kembali.'
              : requestStarted
              ? 'Hasil kiriman belum dapat dipastikan. Data dipertahankan; kirim ulang dengan ID yang sama. ($error)'
              : 'Draft gagal disimpan. Kunjungan belum dikirim. ($error)';
        });
        if (requestStarted && !serverAccepted) {
          await _flushDraft(retryLocked: true);
        }
      }
    } finally {
      if (mounted) {
        setState(() {
          _busy = false;
        });
      }
    }
  }

  Future<void> _addFinding() async {
    if (_busy || _retryLocked || _draftBlocked || _draftLoading) return;
    if (_codes.isEmpty) {
      setState(() => _message = 'Kode jenis temuan belum diatur Admin.');
      return;
    }
    final finding = _InspectionFindingDraft(id: newClientRequestId());
    _edit(() => _findings.add(finding));
    try {
      await _flushDraft();
    } on Object {
      if (mounted) {
        setState(
          () => _message = 'Draft belum tersimpan; kamera tidak dibuka.',
        );
      }
      return;
    }
    await _captureFindingPhoto(finding);
  }

  StoredPhoto? _photoFor(_InspectionFindingDraft finding) {
    final photoId = finding.photoId;
    if (photoId == null) return null;
    return _photoAttachments.photos.where((p) => p.id == photoId).firstOrNull;
  }

  Future<void> _captureFindingPhoto(_InspectionFindingDraft finding) async {
    if (_busy || _retryLocked || !_findings.contains(finding)) return;
    final previous = _photoFor(finding);
    final oldIds = _photoAttachments.photos.map((p) => p.id).toSet();
    try {
      await _photoAttachments.take(PhotoGroup.finding, replace: previous);
    } on Object catch (error) {
      if (mounted) setState(() => _message = 'Foto gagal disimpan: $error');
      return;
    }
    if (!mounted) return;
    final next = _photoAttachments
        .of(PhotoGroup.finding)
        .where((photo) => !oldIds.contains(photo.id))
        .firstOrNull;
    setState(() {
      if (next != null) finding.photoId = next.id;
      _message = _photoAttachments.message;
    });
    _scheduleDraftSave();
  }

  Future<void> _removeFinding(_InspectionFindingDraft finding) async {
    if (_busy || _retryLocked || !_findings.contains(finding)) return;
    final photo = _photoFor(finding);
    if (photo != null) await _photoAttachments.remove(photo);
    if (!mounted) return;
    _edit(() {
      _findings.remove(finding);
      finding.dispose();
    });
  }

  Future<void> _captureFindingLocation(_InspectionFindingDraft finding) async {
    if (_busy || _retryLocked || !_findings.contains(finding)) return;
    final result = await AppScope.of(context).location.current();
    if (!mounted || !_findings.contains(finding)) return;
    if (result is LocationFound) {
      _edit(() {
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
          isExpanded: true,
          initialValue: _feeder,
          decoration: const InputDecoration(labelText: 'Penyulang'),
          items: [
            for (final f in _feeders)
              DropdownMenuItem(
                value: '${f['id']}',
                child: Text('${f['name'] ?? f['code'] ?? f['id']}'),
              ),
          ],
          onChanged: _canEdit ? (v) => _edit(() => _feeder = v) : null,
        ),
        TextField(
          controller: _section,
          enabled: _canEdit,
          onChanged: (_) => _edit(() {}),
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
                onSelected: _canEdit
                    ? (yes) => _edit(
                        () => yes
                            ? _personnel.add('${p['id']}')
                            : _personnel.remove('${p['id']}'),
                      )
                    : null,
              ),
          ],
        ),
        OutlinedButton.icon(
          onPressed: _canEdit ? _captureLocation : null,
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
          enabled: _canEdit,
          onChanged: (_) => _edit(() {}),
          maxLines: 3,
          decoration: const InputDecoration(
            labelText: 'Catatan / area yang diperiksa',
          ),
        ),
        const SizedBox(height: 12),
        for (var i = 0; i < _findings.length; i++) _findingCard(i),
        OutlinedButton.icon(
          onPressed: _canEdit ? _addFinding : null,
          icon: const Icon(Icons.add_a_photo),
          label: const Text('Tambah temuan (ambil foto)'),
        ),
        if (_codes.isEmpty)
          const Text(
            'Kode jenis temuan belum diatur Admin. Kunjungan tanpa temuan tetap dapat dicatat.',
          ),
        const SizedBox(height: 12),
        FilledButton.icon(
          onPressed: _busy || _draftLoading || _draftBlocked ? null : _submit,
          icon: const Icon(Icons.cloud_upload),
          label: Text(
            _busy
                ? 'Mengirim…'
                : _retryLocked
                ? 'Kirim ulang request yang sama'
                : 'Kirim kunjungan',
          ),
        ),
        if (_retryLocked)
          TextButton.icon(
            onPressed: _busy || _draftLoading ? null : _reconcilePendingVisit,
            icon: const Icon(Icons.fact_check_outlined),
            label: const Text('Periksa status kiriman tanpa unggah foto'),
          ),
        if (_retryLocked) ...[
          SelectableText('client_request_id: $_pendingRequestId'),
          if (_lastAttemptAt != null)
            Text('Percobaan kirim terakhir: ${_lastAttemptAt!.toLocal()}'),
          if (_needsAdminCheck)
            const Text(
              'Perlu Pemeriksaan Admin. Jangan membuat kiriman baru sebelum transaksi lama ditelusuri.',
            ),
        ],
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
                  onPressed: _canEdit ? () => _removeFinding(f) : null,
                  icon: const Icon(Icons.delete_outline),
                ),
              ],
            ),
            DropdownButtonFormField<String>(
              isExpanded: true,
              initialValue: f.code,
              decoration: const InputDecoration(labelText: 'Jenis temuan'),
              items: [
                for (final c in _codes)
                  DropdownMenuItem(
                    value: '${c['code']}',
                    child: Text('${c['label'] ?? c['name'] ?? c['code']}'),
                  ),
              ],
              onChanged: _canEdit ? (v) => _edit(() => f.code = v) : null,
            ),
            TextField(
              controller: f.description,
              enabled: _canEdit,
              onChanged: (_) => _edit(() {}),
              maxLines: 2,
              decoration: const InputDecoration(labelText: 'Deskripsi'),
            ),
            DropdownButtonFormField<String>(
              isExpanded: true,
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
              onChanged: _canEdit
                  ? (v) => _edit(() => f.suggestedTeam = v)
                  : null,
            ),
            OutlinedButton.icon(
              onPressed: _canEdit ? () => _captureFindingPhoto(f) : null,
              icon: const Icon(Icons.photo_camera_outlined),
              label: Text(
                _photoFor(f) == null ? 'Ambil foto temuan' : 'Ambil ulang foto',
              ),
            ),
            Text(
              _photoFor(f) == null
                  ? 'Foto belum ada'
                  : 'Foto tersimpan di perangkat',
            ),
            OutlinedButton.icon(
              onPressed: _canEdit ? () => _captureFindingLocation(f) : null,
              icon: const Icon(Icons.my_location),
              label: Text(
                f.latitude == null || f.longitude == null
                    ? 'Ambil GPS temuan'
                    : 'GPS temuan: ${f.latitude!.toStringAsFixed(5)}, ${f.longitude!.toStringAsFixed(5)}',
              ),
            ),
            ..._vegetationBlock(index, f),
          ],
        ),
      ),
    );
  }

  /// Alasan observasi vegetasi belum tersedia (bootstrap `features`).
  String? get _vegetationReason =>
      widget.session.features.reasonFor(Feature.vegetationObservation);

  /// Observasi vegetasi per temuan (WP-05 §2). Opsional; bila dicatat, ID
  /// POHON, kondisi, jarak, dan satuan wajib. Aplikasi hanya mencatat kondisi
  /// aktual, tanpa menilai jarak aman atau risiko.
  List<Widget> _vegetationBlock(int index, _InspectionFindingDraft f) {
    final reason = _vegetationReason;
    if (reason != null) {
      // Draf yang sudah memuat vegetasi tidak dihapus, tetapi tidak dikirim
      // selama server menyatakan fitur belum tersedia.
      return [
        const SizedBox(height: 8),
        FeatureNotice(reason, title: 'Observasi vegetasi belum tersedia'),
      ];
    }
    return [
      SwitchListTile(
        key: ValueKey('veg_toggle_$index'),
        contentPadding: EdgeInsets.zero,
        title: const Text('Catat observasi vegetasi'),
        subtitle: const Text(
          'Kondisi aktual pohon dan jarak ke jaringan. Opsional.',
        ),
        value: f.vegetationEnabled,
        onChanged: _canEdit
            ? (v) => _edit(() => f.vegetationEnabled = v)
            : null,
      ),
      if (f.vegetationEnabled) ...[
        TextField(
          key: ValueKey('veg_id_$index'),
          controller: f.vegId,
          enabled: _canEdit,
          onChanged: (_) => _edit(() {}),
          decoration: const InputDecoration(labelText: 'ID POHON (wajib)'),
        ),
        TextField(
          key: ValueKey('veg_condition_$index'),
          controller: f.vegCondition,
          enabled: _canEdit,
          onChanged: (_) => _edit(() {}),
          maxLines: 2,
          decoration: const InputDecoration(labelText: 'Kondisi pohon'),
        ),
        Row(
          children: [
            Expanded(
              child: TextField(
                key: ValueKey('veg_distance_$index'),
                controller: f.vegDistance,
                enabled: _canEdit,
                onChanged: (_) => _edit(() {}),
                keyboardType: const TextInputType.numberWithOptions(
                  decimal: true,
                ),
                decoration: const InputDecoration(
                  labelText: 'Jarak hasil ukur',
                  hintText: 'mis. 2,5',
                ),
              ),
            ),
            const SizedBox(width: 12),
            SegmentedButton<String>(
              key: ValueKey('veg_unit_$index'),
              emptySelectionAllowed: true,
              segments: const [
                ButtonSegment(value: 'M', label: Text('M')),
                ButtonSegment(value: 'CM', label: Text('CM')),
              ],
              selected: {?f.vegUnit},
              onSelectionChanged: _canEdit
                  ? (v) => _edit(() => f.vegUnit = v.isEmpty ? null : v.first)
                  : null,
            ),
          ],
        ),
        Align(
          alignment: Alignment.centerLeft,
          child: TextButton.icon(
            key: ValueKey('veg_history_$index'),
            onPressed: () => Navigator.of(context).push<void>(
              MaterialPageRoute(
                builder: (_) => VegetationObservationsScreen(
                  session: widget.session,
                  initialIdPohon: f.vegId.text.trim(),
                ),
              ),
            ),
            icon: const Icon(Icons.history_rounded, size: 18),
            label: const Text('Lihat riwayat pohon ini'),
          ),
        ),
      ],
    ];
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
                      '${_visitedLabel(item['visited_at'])}\n'
                      '${item['finding_count'] ?? 0} temuan · status validasi '
                      'TL tidak tersedia di daftar ini',
                    ),
                    isThreeLine: true,
                  ),
              ],
            ),
          ),
  );

  /// Waktu kunjungan dari server (UTC) ditampilkan dalam WIB.
  static String _visitedLabel(Object? value) {
    final wib = parseApiTime(value?.toString());
    return wib == null ? '${value ?? ''}' : '${formatWibDateTime(wib)} WIB';
  }

  Widget _notice(String text) => Padding(
    padding: const EdgeInsets.only(bottom: 12),
    child: Text(
      text,
      style: TextStyle(color: Theme.of(context).colorScheme.primary),
    ),
  );
}

class _InspectionFindingDraft {
  _InspectionFindingDraft({
    required this.id,
    this.code,
    String description = '',
    this.suggestedTeam,
    this.latitude,
    this.longitude,
    this.photoId,
    Map<String, dynamic>? vegetation,
  }) : description = TextEditingController(text: description),
       vegId = TextEditingController(
         text: vegetation?['id_pohon']?.toString() ?? '',
       ),
       vegCondition = TextEditingController(
         text: vegetation?['condition_note']?.toString() ?? '',
       ),
       vegDistance = TextEditingController(
         text: vegetation?['distance_value']?.toString() ?? '',
       ),
       vegUnit = vegetation?['distance_unit']?.toString(),
       vegetationEnabled = vegetation != null;

  /// Observasi vegetasi per temuan (WP-05 §2).
  bool vegetationEnabled;
  final TextEditingController vegId;
  final TextEditingController vegCondition;
  final TextEditingController vegDistance;
  String? vegUnit;

  Map<String, dynamic> get vegetationJson => {
    'id_pohon': vegId.text,
    'condition_note': vegCondition.text,
    'distance_value': vegDistance.text,
    'distance_unit': ?vegUnit,
  };

  VegetationReport get _vegetationReport => VegetationReport(
    conditionNote: vegCondition.text,
    distanceValue: vegDistance.text,
    distanceUnit: vegUnit,
    idPohon: vegId.text,
    idPohonRequired: true,
  );

  /// Galat observasi vegetasi; kosong bila tidak dicatat atau sah.
  Map<String, String> vegetationErrors() =>
      vegetationEnabled ? _vegetationReport.validate() : const {};

  /// Field `vegetation_*` untuk `findings[N]` (tanpa `vegetation_contract`).
  Map<String, dynamic> vegetationPayload() {
    final payload = _vegetationReport.toPayload()
      ..remove('vegetation_contract');
    return payload;
  }

  final String id;
  final TextEditingController description;
  String? code;
  String? suggestedTeam;
  double? latitude;
  double? longitude;
  String? photoId;
  void dispose() {
    description.dispose();
    vegId.dispose();
    vegCondition.dispose();
    vegDistance.dispose();
  }
}
