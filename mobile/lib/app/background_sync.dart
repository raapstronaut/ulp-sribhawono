import 'package:flutter/widgets.dart';
import 'package:workmanager/workmanager.dart';

import 'package:mobile/core/api/api_client.dart';
import 'package:mobile/core/storage/local_database.dart';
import 'package:mobile/core/storage/session_store.dart';
import 'package:mobile/core/sync/outbox_sync_engine.dart';
import 'package:mobile/features/auth/data/field_auth.dart';

/// Sinkronisasi latar lewat Android WorkManager (spec §5).
///
/// **Best effort:** Android (Doze, penghemat baterai, force-stop) yang
/// menentukan kapan tugas berjalan. Tidak ada jaminan terkirim tepat saat
/// sinyal kembali bila aplikasi ditutup.
const backgroundSyncPeriodic = 'ulp-outbox-sync-periodic';
const backgroundSyncOnce = 'ulp-outbox-sync-once';

/// Akun yang login dari sesi terenkripsi (token tidak pernah di SQLite).
Future<SyncCredentials?> credentialsFrom(SessionStore sessions) async {
  final session = FieldSession.fromJson(await sessions.read());
  if (session == null || session.role == null) return null;
  return SyncCredentials(ownerKey: session.accountKey, token: session.token);
}

@pragma('vm:entry-point')
void backgroundSyncDispatcher() {
  Workmanager().executeTask((task, inputData) async {
    WidgetsFlutterBinding.ensureInitialized();
    final local = LocalDatabase();
    try {
      final sessions = SecureSessionStore();
      await OutboxSyncEngine(
        local: local,
        api: ApiClient(),
        credentials: () => credentialsFrom(sessions),
      ).runOnce();
    } on Object {
      // Gagal di latar tidak boleh menghapus apa pun; coba lagi nanti.
    } finally {
      await local.close();
    }
    return true;
  });
}

final _networkConstraint = Constraints(networkType: NetworkType.connected);

/// Daftarkan tugas berkala (±15 menit, butuh jaringan) saat aplikasi dibuka.
Future<void> registerBackgroundSync() async {
  try {
    await Workmanager().initialize(backgroundSyncDispatcher);
    await Workmanager().registerPeriodicTask(
      backgroundSyncPeriodic,
      backgroundSyncPeriodic,
      frequency: const Duration(minutes: 15),
      constraints: _networkConstraint,
      existingWorkPolicy: ExistingPeriodicWorkPolicy.keep,
    );
  } on Object {
    // Bukan Android / plugin tidak tersedia: sinkron tetap jalan di depan.
  }
}

/// Tugas sekali jalan yang menunggu jaringan tersedia, dipakai setelah
/// SUBMIT saat offline agar terkirim tanpa membuka aplikasi lagi.
Future<void> scheduleBackgroundSyncOnce() async {
  try {
    await Workmanager().registerOneOffTask(
      backgroundSyncOnce,
      backgroundSyncOnce,
      constraints: _networkConstraint,
      existingWorkPolicy: ExistingWorkPolicy.keep,
    );
  } on Object {
    // Tetap ada tugas berkala dan sinkron saat aplikasi dibuka.
  }
}
