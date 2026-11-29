import 'dart:async';

import 'package:flutter_secure_storage/flutter_secure_storage.dart';
import 'package:sqflite_common_ffi/sqflite_ffi.dart';

/// Dijalankan sebelum setiap file tes. Penyimpanan terenkripsi tidak ada di
/// lingkungan tes, jadi dipakai versi di memori bawaan paketnya. Tiap tes
/// yang butuh isi awal memanggil `setMockInitialValues` sendiri.
Future<void> testExecutable(FutureOr<void> Function() testMain) async {
  FlutterSecureStorage.setMockInitialValues({});
  // Plugin sqflite Android tidak ada di tes: pakai SQLite FFI di laptop.
  sqfliteFfiInit();
  databaseFactory = databaseFactoryFfi;
  await testMain();
}
