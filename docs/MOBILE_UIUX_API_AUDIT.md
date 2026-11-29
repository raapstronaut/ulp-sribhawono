# Audit UI/UX dan Kontrak API Mobile (M03)

**Tanggal:** 29 November 2026 · **Branch:** `Radit-jobs`
**Sumber yang dibaca:**
- `PRD.md` v3.0, `DESIGN_BRIEF.md` v3.0, `API_CONTRACT.md` v3.0, `MOBILE_API_GUIDE.md` B3.5
- `backend/routes/api.php`
- Semua controller `App\Http\Controllers\Api\V1\Mobile\*` (validator dan bentuk respons)
- `FieldWorkScope`, middleware `field`
- Kanvas desain mobile (artboard POSKO, plus draf HARSUS, INSPEKSI, ROW)

**Tujuan:** memastikan setiap layar mobile punya endpoint yang benar-benar ada, dan mencatat kebutuhan UI per role yang belum didukung backend.

---

## 1. Ringkasan

1. **POSKO sudah lengkap dari sisi API** untuk alur inti: WO APKUK, laporan, reschedule, PASILA, P0. Kekurangannya ada di mobile (layar belum dibuat), kecuali urutan rute.
2. **INSPEKSI punya API dasar** (catat kunjungan beserta temuan, daftar kunjungan). Tapi belum ada endpoint **area prioritas/rotasi**, padahal itu inti layar Beranda INSPEKSI di desain dan PRD.
3. **HARSUS dan ROW bisa memakai `work-feed` dan `work-orders`.** Tapi API belum mengirim data khusus mereka:
   - HARSUS: kebutuhan pemadaman/alat dan asal limpahan.
   - ROW: paket/rute harian.
4. **Kode dropdown di database Neon kosong** (`reference_codes` = 0 baris). Selama belum diisi Admin lewat Master Data → Kode referensi, aplikasi tidak bisa mengajukan reschedule, mencatat temuan PASILA, maupun mencatat temuan INSPEKSI. Ini **bukan bug**. Sesuai aturan, aplikasi tidak boleh mengarang kode.
5. **Sesuai pemeriksaan kode**, `MOBILE_API_GUIDE.md` cocok dengan route dan validator yang ada. Sebaliknya, **`API_CONTRACT.md` §5 (Inspeksi, ROW, HARSUS) masih berisi rencana lama** dengan path yang tidak ada. Lihat §6.

## 2. Endpoint yang benar-benar ada

Semua endpoint di bawah `{SERVER}/api/v1/mobile`. Selain login, semuanya memakai `auth:sanctum` dan middleware `field` (akun aktif, tim aktif, role sama), dengan batas 120 request/menit. Batas login 6 request/menit.

| # | Method dan path | Role | Body | Dipakai mobile? |
|---|---|---|---|---|
| 1 | `POST /auth/login` | semua tim lapangan | JSON `username`, `password`, `device_name` | ✅ |
| 2 | `POST /auth/logout` | semua | – | ✅ |
| 3 | `GET /me` | semua | – | ✅ (hanya saat login) |
| 4 | `GET /bootstrap` | semua | – | ✅ (tim, shift, roster). Belum dipakai: `personnel`, `reference_codes`, `issue_types` |
| 5 | `GET /work-feed?scope=active\|history&page=` | POSKO, HARSUS, ROW | – | ✅ (halaman 1 saja) |
| 6 | `GET /work-orders/{id}` | pemilik WO | – | ✅ |
| 7 | `POST /work-orders/{id}/start` | pemilik WO | – | ❌ |
| 8 | `POST /work-orders/{id}/reports` | pemilik WO | multipart (lihat §4.1) | ❌ |
| 9 | `POST /work-orders/{id}/reschedules` | pemilik WO | JSON | ❌ |
| 10 | `POST /work-orders/{id}/escalations` | pemilik WO (bukan P0) | JSON | ❌ |
| 11 | `POST /work-orders/{id}/issues` | pemilik WO aktif | JSON | ❌ |
| 12 | `GET /inspections` | INSPEKSI | – | ❌ |
| 13 | `POST /inspections` | INSPEKSI | multipart, temuan bersarang | ❌ |
| 14 | `GET /pasila`, `GET /pasila/{id}` | POSKO | – | ❌ |
| 15 | `POST /pasila/{id}/findings`, `/nil-report`, `/close` | POSKO | multipart / JSON | ❌ |
| 16 | `GET /p0` | POSKO | – | ❌ |

Cakupan data per role (`FieldWorkScope`):
- **POSKO:** hanya WO POSKO milik Posko-nya.
- **HARSUS / ROW:** WO tim sejenis yang belum ditunjuk ke tim lain.
- **INSPEKSI:** tidak menerima WO. `work-feed` selalu kosong.

## 3. Pemetaan halaman ↔ endpoint

Keterangan status desain:
- **Desain ✅** = artboard sudah disetujui.
- **Draf** = artboard draf belum direview.
- **–** = belum didesain.

### Semua role
| Halaman | Kebutuhan API | Endpoint | Desain | Mobile | Catatan |
|---|---|---|---|---|---|
| Login | Autentikasi, cek role | 1, 3, 4 | ✅ | ✅ | Kode sekarang menolak selain POSKO, perlu diubah saat role lain dibangun |
| Akun | Identitas tim, roster, logout | 3, 4, 2 | – | ⚠️ layar pilot | |
| Sinkron | Status antrean lokal | – (lokal) | – | ❌ stub | Murni mobile (SQLite outbox). Server hanya membalas per kiriman. |
| Notifikasi | Pemberitahuan | **tidak ada** | – | ❌ stub | Notifikasi lokal untuk "Perlu Kirim Ulang" bisa tanpa server. Push belum ada (TBD). |

### POSKO
| Halaman | Kebutuhan API | Endpoint | Desain | Mobile |
|---|---|---|---|---|
| Beranda Shift | Identitas tim, shift berjalan, progres 6 WO, tugas berikutnya, ringkasan PASILA & P0 | 4, 5, 14, 16 | ✅ | ✅ WO saja. Kartu PASILA masih stub. |
| Daftar WO APKUK | Work feed | 5 | ✅ | ✅ |
| Detail WO | Detail pekerjaan dan riwayat | 6 | ✅ | ✅ |
| Form Laporan Selesai | Submit laporan (foto, GPS, petugas, jumlah terpasang) | 8 (`PEMASANGAN_SELESAI`), opsional 7 | ✅ (FormSelesai) | ❌ |
| Laporan "Sudah lengkap" | Submit laporan tanpa pemasangan | 8 (`TEMUAN_SUDAH_LENGKAP`) | – (tombol saja) | ❌ |
| Form Reschedule (per WO dan sisa WO) | Alasan, catatan, tanggal dan shift usulan | 9 + `bootstrap.reference_codes.RESCHEDULE_REASON`, `bootstrap.shifts` | – | ❌ |
| PASILA (sesi shift) | Sesi, Section, status patroli | 14 | – | ❌ |
| PASILA: Temuan | Satu temuan per titik (kode, deskripsi, GPS, foto, petugas) | 15 `/findings` + `pasila/{id}.finding_codes`, `.sections` | – | ❌ |
| PASILA: Laporan Nihil | Patroli tanpa temuan | 15 `/nil-report` | – | ❌ |
| PASILA: Tutup sesi | Penutupan dan peringatan | 15 `/close` (tampilkan `meta.warnings`) | – | ❌ |
| P0 | Daftar P0 aktif dan pelaksanaannya | 16 → 6, 8 (`PEKERJAAN_SELESAI`) | – | ❌ |
| Kendala (opsional) | Lapor kendala WO | 11 + `bootstrap.issue_types` | – | ❌ |

### HARSUS
| Halaman | Kebutuhan API | Endpoint | Desain | Mobile |
|---|---|---|---|---|
| Beranda (WO Pekerjaan Khusus) | Work feed PEKERJAAN_KHUSUS | 5 | Draf | ❌ |
| Detail WO khusus | Aset target, kebutuhan pemadaman/alat/keahlian, asal limpahan | 6 | Draf | ❌ |
| Laporan pekerjaan | Submit laporan `PEKERJAAN_SELESAI` (foto BEFORE+AFTER) | 8 | Draf | ❌ |
| Reschedule / limpahan / kendala | | 9, 10, 11 | – | ❌ |

### INSPEKSI
| Halaman | Kebutuhan API | Endpoint | Desain | Mobile |
|---|---|---|---|---|
| Beranda (area prioritas, target 1 temuan/hari) | Ranking dan rotasi area, progres hari ini | **tidak ada** (lihat G3). Progres bisa dihitung dari 12. | Draf | ❌ |
| Kunjungan (dengan temuan atau Tidak Ada Temuan) | Submit kunjungan dan temuan | 13 + `bootstrap.penyulangs`, `reference_codes.INSPECTION_FINDING` | Draf | ❌ |
| Temuan (per titik) | Bagian dari kunjungan | 13 (`findings[]` bersarang, foto per temuan) | Draf | ❌ |
| Riwayat dan status validasi | Daftar kunjungan, status validasi per temuan | 12 (tanpa status per temuan, lihat G5) | Draf | ❌ |

### ROW
| Halaman | Kebutuhan API | Endpoint | Desain | Mobile |
|---|---|---|---|---|
| Beranda (paket/rute harian, filter RABAS/PANGKAS/TEBANG) | Work feed + pengelompokan rute | 5 (filter dari `work_type` di sisi HP). **Paket/rute tidak ada** (G1). | Draf | ❌ |
| Rute / titik | Urutan titik, navigasi Google Maps | 5, 6 (`target.google_maps_url`) | Draf | ❌ |
| Laporan pekerjaan | `PEKERJAAN_SELESAI` (foto sebelum/sesudah) | 8 | Draf | ❌ |

## 4. Detail kontrak tulis yang akan dipakai mobile

Detailnya dari validator di controller. Semua kiriman tulis wajib membawa `client_request_id` yang **dibuat sekali** dan dipakai ulang saat kirim ulang. Satu-satunya pengecualian adalah `start`.

### 4.1 `POST /work-orders/{id}/reports` (multipart)
| Field | Aturan server |
|---|---|
| `report_type` | salah satu `report_types` WO: APKUK = `PEMASANGAN_SELESAI` / `TEMUAN_SUDAH_LENGKAP`, selain itu `PEKERJAAN_SELESAI` |
| `installed_quantity` | 1–1000, wajib untuk `PEMASANGAN_SELESAI` |
| `latitude`, `longitude` | wajib |
| `gps_accuracy_m`, `occurred_at`, `notes` (≤2000) | opsional (`occurred_at` sebaiknya selalu dikirim) |
| `personnel_ids[]` / `personnel_names[]` | minimal satu dari keduanya, maks 20 |
| `photos_before[]`, `photos_after[]`, `photos_evidence[]` | maks 10 per kelompok. Jenis selesai wajib BEFORE dan AFTER. "Sudah lengkap" wajib ≥1 foto. |

### 4.2 `POST /work-orders/{id}/reschedules` (JSON)
`reason_code` (dari `RESCHEDULE_REASON`), `note` (5–2000), `proposed_work_date` (Y-m-d), `proposed_shift_code` (wajib untuk WO bershift). Hasilnya status WO menjadi `RESCHEDULE_DIAJUKAN`, menunggu ACC Admin.

### 4.3 PASILA
- **`/findings`** (multipart): `finding_code`, `description` (5–2000), `section`/`keypoint_id`/`asset_label` opsional, GPS wajib (bukan 0,0), `occurred_at` di dalam jendela shift, `personnel_ids[]` ≥1 (nama manual ditolak), `photos[]` 1–10.
- **`/nil-report`** (JSON): `note` ≥10, GPS, `occurred_at`, `personnel_ids[]`.
- **`/close`** (JSON): `occurred_at`, `personnel_ids[]`. Catatan dan GPS opsional. Hanya bisa setelah server menerima temuan atau laporan nihil.

### 4.4 `POST /inspections` (multipart)
| Field | Aturan server |
|---|---|
| `penyulang_id` | wajib |
| `section_name`, `summary`, `gps_accuracy_m` | opsional |
| `visited_at` | wajib |
| GPS kunjungan | wajib |
| `personnel_ids[]` / `personnel_names[]` | |
| `findings[]` | 0–30 temuan, masing-masing: `finding_code`, `description`, `keypoint_id`/`asset_label`, GPS, `suggested_team_type`, `apkuk_no_tiang`, `apkuk_target_quantity`, `photos[]` (maks 10). |

- `findings` kosong berarti **Tidak Ada Temuan**.
- Respons berisi `findings[].validation_status`.

### 4.5 Batas unggah
Batas PHP bawaan adalah 2 MB per file dan 8 MB per request. Aplikasi wajib **mengompres foto** (sisi panjang ±1600–2048 px, JPEG ±80) dan menjaga satu request tetap di bawah 7 MB. Ini sangat berpengaruh pada laporan dengan 2 kelompok foto dan pada kunjungan inspeksi dengan banyak temuan.

## 5. Kesenjangan (gap)

| # | Kebutuhan (sumber) | Kondisi API | Usulan | Pemilik |
|---|---|---|---|---|
| G1 | Urutan rute 6 WO POSKO (PRD §2) dan paket/rute harian ROW (PRD §5, brief §5) | Tabel `work_orders` tidak punya kolom urutan atau paket, dan feed hanya diurutkan berdasar `due_at` | Tambah `route_order` / `route_group` di generator dan di respons feed. Sementara ini mobile memakai urutan `due_at`. | Backend |
| G2 | HARSUS: aset target, kebutuhan pemadaman/alat/keahlian, asal limpahan (brief §5) | Ringkasan WO tidak berisi `parent_work_order_id`, asal eskalasi, maupun kebutuhan teknis | Tambah blok `origin` (kode WO asal, tim asal, alasan) dan `requirements` di detail WO | Backend |
| G3 | INSPEKSI: urutan area prioritas dengan rotasi, tombol "Lanjut Area Berikutnya" (PRD §4, brief §5) | Tidak ada endpoint area. `API_CONTRACT` menyebut `GET /inspections/areas` tapi endpoint itu tidak dibangun. | Endpoint area rekomendasi untuk akun INSPEKSI. Sementara ini, Beranda INSPEKSI tanpa ranking area. | Backend |
| G4 | Dropdown dari database (brief §6) | `reference_codes` di Neon **kosong** | Admin mengisi lewat Master Data. Mobile menampilkan "Belum ada pilihan, hubungi Admin" dan menonaktifkan tombol kirim. | Admin / data |
| G5 | Status "Menunggu Validasi Admin" per temuan INSPEKSI (brief §5) | `GET /inspections` hanya mengirim `finding_count`, tanpa status per temuan. Tidak ada `GET /inspections/{id}`. | Tambah detail kunjungan atau status per temuan di daftar | Backend |
| G6 | Notifikasi saat login (brief §4) | Tidak ada endpoint notifikasi | Tahap awal cukup notifikasi lokal dari outbox. Push masih TBD. | Keputusan |
| G7 | Status "Terlambat" dan zona waktu | Server mengirim `is_overdue` dan waktu UTC | Sudah ditangani mobile (`wib_format.dart`) | – |
| G8 | Shift berganti saat aplikasi terbuka | `current_shift` hanya ada di `bootstrap` | Mobile memanggil ulang `bootstrap` saat Beranda dimuat ulang. Tanpa perubahan backend. | Mobile |
| G9 | Penyimpanan token dan sesi | Token tidak kedaluwarsa. Guide meminta Android Keystore. | `flutter_secure_storage` | Mobile |
| G10 | Login untuk 4 role dalam satu aplikasi | API melayani semua role. `HttpPoskoAuth` menolak selain POSKO. | Arahkan ke beranda sesuai `account.role` saat role lain dibangun | Mobile |

## 6. Ketidaksesuaian dokumen

| Dokumen | Bagian | Masalah | Yang benar |
|---|---|---|---|
| `API_CONTRACT.md` | §5 | `GET /api/v1/inspections/areas`, `POST /inspections/visits`, `POST /inspections/{id}/findings`, `GET /row/routes`, `GET /harsus/work-orders`, `POST /work-escalations` belum ada | Yang ada: `GET/POST /api/v1/mobile/inspections`, `work-feed`, `POST /work-orders/{id}/escalations`. Bagian ini perlu ditandai **Belum dibangun** seperti §2–§4. |
| `DESIGN_BRIEF.md` | §7 | "Flutter … placeholder role lapangan" | Sudah usang. Kondisi terkini ada di `MOBILE_AUDIT.md`. |
| `MOBILE_API_GUIDE.md` | header | Menyebut branch `feat/admin-web-foundation-v1` (B3.5) | Isinya masih cocok dengan kode di `Radit-jobs`, tapi versi dan branch perlu diperbarui |
| Kode mobile `posko_auth.dart` | penanganan 401 saat login | Guide: kredensial salah → **422** `errors.username` | Tetap aman, karena pesan diambil dari `errors`. Pemetaan 401 untuk login tidak pernah terpakai. |

## 7. Kebutuhan UI per role (ringkas)

| Role | Layar inti | Komponen bersama | Data dropdown dari server |
|---|---|---|---|
| **POSKO** | Beranda Shift, Daftar WO, Detail WO, Laporan Selesai, Sudah Lengkap, Reschedule, PASILA (sesi, temuan, nihil, tutup), P0 | Pemilih petugas (`personnel` + `posko_crews`), pengambil foto BEFORE/AFTER, GPS otomatis, kartu status sinkron, Google Maps | `RESCHEDULE_REASON`, `PASILA_FINDING` (`finding_codes`), `issue_types`, `shifts` |
| **HARSUS** | Beranda WO Khusus, Detail (aset dan kebutuhan), Laporan, Reschedule, Limpahan, Kendala | sama seperti POSKO | `RESCHEDULE_REASON`, `ESCALATION_REASON`, `issue_types` |
| **INSPEKSI** | Beranda (target harian, area), Form Kunjungan (Tidak Ada Temuan / ada temuan), Form Temuan per titik, Riwayat dan status validasi | pemilih penyulang/Section, foto per temuan, GPS per temuan | `INSPECTION_FINDING`, `penyulangs` |
| **ROW** | Beranda paket harian dengan filter RABAS/PANGKAS/TEBANG, Rute per titik, Laporan | sama seperti POSKO + filter jenis | `RESCHEDULE_REASON`, `ESCALATION_REASON`, `issue_types` |

Aturan UX dari brief yang berlaku untuk semua form:
- **Isian otomatis:** waktu, tim, shift, dan konteks WO terisi otomatis. GPS diambil otomatis.
- **Dropdown dari server:** jangan di-hardcode.
- **Catatan:** opsional, kecuali untuk reschedule.
- **Kirim = tersimpan lokal:** 4 status sinkron (Tersimpan, Menunggu, Terkirim, Perlu Kirim Ulang).
- **Tanpa data demo:** gunakan empty state yang jujur.

## 8. Rekomendasi urutan

1. **Mobile, bisa langsung:**
   - Lapisan HTTP bersama dan penyimpanan token (G9).
   - Form Laporan Selesai dan Sudah Lengkap (endpoint 8).
   - Form Reschedule (endpoint 9, setelah G4 diisi).
   - Desain dan layar PASILA & P0 (endpoint 14–16).
2. **Data:** Admin mengisi `reference_codes` (G4). Tanpa ini, reschedule dan temuan tidak bisa diuji.
3. **Backend, didiskusikan dengan tim web:** G1 (urutan rute), G2 (asal dan kebutuhan WO HARSUS), G3 (area INSPEKSI), G5 (status temuan).
4. **Role lain:** INSPEKSI dulu (API paling siap), lalu HARSUS dan ROW setelah G1/G2.
