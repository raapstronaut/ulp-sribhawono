import 'package:flutter/material.dart';
import 'package:flutter/services.dart';

import 'package:mobile/core/theme/app_colors.dart';
import 'package:mobile/core/theme/app_text.dart';
import 'package:mobile/core/theme/app_theme.dart';
import 'package:mobile/features/auth/data/field_auth.dart';
import 'package:mobile/features/auth/screens/posko_session_screen.dart';
import 'package:mobile/features/posko/home/beranda_data.dart';
import 'package:mobile/shared/widgets/app_bottom_nav.dart';
import 'package:mobile/shared/widgets/not_ready.dart';

/// Beranda sementara untuk HARSUS, INSPEKSI, dan ROW.
///
/// Login, identitas tim, shift, dan logout sudah nyata dari server; layar
/// kerja role ini belum dibuat, jadi ditampilkan jujur sebagai belum tersedia
/// (tanpa data contoh). Gaya header mengikuti Beranda POSKO.
class RoleHomePendingScreen extends StatelessWidget {
  const RoleHomePendingScreen({
    super.key,
    required this.session,
    required this.auth,
    required this.role,
  });

  final FieldSession session;
  final FieldAuth auth;
  final FieldRole role;

  void _openAccount(BuildContext context) {
    Navigator.of(context).push(
      MaterialPageRoute(
        builder: (_) => PoskoSessionScreen(session: session, auth: auth),
      ),
    );
  }

  @override
  Widget build(BuildContext context) {
    final shift = CurrentShift.fromBootstrap(session.bootstrap);

    return AnnotatedRegion<SystemUiOverlayStyle>(
      value: SystemUiOverlayStyle.light,
      child: Scaffold(
        body: SingleChildScrollView(
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              Container(
                color: AppColors.primary,
                padding: EdgeInsets.fromLTRB(
                  AppSizes.screenPadding,
                  MediaQuery.paddingOf(context).top + 20,
                  AppSizes.screenPadding,
                  20,
                ),
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text(
                      role.label.toUpperCase(),
                      style: AppText.caption.copyWith(
                        color: AppColors.accentLabel,
                        letterSpacing: 12 * 0.08,
                      ),
                    ),
                    const SizedBox(height: 2),
                    Text(
                      session.teamName,
                      style: AppText.title.copyWith(
                        color: Colors.white,
                        fontWeight: FontWeight.w800,
                      ),
                    ),
                    if (shift != null) ...[
                      const SizedBox(height: 16),
                      Wrap(
                        spacing: 10,
                        runSpacing: 8,
                        crossAxisAlignment: WrapCrossAlignment.center,
                        children: [
                          Container(
                            padding: const EdgeInsets.symmetric(
                              horizontal: 12,
                              vertical: 6,
                            ),
                            decoration: BoxDecoration(
                              color: AppColors.accent,
                              borderRadius: BorderRadius.circular(999),
                            ),
                            child: Text(
                              shift.label,
                              style: AppText.body.copyWith(
                                color: AppColors.onAccent,
                                fontWeight: FontWeight.w800,
                              ),
                            ),
                          ),
                          Text(
                            shift.dateLabel,
                            style: AppText.body.copyWith(
                              color: AppColors.onPrimaryMuted,
                            ),
                          ),
                        ],
                      ),
                    ],
                  ],
                ),
              ),
              Padding(
                padding: const EdgeInsets.all(AppSizes.screenPadding),
                child: Container(
                  padding: const EdgeInsets.all(16),
                  decoration: BoxDecoration(
                    color: AppColors.surface,
                    borderRadius: BorderRadius.circular(AppSizes.radiusCard),
                    border: Border.all(color: AppColors.border),
                  ),
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      const Icon(
                        Icons.construction_rounded,
                        size: 28,
                        color: AppColors.primary,
                      ),
                      const SizedBox(height: 10),
                      Text(
                        'Beranda ${role.label} sedang disiapkan',
                        style: AppText.titleSmall,
                      ),
                      const SizedBox(height: 6),
                      Text(
                        'Login berhasil dan akun sudah dikenali server. '
                        'Daftar pekerjaan dan form laporan untuk tim ini '
                        'belum tersedia di aplikasi.',
                        style: AppText.body.copyWith(
                          color: AppColors.textSecondary,
                        ),
                      ),
                    ],
                  ),
                ),
              ),
            ],
          ),
        ),
        bottomNavigationBar: AppBottomNav(
          current: AppTab.beranda,
          onSelected: (tab) {
            switch (tab) {
              case AppTab.beranda:
                break;
              case AppTab.akun:
                _openAccount(context);
              case AppTab.pekerjaan:
              case AppTab.sinkron:
                showNotReady(context, tab.label);
            }
          },
        ),
      ),
    );
  }
}
