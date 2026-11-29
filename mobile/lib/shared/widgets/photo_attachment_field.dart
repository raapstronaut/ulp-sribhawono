import 'dart:io';

import 'package:flutter/material.dart';

import 'package:mobile/core/media/photo_attachment_controller.dart';
import 'package:mobile/core/media/photo_compressor.dart';
import 'package:mobile/core/media/photo_group.dart';
import 'package:mobile/core/media/photo_store.dart';
import 'package:mobile/core/theme/app_colors.dart';
import 'package:mobile/core/theme/app_text.dart';
import 'package:mobile/core/theme/app_theme.dart';

/// Kolom foto untuk satu [group] (mis. Foto Before), dipakai ulang di semua
/// form laporan dan temuan. Keadaan foto dipegang [controller].
class PhotoAttachmentField extends StatelessWidget {
  const PhotoAttachmentField({
    super.key,
    required this.controller,
    required this.group,
    this.required = false,
    this.errorText,
  });

  final PhotoAttachmentController controller;
  final PhotoGroup group;
  final bool required;

  /// Galat validasi form untuk kelompok ini.
  final String? errorText;

  Future<void> _openPreview(BuildContext context, StoredPhoto photo) {
    return Navigator.of(context).push(
      MaterialPageRoute<void>(
        builder: (_) => PhotoPreviewScreen(
          photo: photo,
          onRetake: () => controller.take(group, replace: photo),
          onDelete: () => controller.remove(photo),
        ),
      ),
    );
  }

  @override
  Widget build(BuildContext context) {
    return ListenableBuilder(
      listenable: controller,
      builder: (context, _) {
        final photos = controller.of(group);
        final busy = controller.busyGroup == group;
        final canAdd =
            photos.length < PhotoLimits.maxPhotosPerGroup &&
            controller.busyGroup == null &&
            !controller.loading;
        final hasError = errorText != null;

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
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Row(
                children: [
                  Expanded(
                    child: Column(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      children: [
                        Text(
                          required ? '${group.label} *' : group.label,
                          style: AppText.label,
                        ),
                        Text(group.hint, style: AppText.caption),
                      ],
                    ),
                  ),
                  Text(
                    '${photos.length}/${PhotoLimits.maxPhotosPerGroup}',
                    style: AppText.caption,
                  ),
                ],
              ),
              const SizedBox(height: 12),
              Wrap(
                spacing: 8,
                runSpacing: 8,
                children: [
                  for (final (i, photo) in photos.indexed)
                    _Thumbnail(
                      key: ValueKey(photo.id),
                      photo: photo,
                      semanticLabel: '${group.label} ${i + 1}',
                      onTap: () => _openPreview(context, photo),
                    ),
                  if (busy)
                    const _Tile(
                      child: Column(
                        mainAxisAlignment: MainAxisAlignment.center,
                        children: [
                          SizedBox(
                            width: 20,
                            height: 20,
                            child: CircularProgressIndicator(strokeWidth: 2.5),
                          ),
                          SizedBox(height: 6),
                          Text('Memproses', style: TextStyle(fontSize: 11)),
                        ],
                      ),
                    )
                  else if (photos.length < PhotoLimits.maxPhotosPerGroup)
                    _Tile(
                      onTap: canAdd ? () => controller.take(group) : null,
                      dashed: true,
                      child: Column(
                        mainAxisAlignment: MainAxisAlignment.center,
                        children: [
                          Icon(
                            Icons.photo_camera_outlined,
                            color: canAdd
                                ? AppColors.primary
                                : AppColors.textMuted,
                          ),
                          const SizedBox(height: 4),
                          Text(
                            'Ambil foto',
                            style: AppText.caption.copyWith(
                              color: canAdd
                                  ? AppColors.primary
                                  : AppColors.textMuted,
                              fontWeight: FontWeight.w700,
                            ),
                          ),
                        ],
                      ),
                    ),
                ],
              ),
              if (hasError) ...[
                const SizedBox(height: 8),
                Text(
                  errorText!,
                  style: AppText.caption.copyWith(color: AppColors.danger),
                ),
              ],
            ],
          ),
        );
      },
    );
  }
}

class _Tile extends StatelessWidget {
  const _Tile({required this.child, this.onTap, this.dashed = false});

  final Widget child;
  final VoidCallback? onTap;
  final bool dashed;

  @override
  Widget build(BuildContext context) {
    final radius = BorderRadius.circular(AppSizes.radiusControl);
    return Material(
      color: dashed ? AppColors.primarySoft : AppColors.background,
      borderRadius: radius,
      child: InkWell(
        borderRadius: radius,
        onTap: onTap,
        child: Container(
          width: 88,
          height: 88,
          decoration: BoxDecoration(
            borderRadius: radius,
            border: Border.all(color: AppColors.borderStrong),
          ),
          child: child,
        ),
      ),
    );
  }
}

class _Thumbnail extends StatelessWidget {
  const _Thumbnail({
    super.key,
    required this.photo,
    required this.semanticLabel,
    required this.onTap,
  });

  final StoredPhoto photo;
  final String semanticLabel;
  final VoidCallback onTap;

  @override
  Widget build(BuildContext context) {
    return Semantics(
      button: true,
      label: semanticLabel,
      child: _Tile(
        onTap: onTap,
        child: ClipRRect(
          borderRadius: BorderRadius.circular(AppSizes.radiusControl - 1),
          child: Image.file(
            File(photo.path),
            fit: BoxFit.cover,
            cacheWidth: 200,
            gaplessPlayback: true,
            errorBuilder: (_, _, _) => const Icon(
              Icons.broken_image_outlined,
              color: AppColors.textMuted,
            ),
          ),
        ),
      ),
    );
  }
}

/// Pratinjau satu foto: ambil ulang atau hapus.
class PhotoPreviewScreen extends StatelessWidget {
  const PhotoPreviewScreen({
    super.key,
    required this.photo,
    required this.onRetake,
    required this.onDelete,
  });

  final StoredPhoto photo;
  final Future<void> Function() onRetake;
  final Future<void> Function() onDelete;

  String get _caption {
    final t = photo.capturedAt.toLocal();
    String two(int n) => n.toString().padLeft(2, '0');
    final kb = (photo.sizeBytes / 1024).round();
    return '${photo.group.label} · ${two(t.hour)}:${two(t.minute)} · $kb KB';
  }

  Future<void> _confirmDelete(BuildContext context) async {
    final ok = await showDialog<bool>(
      context: context,
      builder: (context) => AlertDialog(
        title: const Text('Hapus foto?'),
        content: const Text('Foto ini akan dihapus dari HP dan dari laporan.'),
        actions: [
          TextButton(
            onPressed: () => Navigator.of(context).pop(false),
            child: const Text('Batal'),
          ),
          FilledButton(
            onPressed: () => Navigator.of(context).pop(true),
            child: const Text('Hapus'),
          ),
        ],
      ),
    );
    if (ok != true || !context.mounted) return;
    await onDelete();
    if (context.mounted) Navigator.of(context).pop();
  }

  Future<void> _retake(BuildContext context) async {
    // Tutup pratinjau dulu: foto lama tetap ada sampai foto baru tersimpan.
    Navigator.of(context).pop();
    await onRetake();
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      backgroundColor: Colors.black,
      appBar: AppBar(
        backgroundColor: Colors.black,
        foregroundColor: Colors.white,
        title: Text(_caption, style: const TextStyle(fontSize: 14)),
      ),
      body: Center(
        child: InteractiveViewer(
          child: Image.file(
            File(photo.path),
            errorBuilder: (_, _, _) => const Text(
              'Foto tidak dapat ditampilkan.',
              style: TextStyle(color: Colors.white),
            ),
          ),
        ),
      ),
      bottomNavigationBar: SafeArea(
        child: Padding(
          padding: const EdgeInsets.all(AppSizes.screenPadding),
          child: Row(
            children: [
              Expanded(
                child: OutlinedButton.icon(
                  style: OutlinedButton.styleFrom(
                    foregroundColor: Colors.white,
                    side: const BorderSide(color: Colors.white54),
                  ),
                  onPressed: () => _confirmDelete(context),
                  icon: const Icon(Icons.delete_outline_rounded),
                  label: const Text('Hapus'),
                ),
              ),
              const SizedBox(width: 10),
              Expanded(
                child: FilledButton.icon(
                  onPressed: () => _retake(context),
                  icon: const Icon(Icons.photo_camera_outlined),
                  label: const Text('Ambil ulang'),
                ),
              ),
            ],
          ),
        ),
      ),
    );
  }
}
