import 'package:flutter_test/flutter_test.dart';
import 'package:mobile/core/features/feature_capabilities.dart';
import 'package:mobile/features/inspection/data/inspection_models.dart';
import 'package:mobile/features/work_orders/data/work_order_read_api.dart';
import 'package:mobile/features/work_orders/models/wo_relations.dart';
import 'package:mobile/features/work_orders/models/wo_request.dart';
import 'package:mobile/features/work_orders/models/work_order.dart';

// Contoh nyata dari docs/MOBILE_API_CONTRACT_ALIGNMENT_WP09A.md.
const _wo = '01a27ac1-80ab-700e-85af-7a250b593bab';
const _child = '01a27ac1-80df-7378-8b80-1bdfff453fed';
const _esc = '01a27ac1-80d2-71c4-b1ba-8222be981073';

Map<String, dynamic> _detail({
  Map<String, dynamic>? escalation,
  Object? parent,
  Map<String, dynamic>? target,
}) => {
  'id': _wo,
  'code': 'WO-APKUK-20261028-0001',
  'status': 'SELESAI_DITERUSKAN',
  'status_label': 'Selesai Diteruskan',
  'work_type': 'PEMASANGAN_APKUK',
  'team_type': 'POSKO',
  'target': target ?? {'label': 'JP-045', 'latitude': -5.2, 'longitude': 105.4},
  'reports': const [],
  'reschedules': const [],
  'issues': const [],
  'escalations': [?escalation],
  'parent_work_order': parent,
};

void main() {
  group('B1 relasi limpahan', () {
    test('UTAMA: jenis, WO anak, accessible=false dibaca dari server', () {
      final detail = LiveWorkOrderDetail.fromJson(
        _detail(
          escalation: {
            'id': _esc,
            'status': 'DISETUJUI',
            'target_team_type': 'HARSUS',
            'target_work_type': 'PEKERJAAN_KHUSUS',
            'review_note': 'Disetujui',
            'escalation_kind': 'UTAMA',
            'child_work_order_id': _child,
            'child_work_order': {
              'id': _child,
              'code': 'WO-HARSUS-20261028-0001',
              'team_type': 'HARSUS',
              'work_type': 'PEKERJAAN_KHUSUS',
              'status': 'DITUGASKAN',
              'status_label': 'Ditugaskan',
              'accessible': false,
            },
          },
        ),
      );
      final item = WorkOrderItem.fromDetail(detail);
      final link = item.relations.linkFor(_esc)!;
      expect(link.kind, 'UTAMA');
      expect(link.kindLabel, 'Limpahan utama');
      expect(link.child!.code, 'WO-HARSUS-20261028-0001');
      expect(link.child!.accessible, isFalse);
      expect(item.status.label, 'Selesai Diteruskan');
      expect(item.relations.parent, isNull);

      final requests = WoRequest.fromDetail(item.requestRows);
      expect(requests.single.escalation!.child!.statusLabel, 'Ditugaskan');
    });

    test('legacy: kind null tidak ditebak; tanpa anak', () {
      final item = WorkOrderItem.fromDetail(
        LiveWorkOrderDetail.fromJson(
          _detail(
            escalation: {
              'id': _esc,
              'status': 'MENUNGGU_ACC',
              'target_team_type': 'ROW',
              'target_work_type': 'RABAS',
              'review_note': null,
              'escalation_kind': null,
              'child_work_order_id': null,
              'child_work_order': null,
            },
          ),
        ),
      );
      final link = item.relations.escalations.single;
      expect(link.kind, isNull);
      expect(link.kindLabel, 'Belum diklasifikasi (legacy)');
      expect(link.child, isNull);
    });

    test('server lama tanpa field baru tetap terbaca', () {
      final raw = _detail(
        escalation: {
          'id': _esc,
          'status': 'MENUNGGU_ACC',
          'target_team_type': 'ROW',
          'target_work_type': 'RABAS',
          'review_note': null,
        },
      )..remove('parent_work_order');
      final item = WorkOrderItem.fromDetail(LiveWorkOrderDetail.fromJson(raw));
      expect(item.relations.escalations.single.kind, isNull);
      expect(item.relations.parent, isNull);
    });

    test('WO anak: parent_work_order, accessible hanya bila true', () {
      final parent = {
        'id': _wo,
        'code': 'WO-APKUK-20261028-0001',
        'team_type': 'POSKO',
        'work_type': 'PEMASANGAN_APKUK',
        'status': 'SELESAI_DITERUSKAN',
        'status_label': 'Selesai Diteruskan',
        'accessible': false,
        'escalation_id': _esc,
        'escalation_kind': 'UTAMA',
      };
      final p = RelatedWorkOrder.tryParse(parent)!;
      expect(p.accessible, isFalse);
      expect(p.isForwarded, isTrue);
      expect(p.escalationKind, 'UTAMA');
      // Nilai bukan boolean true tidak membuka akses.
      expect(
        RelatedWorkOrder.tryParse({...parent, 'accessible': 'true'})!
            .accessible,
        isFalse,
      );
      expect(
        RelatedWorkOrder.tryParse({...parent, 'accessible': 1})!.accessible,
        isFalse,
      );
      expect(RelatedWorkOrder.tryParse({'id': _wo}), isNull);
    });
  });

  group('B2 identitas target ROW', () {
    Map<String, dynamic> row(Map<String, dynamic> target) => {
      ..._detail(target: {'label': 'PH-001 · Bambu', ...target}),
      'work_type': 'PANGKAS',
      'team_type': 'ROW',
      'status': 'DITUGASKAN',
    };

    test('POHON SPS: ID dikunci dari server, bukan dari label', () {
      final item = WorkOrderItem.fromDetail(
        LiveWorkOrderDetail.fromJson(
          row({
            'type': 'POHON',
            'id_pohon': 'PH-001',
            'tree_origin': 'SPS',
            'report_requires_id_pohon': false,
          }),
        ),
      );
      expect(item.vegetationIdLocked, isTrue);
      expect(item.idPohon, 'PH-001');
      expect(item.treeOriginLabel, 'Pohon data SPS');
      expect(item.vegetationIdRequired, isFalse);
    });

    test('LOKASI: ID POHON wajib', () {
      final item = WorkOrderItem.fromDetail(
        LiveWorkOrderDetail.fromJson(
          row({
            'type': 'LOKASI',
            'id_pohon': null,
            'tree_origin': null,
            'report_requires_id_pohon': true,
          }),
        ),
      );
      expect(item.vegetationIdRequired, isTrue);
      expect(item.vegetationIdLocked, isFalse);
    });

    test('server lama: tidak mengunci dan tidak mewajibkan', () {
      final item = WorkOrderItem.fromDetail(
        LiveWorkOrderDetail.fromJson(row({})),
      );
      expect(item.vegetationIdLocked, isFalse);
      expect(item.vegetationIdRequired, isFalse);
      expect(item.targetType, isNull);
      expect(item.reportRequiresIdPohon, isNull);
    });

    test('pohon internal TL diberi label sumber', () {
      final item = WorkOrderItem.fromDetail(
        LiveWorkOrderDetail.fromJson(
          row({
            'type': 'POHON',
            'id_pohon': 'PH-INT-9',
            'tree_origin': 'INTERNAL',
            'report_requires_id_pohon': false,
          }),
        ),
      );
      expect(item.treeOriginLabel, 'Pohon internal TL');
    });

    test('ID POHON kosong pada POHON tidak dikunci', () {
      final item = WorkOrderItem.fromDetail(
        LiveWorkOrderDetail.fromJson(
          row({
            'type': 'POHON',
            'id_pohon': null,
            'report_requires_id_pohon': false,
          }),
        ),
      );
      expect(item.vegetationIdLocked, isFalse);
    });
  });

  group('B4 kemampuan fitur', () {
    final bootstrap = {
      'features': {
        'incident_reporting': {
          'available': false,
          'role_allowed': true,
          'schema_ready': true,
          'flag_enabled': false,
        },
        'vegetation_observation': {
          'available': true,
          'role_allowed': true,
          'schema_ready': true,
          'flag_enabled': null,
        },
        'field_p0': {
          'available': false,
          'role_allowed': false,
          'schema_ready': true,
          'flag_enabled': false,
        },
        'escalation_kind': {
          'available': false,
          'role_allowed': true,
          'schema_ready': false,
          'flag_enabled': true,
        },
      },
    };

    test('alasan berbeda untuk flag, role, dan skema', () {
      final f = FeatureCapabilities.fromBootstrap(bootstrap);
      expect(f.known, isTrue);
      expect(f.isAvailable(Feature.incidentReporting), isFalse);
      expect(
        f.reasonFor(Feature.incidentReporting),
        contains('belum diaktifkan'),
      );
      expect(f.reasonFor(Feature.fieldP0), contains('role'));
      expect(f.reasonFor(Feature.escalationKind), contains('database'));
      expect(f.isAvailable(Feature.vegetationObservation), isTrue);
      expect(f.reasonFor(Feature.vegetationObservation), isNull);
      expect(
        f[Feature.vegetationObservation]!.flagEnabled,
        isNull,
        reason: 'flag_enabled boleh null',
      );
    });

    test('server lama tanpa blok features: semua boleh dicoba', () {
      final f = FeatureCapabilities.fromBootstrap({'team': {}});
      expect(f.known, isFalse);
      for (final name in Feature.all) {
        expect(f.isAvailable(name), isTrue);
        expect(f.reasonFor(name), isNull);
      }
    });

    test('entri rusak diabaikan, bukan dianggap tidak tersedia', () {
      final f = FeatureCapabilities.fromBootstrap({
        'features': {
          'incident_reporting': {'available': 'no'},
          'field_p0': 'x',
        },
      });
      expect(f.isAvailable(Feature.incidentReporting), isTrue);
      expect(f.isAvailable(Feature.fieldP0), isTrue);
    });
  });

  group('B3 model INSPEKSI', () {
    test('item daftar: tiga hal dipisah', () {
      final item = InspectionSummary.tryParse({
        'id': '01a27ac1-810b-721f-820c-bd7d5ffe764d',
        'code': 'INS-1',
        'visited_at': '2026-10-28T01:00:00+00:00',
        'has_finding': true,
        'finding_count': 3,
        'client_request_id': 'ins-1',
        'submission_status': 'DITERIMA',
        'findings_by_validation_status': {
          'MENUNGGU_VALIDASI': 1,
          'PERLU_KOREKSI': 1,
          'DISETUJUI': 1,
          'DITOLAK': 0,
        },
        'validation_summary': 'PERLU_KOREKSI',
        'findings_with_follow_up': 0,
      })!;
      expect(item.submissionStatus, 'DITERIMA');
      expect(item.byStatus!['PERLU_KOREKSI'], 1);
      expect(validationSummaryLabel(item.validationSummary), 'Perlu koreksi');
      expect(item.findingsWithFollowUp, 0);
    });

    test('SELESAI_DIVALIDASI tidak berarti semua disetujui', () {
      expect(
        validationSummaryHint('SELESAI_DIVALIDASI'),
        contains('tidak berarti'),
      );
      expect(
        validationSummaryLabel('SELESAI_DIVALIDASI'),
        'Selesai divalidasi',
      );
    });

    test('server lama: tanpa info validasi, tidak dikarang', () {
      final item = InspectionSummary.tryParse({
        'id': 'x',
        'code': 'INS-0',
        'visited_at': '2026-10-28T01:00:00+00:00',
        'has_finding': false,
        'finding_count': 0,
      })!;
      expect(item.hasValidationInfo, isFalse);
      expect(item.byStatus, isNull);
    });

    test('detail: catatan koreksi TL dan tindak lanjut per temuan', () {
      final d = InspectionDetail.tryParse({
        'id': 'v1',
        'code': 'INS-1',
        'visited_at': '2026-10-28T01:00:00+00:00',
        'has_finding': true,
        'finding_count': 1,
        'validation_summary': 'PERLU_KOREKSI',
        'findings': [
          {
            'id': 'f1',
            'finding_code': 'POHON_DEKAT',
            'description': 'Temuan 1',
            'asset_label': null,
            'suggested_team_type': 'ROW',
            'photo_count': 0,
            'validation_status': 'PERLU_KOREKSI',
            'validation_label': 'Perlu koreksi',
            'validation_note': 'Lengkapi foto dari sisi jalan',
            'validated_at': null,
            'has_follow_up_work_order': false,
          },
          'rusak',
        ],
      })!;
      expect(d.findings, hasLength(1));
      final f = d.findings.single;
      expect(f.needsCorrection, isTrue);
      expect(f.validationNote, 'Lengkapi foto dari sisi jalan');
      expect(f.hasFollowUp, isFalse);
    });
  });
}
