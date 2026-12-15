# Runbook aktivasi lokal terkendali untuk UAT (WP-09)

Status 15 Desember 2026: **tidak ada flag yang diaktifkan oleh WP-09.** Dokumen ini adalah rencana. Setiap langkah aktivasi butuh persetujuan Rafi per flag.

## 0. Prasyarat untuk setiap langkah

- Target DB dipastikan sebelum mulai: `APP_ENV=local`, database `ulp_sribhawono_dev`, host `127.0.0.1`. Bukan Neon, bukan gladi, bukan produksi.
- Snapshot semantik dibuat sebelum dan sesudah. Gunakan skrip snapshot read-only yang sama dengan WP-09; tidak ada backup atau restore fisik baru.
- Transaksi uji hanya boleh dibuat bila Rafi menyetujuinya. Catatan WO-nya diawali `UJI INTEGRASI`. Tanpa persetujuan, UAT hanya membaca.
- Ubah satu flag dalam satu waktu, lalu jalankan `php artisan config:clear`. Untuk rollback, kembalikan flag ke `false` lalu jalankan `config:clear` lagi.
- Scheduler (`schedule:work` / cron) **tetap mati** selama UAT lokal.

## 1. Status flag saat ini (`backend/.env` lokal)

| Flag | Default | Nilai lokal | Efek bila `true` |
|---|---|---|---|
| `PASILA_MANUAL_OPENER_ENABLED` | false | **true** (sudah sebelum WP-09, tidak diubah) | Admin dapat membuka sesi PASILA lewat Web. Tidak memengaruhi scheduler maupun CLI. |
| `PASILA_OPENER_ENABLED` | false | false | Opener PASILA via scheduler/CLI. |
| `P0_FIELD_WORKFLOW_ENABLED` | false | false | P0 lapangan dari WO harian/PASILA, P0 tidak selesai menjadi temuan, limpahan berjenis. |
| `INCIDENT_REPORTING_ENABLED` | false | false | POSKO dapat mengirim laporan gangguan dari aplikasi. |
| `ROW_REPORT_VEGETATION_REQUIRED` | false | false | Build aplikasi baru wajib mengisi kondisi dan jarak vegetasi saat laporan ROW. |
| `APKUK_GENERATOR_ENABLED` | false | false | Generator WO POSKO/APKUK per shift. |
| `ROW_GENERATOR_ENABLED` | false | false | Generator ROW harian. |
| `SPS_SYNC_ENABLED` | false | false | Scheduler sync SPS. **Tidak boleh dinyalakan untuk UAT.** |

## 2. Urutan aktivasi yang diusulkan

Urutannya dari risiko rendah ke tinggi. Setiap langkah butuh persetujuan.

1. **Laporan gangguan** (`INCIDENT_REPORTING_ENABLED`).
   - Uji: satu laporan UJI dari akun POSKO uji, lalu pemulihan, validasi TL, dan cek analitik gabungan.
   - Rollback: flag ke `false`. Laporan yang sudah ada tetap terbaca.
2. **P0 lapangan** (`P0_FIELD_WORKFLOW_ENABLED`).
   - Uji: P0 dari satu WO UJI, lalu P0 tidak selesai menjadi temuan, TL menetapkan tindak lanjut, dan limpahan UTAMA/INDEPENDEN.
   - Rollback: flag ke `false`. Halaman kembali ke mode legacy.
3. **Kontrak vegetasi ROW** (`ROW_REPORT_VEGETATION_REQUIRED`).
   - Hanya berlaku untuk build aplikasi yang mengirim versi kontrak baru; build lama tetap diterima.
   - Jarak aman, DT8, dan klasifikasi risiko **tidak** dihitung karena referensi resmi belum ada.
4. **Generator POSKO** (`APKUK_GENERATOR_ENABLED`).
   - Pertama hanya pratinjau (`/admin/kuota-shift`; tombol eksekusi tetap terkunci pengaman aktivasi).
   - Eksekusi nyata ditunda. Pembuktian memakai pilot terisolasi (`InspectionFullGeneratorPilotTest`), bukan DB utama.
5. **Generator ROW** (`ROW_GENERATOR_ENABLED`).
   - Pratinjau `/admin/row/generator`.
   - Dispatch PG hanya lewat engine terisolasi yang menolak DB produksi/remote (`RowPgDispatchIsolatedEngineTest`).
6. **Opener PASILA terjadwal** (`PASILA_OPENER_ENABLED`).
   - Terakhir, karena terkait scheduler. Untuk UAT lokal cukup jalur manual Web yang sudah aktif.

## 3. Yang tidak dilakukan di UAT lokal

- Sync SPS dan apply APKUK.
- Training ML operasional.
- Penerapan alias penyulang usulan.
- Migration baru tanpa izin.
- Perubahan `.env` selain flag yang disetujui.
- Push.
- Deploy.

## 4. Checklist walkthrough browser untuk Rafi

Jalankan server dengan `powershell -ExecutionPolicy Bypass -File backend\scripts\serve-lan.ps1 -BindHost 127.0.0.1`. Jangan pakai `php artisan serve`, karena unggahan foto gagal di Windows.

Login sebagai Admin di `http://127.0.0.1:8000/login`. Dashboard ada di `/admin/dashboard`. Semua langkah membaca saja kecuali ditandai.

1. **Navigasi.**
   - Grup sidebar: Beranda, Pekerjaan Lapangan, Data & Jaringan, Monitoring & Validasi, Analitik & Intelligence, Pengaturan & Admin.
   - Buka `ROW → Buat WO`, `HARSUS → Buat WO`, daftar WO POSKO, kolam kandidat INSPEKSI, dan Observasi vegetasi. Menu induknya harus tetap tersorot.
2. **Dashboard.**
   - Bagian "Antrean TL Teknik" menampilkan angka nyata.
   - Catatan "3 WO uji" terpisah; KPI tidak menghitung ketiganya.
3. **Analitik.** Catatan "WO uji … tidak dihitung" muncul pada periode 10 Desember 2026.
4. **Review & Validasi.** Tab "Reschedule legacy" dan tautan ke antrean P0 ACC, gangguan, dan INSPEKSI.
5. **Data Internal → Kebutuhan APKUK.** Kolom "Status & realisasi" ada (tabel masih kosong di dev).
6. **Buat WO ROW → "Identitas pohon internal TL".** Pastikan sumbernya bisa dipilih. Jangan simpan WO.
7. **Observasi vegetasi.**
   - Cari ID pohon yang ada; form "Catat observasi TL" muncul.
   - ID yang tidak dikenal menampilkan pesan.
   - Jangan simpan tanpa persetujuan transaksi uji.
8. **Peta Jaringan.**
   - Tata letak default tidak berubah.
   - Layer "Aset internal TL" tersedia dan mati secara default.
   - Peta termuat tanpa error memori.
9. **Intelligence Engine.**
   - Readiness menyebut 2 snapshot PIT dan "WO selesai fisik (bukan WO uji)".
   - Uji mundur berlabel retrospektif.
   - Tiap tab menjelaskan filter yang berlaku.
10. **Detail WO.** Sumber target terbaca benar: SPS, INSPEKSI, atau kebutuhan TL.
11. **Ekspor.** Excel unduh; tombol Cetak/PDF memakai dialog cetak browser.

Walkthrough Android (aplikasi lapangan) di luar WP-09 dan belum dibuktikan.
