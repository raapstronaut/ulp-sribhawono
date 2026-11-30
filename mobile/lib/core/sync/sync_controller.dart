import 'dart:async';

import 'package:flutter/widgets.dart';

import 'package:mobile/core/sync/outbox_sync_engine.dart';

/// Memicu sinkronisasi outbox saat aplikasi terbuka:
/// - segera setelah SUBMIT ([requestSync]),
/// - saat aplikasi kembali ke depan (resume),
/// - berkala selama aplikasi terbuka ([interval]).
///
/// Saat aplikasi tertutup, pengiriman diserahkan ke WorkManager
/// (`app/background_sync.dart`), best effort sesuai batasan Android.
class SyncController extends ChangeNotifier with WidgetsBindingObserver {
  SyncController({
    required OutboxSyncEngine this.engine,
    this.interval,
    this.onStillPending,
    DateTime Function()? clock,
  }) : _clock = clock ?? DateTime.now;

  /// Tanpa mesin: untuk tes yang tidak menguji sinkronisasi.
  SyncController.disabled()
    : engine = null,
      interval = null,
      onStillPending = null,
      _clock = DateTime.now;

  final OutboxSyncEngine? engine;
  final DateTime Function() _clock;

  /// Jeda percobaan berkala di depan layar; null = tanpa timer.
  final Duration? interval;

  /// Dipanggil bila masih ada kiriman tertunda karena offline/sesi,
  /// mis. untuk menjadwalkan tugas latar sekali jalan.
  final Future<void> Function()? onStillPending;

  Timer? _timer;
  bool _started = false;
  bool _running = false;
  SyncReport? _lastReport;
  DateTime? _lastRunAt;

  bool get running => _running;
  SyncReport? get lastReport => _lastReport;
  DateTime? get lastRunAt => _lastRunAt;

  /// Mulai memantau (setelah login). Aman dipanggil berkali-kali.
  void start() {
    if (_started || engine == null) return;
    _started = true;
    WidgetsBinding.instance.addObserver(this);
    final every = interval;
    if (every != null) {
      _timer = Timer.periodic(every, (_) => requestSync());
    }
    requestSync();
  }

  void stop() {
    if (!_started) return;
    _started = false;
    WidgetsBinding.instance.removeObserver(this);
    _timer?.cancel();
    _timer = null;
  }

  @override
  void didChangeAppLifecycleState(AppLifecycleState state) {
    if (state == AppLifecycleState.resumed) requestSync();
  }

  /// Jalankan satu putaran sekarang (diabaikan bila sedang berjalan).
  Future<SyncReport?> requestSync() async {
    final engine = this.engine;
    if (engine == null || _running) return null;
    _running = true;
    notifyListeners();
    try {
      final report = await engine.runOnce();
      _lastReport = report;
      _lastRunAt = _clock();
      if (report.stop == SyncStop.offline ||
          report.stop == SyncStop.sessionInvalid) {
        await onStillPending?.call();
      }
      return report;
    } on Object {
      // Database/IO gagal: coba lagi di kesempatan berikutnya.
      return null;
    } finally {
      _running = false;
      notifyListeners();
    }
  }

  @override
  void dispose() {
    stop();
    super.dispose();
  }
}
