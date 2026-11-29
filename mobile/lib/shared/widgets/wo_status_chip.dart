import 'package:flutter/material.dart';

import 'package:mobile/core/theme/app_colors.dart';
import 'package:mobile/core/theme/app_text.dart';

/// Status WO pada Panduan Gaya. Nilainya mengikuti WorkOrderStatus di backend;
/// "terlambat" bukan status tersimpan, melainkan dihitung dari batas waktu.
enum WoStatus {
  ditugaskan('Ditugaskan', Color(0xFFE3EEFB), Color(0xFF0A4B8F)),
  dikerjakan('Dikerjakan', Color(0xFFFFEDD5), Color(0xFF9A3412)),
  menungguVerifikasi(
    'Menunggu Verifikasi',
    Color(0xFFEDE9FE),
    Color(0xFF5B21B6),
  ),
  rescheduleDiajukan(
    'Reschedule Diajukan',
    Color(0xFFF1F5F9),
    Color(0xFF334155),
  ),
  dijadwalkanUlang('Dijadwalkan Ulang', Color(0xFFE0E7FF), Color(0xFF3730A3)),
  selesai('Selesai', Color(0xFFDCFCE7), Color(0xFF166534)),
  selesaiDiteruskan('Selesai Diteruskan', Color(0xFFCCFBF1), Color(0xFF115E59)),
  dibatalkan('Dibatalkan', Color(0xFFF1F5F9), Color(0xFF64748B)),
  terlambat('Terlambat', Color(0xFFFEE2E2), Color(0xFFB91C1C));

  const WoStatus(this.label, this.background, this.foreground);

  final String label;
  final Color background;
  final Color foreground;

  /// Status dari API (`DITUGASKAN`, dst.). Nilai tak dikenal dianggap ditugaskan.
  static WoStatus fromApi(String value) => switch (value) {
    'DIKERJAKAN' => WoStatus.dikerjakan,
    'MENUNGGU_VERIFIKASI' => WoStatus.menungguVerifikasi,
    'RESCHEDULE_DIAJUKAN' => WoStatus.rescheduleDiajukan,
    'DIJADWALKAN_ULANG' => WoStatus.dijadwalkanUlang,
    'SELESAI' => WoStatus.selesai,
    'SELESAI_DITERUSKAN' => WoStatus.selesaiDiteruskan,
    'DIBATALKAN' => WoStatus.dibatalkan,
    _ => WoStatus.ditugaskan,
  };

  /// WO sudah ditutup (tidak bisa dimulai, dilapor, atau dijadwal ulang).
  bool get isClosed =>
      this == WoStatus.selesai ||
      this == WoStatus.selesaiDiteruskan ||
      this == WoStatus.dibatalkan;

  /// Warna tegas untuk titik riwayat dan cincin nomor urut.
  Color get accent =>
      this == WoStatus.dikerjakan ? AppColors.progressActive : foreground;
}

class WoStatusChip extends StatelessWidget {
  const WoStatusChip(this.status, {super.key});

  final WoStatus status;

  @override
  Widget build(BuildContext context) {
    return Container(
      padding: const EdgeInsets.symmetric(horizontal: 8, vertical: 4),
      decoration: BoxDecoration(
        color: status.background,
        borderRadius: BorderRadius.circular(6),
      ),
      child: Text(
        status.label,
        style: AppText.caption.copyWith(
          fontWeight: FontWeight.w700,
          color: status.foreground,
        ),
      ),
    );
  }
}
