import 'package:flutter/material.dart';

import 'package:mobile/core/theme/app_colors.dart';
import 'package:mobile/core/theme/app_text.dart';
import 'package:mobile/core/theme/app_theme.dart';
import 'package:mobile/shared/widgets/subpage_app_bar.dart';

/// Tab yang fiturnya belum dibuat: ditampilkan jujur sebagai belum
/// tersedia, tanpa data contoh (DESIGN_BRIEF §1.5).
class FeaturePendingTab extends StatelessWidget {
  const FeaturePendingTab({
    super.key,
    required this.title,
    required this.subtitle,
    required this.icon,
    required this.description,
  });

  final String title;
  final String subtitle;
  final IconData icon;
  final String description;

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: SubpageAppBar(title: title, subtitle: subtitle),
      body: ListView(
        padding: const EdgeInsets.all(AppSizes.screenPadding),
        children: [
          Container(
            padding: const EdgeInsets.all(16),
            decoration: BoxDecoration(
              color: AppColors.surface,
              borderRadius: BorderRadius.circular(AppSizes.radiusCard),
              border: Border.all(color: AppColors.border),
            ),
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Icon(icon, size: 28, color: AppColors.primary),
                const SizedBox(height: 10),
                Text('$title belum tersedia', style: AppText.titleSmall),
                const SizedBox(height: 6),
                Text(
                  description,
                  style: AppText.body.copyWith(color: AppColors.textSecondary),
                ),
              ],
            ),
          ),
        ],
      ),
    );
  }
}
