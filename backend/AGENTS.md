# Panduan pengembangan Backend ULP Sribhawono

Baca terlebih dahulu `../docs/PROJECT_STATUS.md`, `../docs/PRD.md`, dan `../docs/DATA_MODEL.md`. Baseline operasional **v3** lebih baru daripada semua dokumen v2 di histori Git.

- ADMIN memakai Laravel Web, POSKO/HARSUS/INSPEKSI/ROW memakai Android.
- P0 dikerjakan POSKO dan tidak lagi wajib berasal dari PASILA: P0 lapangan (WP-03) dapat lahir dari WO harian (tertaut ke WO asal) atau dari sesi PASILA, di balik flag `P0_FIELD_WORKFLOW_ENABLED` (default mati). Data P0 lama tetap terikat sesinya. HARSUS menerima WO Pekerjaan Khusus.
- Temuan INSPEKSI wajib divalidasi TL Teknik. Temuan rutin masuk kolam kandidat (bukan WO otomatis saat ACC); yang mendesak diterbitkan manual. Jenis kerja ROW (RABAS/PANGKAS/TEBANG) hanya dari pilihan Admin, tidak pernah ditebak dari data vegetasi.
- Akun login mewakili tim; petugas adalah manusia dan dipilih dari roster.
- Jangan mengasumsikan data aset, Section, GIS, foto, kode dropdown atau daftar petugas sudah lengkap.
- Jangan reset PostgreSQL, mengubah migration yang pernah applied, menghapus histori, atau memasukkan contoh sebagai data operasional nyata.
- Pengembangan Web/Admin wajib dilengkapi auth/role guard sebelum produksi.
- Jangan otomatis memasang atau upgrade tool/framework tanpa alasan pengembangan yang jelas; rujuk `composer.json`.
