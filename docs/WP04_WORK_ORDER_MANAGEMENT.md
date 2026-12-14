# WP-04 — Admin Work Order Management

Status: **implementasi lokal di `main`, belum di-push.** Migrasi WP-04 `2026_12_15_000001_add_work_order_management_revisions` **belum diterapkan** ke database utama dan menunggu persetujuan terpisah dari Rafi. Selama migrasi belum ada, seluruh perilaku sama dengan sebelum WP-04 (lihat §8).

Dokumen ini mencatat keputusan Rafi dan keputusan teknis pengembang. Dokumen ini **bukan** pengesahan PLN.

## 1. Keputusan Rafi (14 Desember 2026)

1. TL Teknik dapat mengganti target WO sebelum pekerjaan dimulai.
2. Setelah WO dimulai, target tidak dapat diganti.
3. WO yang targetnya diganti pindah ke urutan prioritas terakhir.
4. Penggantian tidak menambah kuota.
5. Target lama dan alasannya tersimpan di riwayat.
6. TL Teknik dapat mengoreksi laporan pekerjaan.
7. Evidence, laporan, foto, dan riwayat lama tidak pernah dihapus atau ditimpa.
8. TL Teknik dapat membuka kembali WO yang sudah selesai.
9. Buka kembali memakai tanggal pilihan Admin.
10. Bila tanggal itu hari ini, pekerjaan langsung tersedia sesuai jadwal yang sah.
11. Buka kembali berada di luar kuota generator.
12. Buka kembali tidak boleh menghitung realisasi dua kali.

"TL Teknik" = akun role `ADMIN` Web Admin (satu-satunya role Web Admin). Akun lapangan mendapat `403`.

## 2. Ganti target

Route: `POST /admin/work-orders/{wo}/ganti-target` (`admin.work-orders.replace-target`). Field: `apkuk_id`, `keypoint_id`, atau `vegetation_id` (+ `vegetation_id_pohon` opsional), dan `reason` (wajib, minimal 5 karakter).

**Syarat WO** (semua wajib; bila gagal → `409 WO_TARGET_LOCKED` / pesan di Web Admin):

- status `DITUGASKAN` atau `DIJADWALKAN_ULANG`;
- `started_at` kosong (belum pernah dimulai);
- siklus kerja 1 (WO yang pernah dibuka kembali sudah pernah dikerjakan);
- belum ada laporan, limpahan, atau kendala dari lapangan;
- bukan WO P0;
- target dapat diganti: tiang APKUK (bukan dari temuan INSPEKSI), aset jaringan HARSUS (`KEYPOINT`), atau pohon ROW (`VEGETASI`). Target yang mengikuti sumber lain (WO asal limpahan, temuan lapangan, P0) tidak dapat diganti.

**Validasi target baru**, memakai aturan yang sama dengan pembuatan WO:

- APKUK: data APKUK ada dan memenuhi syarat (`ApkukCandidateService`), belum punya WO aktif, penyulang sama dengan WO, dan berbeda dari target sekarang. Untuk WO generator (`SYSTEM`), Section tiang baru harus dimiliki Posko WO menurut `SectionPoskoMap` terverifikasi. WO manual tetap mengikuti kontrak WO manual (tanpa syarat wilayah).
- HARSUS: `LocationTargetResolver::keypoint` (penyulang harus cocok) dan kunci unik target aktif.
- ROW: `LocationTargetResolver::vegetation` (ID POHON stabil, penyulang cocok), kunci unik target aktif, dan `RowPointConflictGuard` (satu WO ROW aktif per titik). Kunci target lama dilepas lebih dulu dalam transaksi yang sama agar WO tidak bentrok dengan dirinya sendiri.

**Efek** (satu transaksi, terkunci per baris WO; APKUK juga mengambil kunci kuota shift lalu `ApkukSyncLock` dengan urutan yang sama dengan generator):

- identitas WO (id, kode, status, jadwal, sumber, Posko) tetap;
- baris target diperbarui di tempat; snapshot lengkap target lama dan baru disimpan di `work_order_target_revisions` (append-only) beserta alasan, Admin, dan waktu;
- `work_orders.target_revision` bertambah 1;
- `priority_requeued_at` diisi → WO berada di urutan terakhir;
- log `TARGET_REPLACED` dan `audit_logs`;
- APKUK: entry ledger `TARGET_REPLACEMENT` dengan `counts_toward_routine = false`. Klasifikasi kuota WO tidak berubah karena tanggal, shift, dan sumbernya sama, sehingga kuota rutin tidak bertambah.
- Target lama langsung bebas untuk WO lain.

**Urutan prioritas terakhir** (keputusan teknis): `GET /work-feed` (scope aktif) mengurutkan `due_at`, lalu WO yang belum diganti, lalu WO yang diganti menurut waktu penggantian, lalu kode. Jadi WO pindah ke posisi terakhir di antara WO dengan batas waktu yang sama (shift yang sama). Peringkat generator historis di payload log `CREATED` tidak diubah.

## 3. Koreksi laporan

Route: `POST /admin/work-orders/{wo}/laporan/{report}/koreksi` (`admin.work-orders.reports.correct`). Field: `installed_quantity` (hanya laporan `PEMASANGAN_SELESAI`), `notes`, dan `reason` wajib.

- Koreksi membuat **versi baru** di `work_order_reports`: `report_revision` +1, `supersedes_report_id` menunjuk versi lama, `correction_reason`, dan `corrected_by_user_id`. Status verifikasi, verifikator, GPS, `occurred_at`, `received_at`, siklus, dan revisi target disalin. Personel juga disalin.
- Versi lama **tidak diubah isinya**. Hanya penanda `superseded_at` dan `superseded_by_report_id` yang diisi. Foto tetap melekat pada versi lama dan tetap dapat dibuka.
- Hanya versi berlaku yang dapat dikoreksi. Laporan `MENUNGGU_VERIFIKASI` harus diputuskan lewat Review. Laporan `DITOLAK` tidak dikoreksi; tim mengirim laporan baru. Laporan pada WO `DIBATALKAN` tidak dikoreksi.
- Tanpa perubahan isi → `422`. Status WO tidak berubah.
- Realisasi APKUK dihitung ulang (§5). Log `REPORT_CORRECTED` (sebelum/sesudah) dan `audit_logs`.
- Koreksi tidak menerima foto baru pada WP-04 (keputusan teknis konservatif).
- Web Admin menandai "Kiriman asli", "Koreksi TL Teknik", dan "Digantikan koreksi". Review crew POSKO tidak menghitung personel versi koreksi dua kali.

## 4. Buka kembali

Route: `POST /admin/work-orders/{wo}/buka-kembali` (`admin.work-orders.reopen`). Field: `work_date`, `shift_code` (WO bershift) atau `due_date` opsional (WO berbasis tanggal, bawaan = `work_date`), dan `reason` wajib.

**Syarat** (bila gagal → `409 WO_NOT_REOPENABLE`):

- hanya WO `SELESAI`;
- `SELESAI_DITERUSKAN` dan `DIBATALKAN` **tidak pernah** dibuka kembali, karena belum ada aturan sah;
- WO P0 tidak dibuka kembali, karena kebijakan P0 belum disahkan (ditahan);
- jadwal sah: shift yang sudah berakhir ditolak (`WorkSchedule::forShift`); untuk WO berbasis tanggal, tanggal kerja tidak boleh sebelum hari ini dan target selesai tidak boleh lewat;
- kunci target dapat diaktifkan kembali. Bila tiang atau titik sudah punya WO aktif lain → `409 WO_TARGET_CONFLICT`. ROW juga diperiksa dengan guard titik.

**Efek** (satu transaksi):

- status `SELESAI` → `DITUGASKAN` lewat `WorkOrderLifecycleService::reopen`, satu-satunya jalur keluar dari status terminal;
- `work_cycle` +1 dan `reopened_at` diisi;
- jadwal baru diterapkan; `started_at` dan `completed_at` dikosongkan untuk siklus baru;
- riwayat penyelesaian sebelumnya tersimpan di `work_order_reopens`: status, mulai, selesai, tanggal/shift/batas lama, dan jumlah terpasang lama;
- laporan, foto, dan log siklus lama tidak berubah;
- log `REOPENED` dan `audit_logs`;
- di luar kuota generator: `ApkukShiftQuota::scheduled` menempatkan WO yang dibuka kembali di `outside_quota`, bukan `existing`. Entry ledger `REOPEN` memakai `counts_toward_routine = false`. Bila dibuka kembali ke shift asal generatornya, slot generator asli tetap terhitung sekali dan WO tidak ditampilkan dua kali. Reschedule dari siklus sebelum buka kembali tidak dianggap carry-over siklus baru. Reschedule di siklus baru mengikuti aturan reschedule yang berlaku;
- bila tanggalnya hari ini dan shift masih berjalan, WO langsung tampil di `work-feed` aktif.

## 5. Realisasi tanpa hitung ganda

Realisasi APKUK per WO (`work_order_apkuk_targets.installed_quantity`) = jumlah `installed_quantity` laporan `PEMASANGAN_SELESAI` versi berlaku (belum digantikan koreksi, tidak ditolak) di seluruh siklus. `remaining_quantity` = `max(0, target − realisasi)`.

- Siklus 1 tanpa koreksi: perilaku lama tidak berubah (nilai laporan langsung disalin).
- Buka kembali: siklus lama **tidak dihitung ulang**. Laporan siklus baru menambah realisasi. Contoh: target 3, siklus 1 terpasang 2, siklus 2 terpasang 1 → realisasi 3, sisa 0.
- Koreksi menggantikan versinya sendiri, sehingga satu kiriman dihitung tepat sekali.
- `TEMUAN_SUDAH_LENGKAP` yang disetujui di siklus > 1 mempertahankan realisasi sebelumnya dan menetapkan sisa 0. Di siklus 1 perilakunya tetap seperti sebelumnya (0/0).
- Jumlah WO selesai dihitung per WO, sehingga identitas tunggal tidak terhitung ganda. `completed_at` berpindah ke penyelesaian terakhir; nilai lama ada di `work_order_reopens`.

**Asumsi teknis yang perlu dikonfirmasi Rafi:** `installed_quantity` pada laporan siklus buka kembali berarti jumlah yang dipasang **pada kunjungan itu**, bukan total di tiang. Android perlu menampilkan label yang sesuai.

## 6. Perlindungan kiriman offline (API mobile)

Bagian ini ditujukan untuk tim Android; rinciannya ada di `docs/MOBILE_HANDOVER_WP04.md`.

- `GET /work-feed` dan `GET /work-orders/{id}` menambah field `target_revision`, `work_cycle`, dan `priority_requeued`.
- `start`, `reports`, `reschedules`, `escalations`, dan `issues` menerima `target_revision` dan `work_cycle` opsional. Bila nilai yang dikirim tidak lagi berlaku, server menjawab `409` dengan `errors.code[0]` = `WO_TARGET_CHANGED` atau `WO_CYCLE_CHANGED`, serta `current` berisi `{work_order_id, code, status, target_revision, work_cycle}`.
- Klien lama tanpa revisi: laporan dengan `occurred_at` sebelum penggantian target atau buka kembali juga ditolak dengan kode yang sama.
- Pemeriksaan diulang di bawah kunci baris WO setelah foto diunggah, sehingga penggantian yang terjadi bersamaan tidak lolos.
- Laporan baru menyimpan `work_cycle` dan `target_revision`.
- Idempotensi tetap. Retry identik dengan kunci yang sama menghasilkan replay, termasuk sesudah target diganti atau WO dibuka kembali, karena itu kiriman yang sama. Kunci sama dengan revisi berbeda menghasilkan `422`.
- Kiriman target atau siklus lama **tidak pernah** dicatat sebagai kiriman target atau siklus baru.

## 7. Skema (aditif, tanpa backfill)

- `work_orders`: `target_revision` (default 1), `work_cycle` (default 1), `priority_requeued_at`, `reopened_at`.
- `work_order_target_revisions`: FK WO (restrict), unik `(work_order_id, revision)`, snapshot JSON lama/baru, alasan, Admin.
- `work_order_reopens`: FK WO (restrict), unik `(work_order_id, work_cycle)`, riwayat penyelesaian sebelumnya, jadwal baru, alasan, Admin.
- `work_order_reports`:
  - `work_cycle`, `target_revision`, `report_revision` (default 1);
  - `supersedes_report_id` (FK self, unik);
  - `superseded_by_report_id` (FK self);
  - `superseded_at`, `correction_reason`, `corrected_by_user_id`;
  - index `(work_order_id, work_cycle)`.

Baris lama otomatis bernilai revisi 1 dan siklus 1 lewat default kolom. Di PostgreSQL ≥ 11, penambahan kolom `NOT NULL DEFAULT` konstan hanya mengubah metadata, tanpa rewrite tabel.

**SQL pretend** (`ulp_sribhawono_dev`, tidak dieksekusi): seluruhnya `alter table … add column`, `create table`, `add constraint` (FK/unik/PK), dan satu `create index`. Tidak ada `drop`, `update`, atau `delete`.

**Uji isolasi:** `migrate` → `migrate:rollback --step=1` → `migrate` pada SQLite `:memory:` lulus. `down()` sempat gagal di SQLite karena indeks unik belum di-drop sebelum kolomnya; ini sudah diperbaiki.

## 8. Mode tanpa migrasi

`App\Support\WorkOrderManagementSchema::ready()` memeriksa tabel dan kolom WP-04. Bila belum siap:

- Web Admin merender seperti sebelumnya, tanpa tab "Kelola WO" dan tanpa penanda versi;
- aksi WP-04 menjawab `409` dengan pesan migrasi belum diterapkan;
- API mengirim `target_revision = 1` dan `work_cycle = 1`;
- revisi yang dikirim klien diabaikan;
- urutan feed, kuota, realisasi, dan laporan berperilaku lama.

## 9. Bukti uji

- `tests/Feature/Operations/WorkOrderManagementTest.php` (9 tes) mencakup:
  - otorisasi (akun lapangan `403`);
  - validasi dan konflik target APKUK, HARSUS, dan ROW;
  - riwayat dan snapshot target;
  - urutan prioritas terakhir;
  - kuota tetap;
  - kiriman offline target lama (dengan dan tanpa revisi);
  - idempotensi dan rekonsiliasi;
  - koreksi append-only (foto dan personel tetap, versi berantai);
  - laporan menunggu atau ditolak tidak dikoreksi;
  - buka kembali (jadwal sah, di luar kuota, siklus lama ditolak, realisasi 2 + 1 = 3);
  - penolakan buka kembali untuk WO aktif, `DIBATALKAN`, `SELESAI_DITERUSKAN`, dan bentrok tiang;
  - mode tanpa migrasi.
- Regresi penuh WP-02/WP-03 dijalankan pada konfigurasi pengujian terisolasi (`phpunit.xml`, SQLite `:memory:`); hasilnya ada di laporan akhir WP-04.

## 10. Keputusan terbuka / ditahan

- Makna `installed_quantity` pada siklus buka kembali (per kunjungan vs total di tiang): **Rafi** (§5).
- Buka kembali WO P0, `SELESAI_DITERUSKAN`, dan `DIBATALKAN`: **ditahan** sampai ada aturan.
- Koreksi laporan dengan foto tambahan: belum didukung; perlu keputusan bila dibutuhkan.
- Ganti target WO yang sudah memiliki kendala, laporan, atau limpahan: ditolak (konservatif).
- Pemilih target di Web Admin masih berupa input ID dengan tautan ke daftar kandidat, tanpa redesign.
- Penerapan migrasi WP-04 ke DB utama, DB bersama, atau produksi: **butuh persetujuan terpisah Rafi**.
- Pengesahan PLN atas keputusan [RAFI]: belum ada.
