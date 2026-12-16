import 'package:flutter/material.dart';

import 'package:mobile/core/theme/app_colors.dart';
import 'package:mobile/core/theme/app_text.dart';
import 'package:mobile/core/theme/app_theme.dart';

/// Penjelasan bahwa sebuah fitur belum tersedia di server (WP-09A B4).
/// Menjelaskan alasan tanpa menyembunyikan histori; data yang sudah dibuat
/// di HP tetap aman.
class FeatureNotice extends StatelessWidget {
  const FeatureNotice(this.message, {super.key, this.title});

  final String message;
  final String? title;

  @override
  Widget build(BuildContext context) {
    return Container(
      key: const ValueKey('feature_notice'),
      padding: const EdgeInsets.all(12),
      decoration: BoxDecoration(
        color: const Color(0xFFFFF8E1),
        borderRadius: BorderRadius.circular(AppSizes.radiusControl),
        border: Border.all(color: AppColors.accentLabel),
      ),
      child: Row(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          const Icon(
            Icons.info_outline_rounded,
            size: 20,
            color: Color(0xFF5C4A00),
          ),
          const SizedBox(width: 10),
          Expanded(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                if (title != null)
                  Text(
                    title!,
                    style: AppText.label.copyWith(
                      fontWeight: FontWeight.w800,
                      color: const Color(0xFF5C4A00),
                    ),
                  ),
                Text(
                  message,
                  style: AppText.caption.copyWith(
                    color: const Color(0xFF5C4A00),
                    fontWeight: FontWeight.w500,
                  ),
                ),
              ],
            ),
          ),
        ],
      ),
    );
  }
}
