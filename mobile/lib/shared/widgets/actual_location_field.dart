import 'package:flutter/material.dart';

import 'package:mobile/core/location/location_capture_controller.dart';
import 'package:mobile/core/location/location_service.dart';
import 'package:mobile/core/location/maps_launcher.dart';
import 'package:mobile/core/theme/app_colors.dart';
import 'package:mobile/core/theme/app_text.dart';
import 'package:mobile/core/theme/app_theme.dart';
import 'package:mobile/core/time/wib_format.dart';

/// Kolom "Lokasi pelaksanaan" untuk form laporan dan temuan: posisi GPS HP
/// saat ini, akurasi, waktu, dan jarak ke target. Dipakai ulang semua role.
class ActualLocationField extends StatelessWidget {
  const ActualLocationField({
    super.key,
    required this.controller,
    this.errorText,
    this.openUrl = openExternally,
    this.title = 'Lokasi pelaksanaan *',
    this.subtitle = 'Posisi GPS HP saat ini, bukan titik target WO',
  });

  /// Judul dan keterangan kolom (bawaan: lokasi pelaksanaan WO).
  final String title;
  final String subtitle;

  final LocationCaptureController controller;
  final String? errorText;
  final OpenUrl openUrl;

  String _distance(double meters) => meters < 1000
      ? '${meters.round()} m'
      : '${(meters / 1000).toStringAsFixed(1)} km';

  @override
  Widget build(BuildContext context) {
    return ListenableBuilder(
      listenable: controller,
      builder: (context, _) {
        final location = controller.location;
        final failure = controller.failure;
        final distance = controller.distanceToTarget;
        final hasError = errorText != null && location == null;

        return Container(
          padding: const EdgeInsets.all(16),
          decoration: BoxDecoration(
            color: AppColors.surface,
            borderRadius: BorderRadius.circular(AppSizes.radiusCard),
            border: Border.all(
              color: hasError ? AppColors.danger : AppColors.border,
              width: hasError ? 1.5 : 1,
            ),
          ),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              Text(title, style: AppText.label),
              Text(subtitle, style: AppText.caption),
              const SizedBox(height: 12),
              if (location != null) ...[
                Text(
                  location.point.label,
                  style: AppText.body.copyWith(fontWeight: FontWeight.w700),
                ),
                Text(
                  'Akurasi ±${location.accuracyM.round()} m · '
                  '${formatWibDateTime(location.capturedAt.add(const Duration(hours: 7)))} WIB',
                  style: AppText.caption,
                ),
                if (distance != null)
                  Text(
                    'Jarak ke titik target: ${_distance(distance)}',
                    style: AppText.caption,
                  ),
                if (location.isPoorAccuracy || location.reducedAccuracy)
                  _Note(
                    location.reducedAccuracy
                        ? 'Izin lokasi hanya "perkiraan". Aktifkan lokasi presisi '
                              'agar posisi lebih tepat.'
                        : 'Akurasi GPS rendah. Perbarui di area terbuka bila '
                              'memungkinkan.',
                  ),
                if (location.isMocked)
                  const _Note(
                    'HP melaporkan lokasi dari aplikasi lokasi palsu. Matikan '
                    'aplikasi tersebut.',
                  ),
                const SizedBox(height: 10),
              ],
              if (failure != null) ...[
                Text(
                  failure.message,
                  style: AppText.caption.copyWith(color: AppColors.danger),
                ),
                const SizedBox(height: 8),
              ],
              if (hasError && failure == null) ...[
                Text(
                  errorText!,
                  style: AppText.caption.copyWith(color: AppColors.danger),
                ),
                const SizedBox(height: 8),
              ],
              Wrap(
                spacing: 8,
                runSpacing: 8,
                children: [
                  if (controller.busy)
                    const OutlinedButton(
                      onPressed: null,
                      child: Row(
                        mainAxisSize: MainAxisSize.min,
                        children: [
                          SizedBox(
                            width: 16,
                            height: 16,
                            child: CircularProgressIndicator(strokeWidth: 2),
                          ),
                          SizedBox(width: 8),
                          Text('Mencari sinyal GPS...'),
                        ],
                      ),
                    )
                  else
                    OutlinedButton.icon(
                      onPressed: controller.capture,
                      icon: const Icon(Icons.my_location_rounded, size: 18),
                      label: Text(
                        location == null
                            ? 'Ambil lokasi saya'
                            : 'Perbarui lokasi',
                      ),
                    ),
                  if (failure?.kind == LocationFailureKind.serviceDisabled)
                    TextButton(
                      onPressed: controller.openSettings,
                      child: const Text('Buka pengaturan lokasi'),
                    ),
                  if (failure?.kind ==
                      LocationFailureKind.permissionDeniedForever)
                    TextButton(
                      onPressed: controller.openSettings,
                      child: const Text('Buka pengaturan aplikasi'),
                    ),
                  if (location != null)
                    TextButton(
                      onPressed: () =>
                          openInGoogleMaps(location.point, openUrl: openUrl),
                      child: const Text('Lihat di Google Maps'),
                    ),
                ],
              ),
            ],
          ),
        );
      },
    );
  }
}

class _Note extends StatelessWidget {
  const _Note(this.text);
  final String text;

  @override
  Widget build(BuildContext context) => Padding(
    padding: const EdgeInsets.only(top: 6),
    child: Text(
      text,
      style: AppText.caption.copyWith(color: AppColors.syncWaitingText),
    ),
  );
}
