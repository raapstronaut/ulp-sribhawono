import 'dart:io';

import 'package:crypto/crypto.dart';

import 'package:mobile/core/media/photo_store.dart';
import 'package:mobile/core/storage/cache_repositories.dart';
import 'package:mobile/core/storage/draft_repository.dart';
import 'package:mobile/core/storage/local_database.dart';
import 'package:mobile/core/storage/outbox_repository.dart';

/// Semua penyimpanan lokal milik satu akun. Satu-satunya cara layar dan
/// worker mendapat repository, sehingga `owner_key` selalu terisi dari
/// sesi (`FieldSession.accountKey`) dan data akun lain tidak terjangkau.
class AccountLocalStore {
  AccountLocalStore(LocalDatabase local, this.ownerKey)
    : workOrders = WorkOrderCacheRepository(local, ownerKey),
      references = ReferenceCacheRepository(local, ownerKey),
      drafts = DraftRepository(local, ownerKey),
      outbox = OutboxRepository(local, ownerKey),
      syncMeta = SyncMetaRepository(local, ownerKey);

  final String ownerKey;
  final WorkOrderCacheRepository workOrders;
  final ReferenceCacheRepository references;
  final DraftRepository drafts;
  final OutboxRepository outbox;
  final SyncMetaRepository syncMeta;
}

/// Referensi foto untuk outbox: path, SHA-256, ukuran, waktu ambil.
/// SHA-256 memastikan file yang dikirim ulang sama persis (server menolak
/// kunci sama dengan isi berbeda).
Future<MediaRef> mediaRefFor(StoredPhoto photo, String field) async {
  final bytes = await File(photo.path).readAsBytes();
  return MediaRef(
    field: field,
    path: photo.path,
    sha256: sha256.convert(bytes).toString(),
    sizeBytes: bytes.length,
    capturedAt: photo.capturedAt,
  );
}
