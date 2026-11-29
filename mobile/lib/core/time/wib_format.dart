/// Format tanggal/jam WIB (UTC+7, tanpa DST) tanpa paket intl.
library;

const _days = ['Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu', 'Minggu'];
const _months = [
  'Jan',
  'Feb',
  'Mar',
  'Apr',
  'Mei',
  'Jun',
  'Jul',
  'Agu',
  'Sep',
  'Okt',
  'Nov',
  'Des',
];

/// Waktu ISO dari API (UTC atau ber-offset) menjadi jam dinding WIB.
DateTime? parseApiTime(String? value) {
  if (value == null || value.isEmpty) return null;
  final parsed = DateTime.tryParse(value);
  if (parsed == null) return null;
  final utc = parsed.toUtc().add(const Duration(hours: 7));
  // Disimpan sebagai DateTime UTC berisi jam WIB agar tidak tergeser zona HP.
  return DateTime.utc(utc.year, utc.month, utc.day, utc.hour, utc.minute);
}

String _two(int n) => n.toString().padLeft(2, '0');

/// `16:00 WIB`
String formatWibTime(DateTime wib) =>
    '${_two(wib.hour)}:${_two(wib.minute)} WIB';

/// `24 Okt · 09:48`
String formatWibDateTime(DateTime wib) =>
    '${wib.day} ${_months[wib.month - 1]} · ${_two(wib.hour)}:${_two(wib.minute)}';

/// `2026-10-24` → `Sabtu, 24 Okt`
String formatDateLabel(String isoDate) {
  final date = DateTime.tryParse(isoDate);
  if (date == null) return isoDate;
  return '${_days[date.weekday - 1]}, ${date.day} ${_months[date.month - 1]}';
}

/// Batas waktu: jam saja bila jatuh di tanggal kerja, selain itu tanggal + jam.
String formatDue(DateTime? due, String? workDate) {
  if (due == null) return '-';
  final sameDay =
      workDate != null &&
      workDate == '${due.year}-${_two(due.month)}-${_two(due.day)}';
  return sameDay ? formatWibTime(due) : '${formatWibDateTime(due)} WIB';
}
