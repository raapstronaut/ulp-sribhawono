import 'package:flutter/material.dart';
import 'package:flutter/services.dart';

import 'package:mobile/app/app_scope.dart';
import 'package:mobile/app/role_router.dart';
import 'package:mobile/core/theme/app_colors.dart';
import 'package:mobile/core/theme/app_text.dart';
import 'package:mobile/features/auth/data/session_manager.dart';
import 'package:mobile/features/auth/screens/login_screen.dart';

/// Layar pertama aplikasi: memulihkan sesi tersimpan, lalu membuka
/// beranda sesuai role atau Login.
class SessionGate extends StatefulWidget {
  const SessionGate({super.key});

  @override
  State<SessionGate> createState() => _SessionGateState();
}

class _SessionGateState extends State<SessionGate> {
  @override
  void initState() {
    super.initState();
    _restore();
  }

  Future<void> _restore() async {
    final services = AppScope.of(context);
    final result = await services.sessionManager().restore();
    if (!mounted) return;

    final Widget next = switch (result) {
      NoSession() => const LoginScreen(),
      SessionEnded(:final message) => LoginScreen(initialMessage: message),
      SessionRestored(:final session) => homeForSession(session, services.auth),
    };
    // Diambil sebelum pindah layar: context gerbang ini akan dilepas.
    final messenger = ScaffoldMessenger.of(context);
    Navigator.of(context).pushReplacement(
      PageRouteBuilder<void>(
        pageBuilder: (_, _, _) => next,
        transitionDuration: Duration.zero,
      ),
    );

    if (result case SessionRestored(offline: true)) {
      messenger.showSnackBar(
        const SnackBar(
          content: Text(
            'Offline: memakai akun tersimpan. Data diperbarui saat ada sinyal.',
          ),
        ),
      );
    }
  }

  @override
  Widget build(BuildContext context) {
    return AnnotatedRegion<SystemUiOverlayStyle>(
      value: SystemUiOverlayStyle.light,
      child: Scaffold(
        backgroundColor: AppColors.primary,
        body: Center(
          child: Column(
            mainAxisSize: MainAxisSize.min,
            children: [
              Container(
                width: 56,
                height: 56,
                decoration: BoxDecoration(
                  color: AppColors.accent,
                  borderRadius: BorderRadius.circular(16),
                ),
                child: const Icon(
                  Icons.bolt_rounded,
                  size: 32,
                  color: AppColors.textPrimary,
                ),
              ),
              const SizedBox(height: 20),
              const SizedBox(
                width: 22,
                height: 22,
                child: CircularProgressIndicator(
                  strokeWidth: 2.5,
                  color: Colors.white,
                ),
              ),
              const SizedBox(height: 12),
              Text(
                'Memulihkan sesi...',
                style: AppText.body.copyWith(color: AppColors.onPrimaryMuted),
              ),
            ],
          ),
        ),
      ),
    );
  }
}

/// Dipanggil layar yang mendapat 401 (token tidak berlaku) atau akun
/// dinonaktifkan saat memuat data: hapus sesi dari perangkat (laporan
/// offline tetap), lalu kembali ke Login dengan pesan.
Future<void> endSessionAndShowLogin(
  BuildContext context,
  String message,
) async {
  final ended = await AppScope.of(context).sessionManager().endCurrent(message);
  if (!context.mounted) return;
  Navigator.of(context).pushAndRemoveUntil(
    MaterialPageRoute<void>(
      builder: (_) => LoginScreen(initialMessage: ended.message),
    ),
    (_) => false,
  );
}
