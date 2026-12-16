import 'dart:typed_data';

import 'package:flutter/material.dart';

import 'package:mobile/app/app_scope.dart';
import 'package:mobile/core/api/api_client.dart';
import 'package:mobile/core/theme/app_colors.dart';
import 'package:mobile/core/theme/app_text.dart';
import 'package:mobile/core/theme/app_theme.dart';

/// Foto bukti yang tersimpan di server. Hanya identitas; berkasnya diambil
/// lewat endpoint media yang sah dengan token akun (bukan URL publik).
class ServerPhotoRef {
  const ServerPhotoRef({required this.id, required this.path, this.label});

  /// Dari daftar `photos`/`media` pada respons. Path dibangun dari ID, bukan
  /// dari URL di respons, supaya selalu relatif ke alamat API yang dikonfigurasi.
  final String id;

  /// Path relatif terhadap `ULP_API_BASE_URL`, mis. `work-orders/{id}/media/{id}`.
  final String path;

  /// `BEFORE`, `AFTER`, dst. (apa adanya dari server) atau null.
  final String? label;

  String? get labelText => switch (label) {
    'BEFORE' => 'Sebelum',
    'AFTER' => 'Sesudah',
    null || '' => null,
    _ => label,
  };

  static final _uuid = RegExp(r'^[0-9a-fA-F-]{36}$');

  /// Null bila ID tidak sah (baris rusak tidak ditampilkan).
  static ServerPhotoRef? build({
    required String resource,
    required String ownerId,
    required Object? mediaId,
    Object? label,
  }) {
    final media = mediaId?.toString() ?? '';
    if (!_uuid.hasMatch(ownerId) || !_uuid.hasMatch(media)) return null;
    final text = label?.toString().trim() ?? '';
    return ServerPhotoRef(
      id: media,
      path: '$resource/$ownerId/media/$media',
      label: text.isEmpty ? null : text,
    );
  }

  /// Foto WO dari `reports[].photos[]`.
  static List<ServerPhotoRef> workOrderPhotos(String woId, Object? photos) => [
    if (photos is List)
      for (final p in photos)
        if (p is Map)
          ?build(
            resource: 'work-orders',
            ownerId: woId,
            mediaId: p['id'],
            label: p['type'],
          ),
  ];

  /// Foto laporan gangguan dari `media[]`.
  static List<ServerPhotoRef> incidentPhotos(String id, Object? media) => [
    if (media is List)
      for (final m in media)
        if (m is Map)
          ?build(
            resource: 'incidents',
            ownerId: id,
            mediaId: m['id'],
            label: m['photo_type'],
          ),
  ];

  /// Foto temuan lapangan P0 dari `field_finding.photos[]`.
  static List<ServerPhotoRef> p0Photos(String id, Object? photos) => [
    if (photos is List)
      for (final p in photos)
        if (p is Map)
          ?build(
            resource: 'p0',
            ownerId: id,
            mediaId: p['id'],
            label: p['type'] ?? p['photo_type'],
          ),
  ];
}

/// Deretan miniatur foto server. Setiap foto diambil dengan permintaan
/// terautentikasi saat tampil; gagal memuat tidak mengganggu layar.
class ServerPhotoStrip extends StatelessWidget {
  const ServerPhotoStrip({
    super.key,
    required this.photos,
    required this.token,
    this.title = 'Foto di server',
  });

  final List<ServerPhotoRef> photos;
  final String token;
  final String title;

  @override
  Widget build(BuildContext context) {
    if (photos.isEmpty) return const SizedBox.shrink();
    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        Padding(
          padding: const EdgeInsets.only(top: 6, bottom: 4),
          child: Text(title, style: AppText.caption),
        ),
        Wrap(
          spacing: 8,
          runSpacing: 8,
          children: [
            for (final photo in photos)
              _PhotoTile(
                key: ValueKey('photo_${photo.id}'),
                photo: photo,
                token: token,
              ),
          ],
        ),
      ],
    );
  }
}

class _PhotoTile extends StatefulWidget {
  const _PhotoTile({super.key, required this.photo, required this.token});

  final ServerPhotoRef photo;
  final String token;

  @override
  State<_PhotoTile> createState() => _PhotoTileState();
}

class _PhotoTileState extends State<_PhotoTile> {
  Future<Uint8List>? _bytes;

  Future<Uint8List> _fetch() =>
      AppScope.of(context).fieldApi
          .getBytes(widget.photo.path, token: widget.token);

  void _retry() => setState(() => _bytes = _fetch());

  @override
  Widget build(BuildContext context) {
    _bytes ??= _fetch();
    return FutureBuilder<Uint8List>(
      future: _bytes,
      builder: (context, snapshot) {
        final Widget child;
        VoidCallback? onTap;
        if (snapshot.connectionState != ConnectionState.done) {
          child = const Center(
            child: SizedBox(
              width: 20,
              height: 20,
              child: CircularProgressIndicator(strokeWidth: 2),
            ),
          );
        } else if (snapshot.hasError || !snapshot.hasData) {
          final error = snapshot.error;
          child = Column(
            mainAxisAlignment: MainAxisAlignment.center,
            children: [
              const Icon(
                Icons.broken_image_outlined,
                color: AppColors.textMuted,
              ),
              Text(
                error is ApiHttpException && error.kind == ApiErrorKind.notFound
                    ? 'Tidak ada'
                    : 'Ketuk ulang',
                style: AppText.caption,
              ),
            ],
          );
          onTap = _retry;
        } else {
          final bytes = snapshot.data!;
          child = Image.memory(
            bytes,
            fit: BoxFit.cover,
            // Berkas rusak tidak boleh menjatuhkan layar.
            errorBuilder: (_, _, _) => const Icon(Icons.broken_image_outlined),
          );
          onTap = () => showDialog<void>(
            context: context,
            builder: (_) =>
                Dialog(child: InteractiveViewer(child: Image.memory(bytes))),
          );
        }
        return Column(
          children: [
            InkWell(
              onTap: onTap,
              borderRadius: BorderRadius.circular(AppSizes.radiusControl),
              child: Container(
                width: 84,
                height: 84,
                clipBehavior: Clip.antiAlias,
                decoration: BoxDecoration(
                  color: AppColors.background,
                  borderRadius: BorderRadius.circular(AppSizes.radiusControl),
                  border: Border.all(color: AppColors.border),
                ),
                child: child,
              ),
            ),
            if (widget.photo.labelText != null)
              Text(widget.photo.labelText!, style: AppText.caption),
          ],
        );
      },
    );
  }
}

/// Memuat daftar foto dari detail server lebih dulu (mis. `GET /p0/{id}`),
/// lalu menampilkannya. Kegagalan hanya menampilkan pesan kecil dan tombol
/// coba lagi; layar induk tidak terganggu.
class ServerPhotoSection extends StatefulWidget {
  const ServerPhotoSection({
    super.key,
    required this.token,
    required this.load,
    this.title = 'Foto di server',
  });

  final String token;
  final String title;

  /// Mengambil daftar foto memakai klien API terautentikasi.
  final Future<List<ServerPhotoRef>> Function(ApiClient api, String token) load;

  @override
  State<ServerPhotoSection> createState() => _ServerPhotoSectionState();
}

class _ServerPhotoSectionState extends State<ServerPhotoSection> {
  Future<List<ServerPhotoRef>>? _photos;

  Future<List<ServerPhotoRef>> _fetch() =>
      widget.load(AppScope.of(context).fieldApi, widget.token);

  @override
  Widget build(BuildContext context) {
    _photos ??= _fetch();
    return FutureBuilder<List<ServerPhotoRef>>(
      future: _photos,
      builder: (context, snapshot) {
        if (snapshot.connectionState != ConnectionState.done) {
          return Padding(
            padding: const EdgeInsets.only(top: 8),
            child: Text('Memuat foto...', style: AppText.caption),
          );
        }
        if (snapshot.hasError) {
          return Align(
            alignment: Alignment.centerLeft,
            child: TextButton.icon(
              onPressed: () => setState(() => _photos = _fetch()),
              icon: const Icon(Icons.refresh_rounded, size: 18),
              label: const Text('Foto belum dapat dimuat. Coba lagi'),
            ),
          );
        }
        return ServerPhotoStrip(
          photos: snapshot.data ?? const [],
          token: widget.token,
          title: widget.title,
        );
      },
    );
  }
}
