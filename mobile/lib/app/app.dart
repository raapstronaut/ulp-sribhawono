import 'package:flutter/material.dart';

import 'package:mobile/app/app_scope.dart';
import 'package:mobile/core/theme/app_theme.dart';
import 'package:mobile/features/auth/screens/login_screen.dart';

class UlpSribhawonoApp extends StatelessWidget {
  const UlpSribhawonoApp({super.key, this.services});

  /// Null = implementasi produksi. Tes boleh memasang layanan palsu.
  final AppServices? services;

  @override
  Widget build(BuildContext context) {
    return AppScope(
      services: services ?? AppServices.production(),
      child: MaterialApp(
        title: 'ULP Sribhawono',
        debugShowCheckedModeBanner: false,
        theme: AppTheme.light(),
        home: const LoginScreen(),
      ),
    );
  }
}
