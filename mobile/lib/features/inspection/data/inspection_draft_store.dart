import 'package:mobile/core/media/photo_store.dart';
import 'package:mobile/core/storage/draft_repository.dart';
import 'package:mobile/core/storage/local_database.dart';
import 'package:mobile/features/auth/data/field_role.dart';

const inspectionVisitDraftKind = 'INSPECTION_VISIT';
const inspectionVisitDraftVersion = 1;

class InspectionVisitDraft {
  const InspectionVisitDraft({
    required this.clientRequestId,
    required this.fields,
    this.retryLocked = false,
    this.serverAccepted = false,
  });

  final String clientRequestId;
  final Map<String, dynamic> fields;

  /// True after an ambiguous response. The payload and key must stay frozen
  /// until the operator explicitly retries the same request.
  final bool retryLocked;

  /// Set only after a successful 2xx response, before local cleanup.
  final bool serverAccepted;

  Map<String, dynamic> toJson() => {
    'client_request_id': clientRequestId,
    'fields': fields,
    'retry_locked': retryLocked,
    'server_accepted': serverAccepted,
  };

  factory InspectionVisitDraft.fromJson(Map<String, dynamic> json) {
    final id = json['client_request_id'];
    final fields = json['fields'];
    if (id is! String || id.isEmpty || fields is! Map) {
      throw const FormatException('Draft INSPEKSI tidak valid.');
    }
    return InspectionVisitDraft(
      clientRequestId: id,
      fields: Map<String, dynamic>.from(fields),
      retryLocked: json['retry_locked'] == true,
      serverAccepted: json['server_accepted'] == true,
    );
  }
}

class UnsupportedInspectionDraftException implements Exception {
  const UnsupportedInspectionDraftException();
}

/// Draft one visit per account and role; photos share the same durable key.
class InspectionDraftStore {
  InspectionDraftStore({
    required LocalDatabase local,
    required this.photos,
    required this.ownerKey,
    required FieldRole role,
  }) : draftKey = 'inspection-${role.apiValue.toLowerCase()}-visit',
       _drafts = DraftRepository(local, ownerKey);

  final String ownerKey;
  final String draftKey;
  final PhotoStore photos;
  final DraftRepository _drafts;

  Future<InspectionVisitDraft?> load() async {
    final draft = await _drafts.get(draftKey);
    if (draft == null) return null;
    if (draft.kind != inspectionVisitDraftKind ||
        draft.formVersion != inspectionVisitDraftVersion) {
      throw const UnsupportedInspectionDraftException();
    }
    return InspectionVisitDraft.fromJson(draft.payload);
  }

  Future<void> save(InspectionVisitDraft draft) => _drafts.save(
    Draft(
      draftKey: draftKey,
      kind: inspectionVisitDraftKind,
      formVersion: inspectionVisitDraftVersion,
      payload: draft.toJson(),
    ),
  );

  Future<List<StoredPhoto>> listPhotos() => photos.list(ownerKey, draftKey);

  Future<void> removePhoto(String id) => photos.remove(ownerKey, draftKey, id);

  /// Call only after a 2xx response (including an idempotent replay).
  Future<void> clearAfterServerAccepted() async {
    await photos.deleteDraft(ownerKey, draftKey);
    await _drafts.delete(draftKey);
  }
}
