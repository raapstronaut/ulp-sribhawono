import 'package:flutter/widgets.dart';

import 'package:mobile/core/storage/session_store.dart';
import 'package:mobile/features/auth/data/field_auth.dart';
import 'package:mobile/features/work_orders/data/work_order_source.dart';

/// Semua dependensi aplikasi di satu tempat: API, repository, penyimpanan.
///
/// Layar mengambilnya lewat [AppScope.of], bukan membuat sendiri, sehingga
/// tes bisa memasang versi palsu dan fitur baru (PASILA, INSPEKSI, ROW,
/// HARSUS) cukup menambah satu field di sini.
class AppServices {
  AppServices({
    required this.auth,
    required this.sessions,
    required this.workOrdersFor,
  });

  /// Implementasi nyata: API Laravel dari `--dart-define=ULP_API_BASE_URL`,
  /// sesi di memori (Tahap 1).
  factory AppServices.production() => AppServices(
    auth: HttpFieldAuth(),
    sessions: MemorySessionStore(),
    workOrdersFor: ApiWorkOrderSource.new,
  );

  final FieldAuth auth;
  final SessionStore sessions;

  /// Repository WO untuk token sesi yang sedang login.
  final WorkOrderSource Function(String token) workOrdersFor;
}

/// Menyediakan [AppServices] ke seluruh pohon widget.
///
/// Isinya tidak berubah selama aplikasi berjalan, jadi tidak memicu
/// build ulang. State layar tetap dikelola oleh tiap layar.
class AppScope extends InheritedWidget {
  const AppScope({super.key, required this.services, required super.child});

  final AppServices services;

  static AppServices? _fallback;

  /// Boleh dipanggil dari `initState`. Bila tidak ada [AppScope] di atasnya
  /// (mis. tes yang memompa satu layar), dipakai implementasi produksi.
  static AppServices of(BuildContext context) =>
      context.getInheritedWidgetOfExactType<AppScope>()?.services ??
      (_fallback ??= AppServices.production());

  @override
  bool updateShouldNotify(AppScope oldWidget) => services != oldWidget.services;
}
