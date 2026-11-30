import 'package:flutter/material.dart';

import 'package:mobile/app/app.dart';
import 'package:mobile/app/background_sync.dart';

export 'package:mobile/app/app.dart';

void main() {
  WidgetsFlutterBinding.ensureInitialized();
  // Sinkron latar (WorkManager, best effort). Tidak menunggu agar
  // aplikasi tetap cepat terbuka.
  registerBackgroundSync();
  runApp(const UlpSribhawonoApp());
}
