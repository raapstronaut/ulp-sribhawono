import 'package:mobile/core/storage/local_database.dart';
import 'package:mobile/core/storage/outbox_repository.dart';
import 'package:mobile/features/work_orders/data/work_order_actions.dart';
import 'package:mobile/features/work_orders/models/work_order.dart';

/// Versi aturan form pengajuan (spec §4.2). Naikkan bila aturan berubah.
const woRequestFormVersion = 1;

/// Panjang catatan sesuai validator Laravel.
const rescheduleNoteMin = 5;
const escalationNoteMin = 5;
const issueDescriptionMin = 10;
const requestTextMax = 2000;

/// Shift dari `bootstrap.shifts` (`{code, name, time: "08:00–16:00 WIB"}`).
class ShiftOption {
  const ShiftOption({
    required this.code,
    required this.name,
    required this.time,
  });

  static List<ShiftOption> fromBootstrap(Map<String, dynamic> bootstrap) {
    final list = bootstrap['shifts'];
    return [
      for (final s in (list is List ? list : const []))
        if (s is Map && s['code'] != null)
          ShiftOption(
            code: '${s['code']}',
            name: '${s['name'] ?? ''}',
            time: '${s['time'] ?? ''}',
          ),
    ];
  }

  final String code;
  final String name;
  final String time;

  String get label => [
    'Shift $code',
    if (name.isNotEmpty) name,
    if (time.isNotEmpty) time.replaceAll(' WIB', ''),
  ].join(' · ');

  /// Akhir shift (UTC) untuk tanggal operasional [date] (`YYYY-MM-DD`).
  /// Hari operasional mulai 08.00 WIB: shift yang mulai sebelum 08.00
  /// (Shift C 00.00–08.00) jatuh pada tanggal kalender berikutnya. Null
  /// bila jam tidak terbaca.
  DateTime? endUtc(String date) {
    final match = RegExp(r'(\d{1,2}):(\d{2})\s*[–-]\s*(\d{1,2}):(\d{2})')
        .firstMatch(time);
    final day = DateTime.tryParse(date);
    if (match == null || day == null) return null;
    final startHour = int.parse(match.group(1)!);
    final endHour = int.parse(match.group(3)!);
    final endMinute = int.parse(match.group(4)!);
    var startDay = DateTime.utc(day.year, day.month, day.day);
    if (startHour < 8) startDay = startDay.add(const Duration(days: 1));
    var end = startDay.add(Duration(hours: endHour, minutes: endMinute));
    if (endHour <= startHour) end = end.add(const Duration(days: 1));
    // Jam di atas adalah WIB (UTC+7).
    return end.subtract(const Duration(hours: 7));
  }
}

/// Isian reschedule (`POST /work-orders/{id}/reschedules`).
class RescheduleInput {
  const RescheduleInput({
    required this.reasonCode,
    required this.note,
    required this.proposedDate,
    this.proposedShift,
  });

  final String? reasonCode;
  final String note;

  /// `YYYY-MM-DD` (tanggal operasional).
  final String? proposedDate;
  final String? proposedShift;
}

/// Isian limpahan (`POST /work-orders/{id}/escalations`).
class EscalationInput {
  const EscalationInput({
    required this.targetTeam,
    required this.targetWorkType,
    required this.reasonCode,
    required this.note,
    this.kind,
  });

  final String? targetTeam;
  final String? targetWorkType;
  final String? reasonCode;
  final String note;

  /// `UTAMA` atau `INDEPENDEN` (WP-03). Null = TL Teknik menentukan saat
  /// ACC; ini satu-satunya nilai yang aman bila server belum mengaktifkan
  /// jenis limpahan (server menjawab 422 `escalation_kind`).
  final String? kind;
}

/// Jenis limpahan WP-03 yang boleh dipilih petugas.
const escalationKinds = {
  'UTAMA': 'Utama (pekerjaan asal diteruskan, bukan selesai fisik)',
  'INDEPENDEN': 'Independen (pekerjaan asal tetap berjalan)',
};

/// Isian kendala (`POST /work-orders/{id}/issues`).
class IssueInput {
  const IssueInput({required this.issueType, required this.description});

  final String? issueType;
  final String description;
}

/// Validasi lokal yang meniru validator dan `WorkOrderExecutionService`.
/// Galat per field (kunci = nama field API). Server tetap pemeriksa akhir.
abstract final class WoRequestRules {
  static Map<String, String> reschedule(
    RescheduleInput input, {
    required WorkOrderItem item,
    required Set<String> reasonCodes,
    required List<ShiftOption> shifts,
    required DateTime now,
  }) {
    final errors = <String, String>{};
    if (input.reasonCode == null || !reasonCodes.contains(input.reasonCode)) {
      errors['reason_code'] = 'Pilih alasan reschedule dari daftar.';
    }
    final note = input.note.trim();
    if (note.length < rescheduleNoteMin) {
      errors['note'] = 'Catatan reschedule wajib diisi (minimal 5 karakter).';
    } else if (note.length > requestTextMax) {
      errors['note'] = 'Catatan maksimal 2000 karakter.';
    }
    final date = input.proposedDate;
    if (date == null || DateTime.tryParse(date) == null) {
      errors['proposed_work_date'] = 'Pilih tanggal tujuan.';
      return errors;
    }
    if (item.shiftCode != null) {
      final shift = shifts
          .where((s) => s.code == input.proposedShift)
          .firstOrNull;
      if (shift == null) {
        errors['proposed_shift_code'] = 'Pilih shift tujuan.';
      } else {
        final end = shift.endUtc(date);
        if (end != null && !end.isAfter(now.toUtc())) {
          errors['proposed_work_date'] = 'Jadwal tujuan sudah lewat.';
        }
      }
    } else if (date.compareTo(_wibToday(now)) < 0) {
      errors['proposed_work_date'] =
          'Tanggal tujuan tidak boleh sebelum hari ini.';
    }
    return errors;
  }

  static Map<String, String> escalation(
    EscalationInput input, {
    required WorkOrderItem item,
    required Set<String> reasonCodes,
  }) {
    final errors = <String, String>{};
    final targets = escalationTargets(item.teamType);
    final team = input.targetTeam;
    if (team == null || !targets.containsKey(team)) {
      errors['target_team_type'] = 'Pilih tim tujuan (HARSUS atau ROW).';
    } else if (!targets[team]!.contains(input.targetWorkType)) {
      errors['target_work_type'] =
          'Pilih jenis pekerjaan yang sesuai tim tujuan.';
    }
    if (input.reasonCode == null || !reasonCodes.contains(input.reasonCode)) {
      errors['reason_code'] = 'Pilih alasan limpahan dari daftar.';
    }
    if (input.kind != null && !escalationKinds.containsKey(input.kind)) {
      errors['escalation_kind'] = 'Jenis limpahan hanya UTAMA atau INDEPENDEN.';
    }
    final note = input.note.trim();
    if (note.length < escalationNoteMin) {
      errors['note'] = 'Catatan limpahan wajib diisi (minimal 5 karakter).';
    } else if (note.length > requestTextMax) {
      errors['note'] = 'Catatan maksimal 2000 karakter.';
    }
    return errors;
  }

  static Map<String, String> issue(
    IssueInput input, {
    required Set<String> issueTypes,
  }) {
    final errors = <String, String>{};
    if (input.issueType == null || !issueTypes.contains(input.issueType)) {
      errors['issue_type'] = 'Pilih jenis kendala.';
    }
    final text = input.description.trim();
    if (text.length < issueDescriptionMin) {
      errors['description'] = 'Uraikan kendala (minimal 10 karakter).';
    } else if (text.length > requestTextMax) {
      errors['description'] = 'Uraian maksimal 2000 karakter.';
    }
    return errors;
  }

  static String _wibToday(DateTime now) {
    final wib = now.toUtc().add(const Duration(hours: 7));
    return '${wib.year.toString().padLeft(4, '0')}-'
        '${wib.month.toString().padLeft(2, '0')}-'
        '${wib.day.toString().padLeft(2, '0')}';
  }
}

/// Menyimpan pengajuan ke outbox (payload beku + `client_request_id`
/// stabil). Ketiga endpoint idempoten di server, jadi pengiriman ulang
/// dengan kunci yang sama aman. Validasi dilakukan pemanggil
/// ([WoRequestRules]).
class WoRequestSubmitter {
  WoRequestSubmitter(this.local);

  final LocalDatabase local;

  Future<int> reschedule({
    required String ownerKey,
    required WorkOrderItem item,
    required RescheduleInput input,
  }) => _enqueue(
    ownerKey,
    NewSubmission(
      kind: woRescheduleKind,
      path: 'work-orders/${item.id}/reschedules',
      payload: {
        'reason_code': input.reasonCode,
        'note': input.note.trim(),
        'proposed_work_date': input.proposedDate,
        // Server mengabaikan shift untuk WO tanpa shift.
        if (item.shiftCode != null) 'proposed_shift_code': input.proposedShift,
        ...item.revisionFields,
      },
      formVersion: woRequestFormVersion,
      groupKey: woGroupKey(item.id),
    ),
  );

  Future<int> escalation({
    required String ownerKey,
    required WorkOrderItem item,
    required EscalationInput input,
  }) => _enqueue(
    ownerKey,
    NewSubmission(
      kind: woEscalationKind,
      path: 'work-orders/${item.id}/escalations',
      payload: {
        'target_team_type': input.targetTeam,
        'target_work_type': input.targetWorkType,
        'reason_code': input.reasonCode,
        'note': input.note.trim(),
        'escalation_kind': ?input.kind,
        ...item.revisionFields,
      },
      formVersion: woRequestFormVersion,
      groupKey: woGroupKey(item.id),
    ),
  );

  Future<int> issue({
    required String ownerKey,
    required WorkOrderItem item,
    required IssueInput input,
  }) => _enqueue(
    ownerKey,
    NewSubmission(
      kind: woIssueKind,
      path: 'work-orders/${item.id}/issues',
      payload: {
        'issue_type': input.issueType,
        'description': input.description.trim(),
        ...item.revisionFields,
      },
      formVersion: woRequestFormVersion,
      groupKey: woIssueGroupKey(item.id),
    ),
  );

  Future<int> _enqueue(String ownerKey, NewSubmission submission) =>
      OutboxRepository(local, ownerKey).enqueue(submission);
}
