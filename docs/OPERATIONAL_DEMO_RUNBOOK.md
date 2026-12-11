# Runbook Demo Operasional — ULP Sribhawono

> **Status 10 Des 2026:** pemilik proyek memutuskan demo 11 Desember memakai aplikasi existing dengan data SPS aktual di PostgreSQL lokal (`ulp_sribhawono_dev`). Lingkungan SQLite demo di bawah ini hanya **cadangan untuk testing**, dan pengembangannya dihentikan.

Untuk: tim yang menjalankan demo operasional 11 Desember 2026 di depan pimpinan dan tim lapangan (POSKO, ROW, HARSUS, INSPEKSI).

> Semua data di lingkungan demo adalah **SINTETIS**. Data ditandai `[DEMO]` atau berawalan `DEMO`. Foto bertuliskan "FOTO DEMO SINTETIS / BUKAN DATA LAPANGAN". Tidak ada data demo yang ditulis ke PostgreSQL lokal, Railway, atau Neon.

---

## 1. Menyiapkan lingkungan demo

### 1.1 Isolasi

| Item | Nilai |
|---|---|
| APP_ENV | `demo` (file `backend/.env.demo`, tidak masuk Git) |
| Database | SQLite file `backend/database/demo.sqlite` (di-ignore Git) |
| Media/foto | disk `demo` → `backend/storage/app/demo` (di-ignore Git) |
| Scheduler | **tidak dijalankan**. Jangan menjalankan `schedule:work` atau `schedule:run`. |
| Generator WO APKUK | `APKUK_GENERATOR_ENABLED=false` |
| Advisori vegetasi | `VEGETATION_ROW_PREVIEW_ADVISORY=false` (DT-8 belum terverifikasi) |
| Pembuka PASILA | `PASILA_OPENER_ENABLED=true`, hanya di `.env.demo` |

`demo:prepare` selalu mencetak tabel identitas database. Perintah ini **menolak berjalan** bila salah satu syarat berikut tidak terpenuhi:

- `APP_ENV=demo`.
- Koneksi berupa SQLite dengan path tepat `database/demo.sqlite`.
- `DB_URL`/`DATABASE_URL` kosong.

Perintah ini tidak pernah memakai `migrate:fresh`. Opsi `--rebuild` hanya menghapus file `demo.sqlite` (beserta wal/shm/journal) dan folder media demo, setelah identitasnya terverifikasi.

### 1.2 Langkah (PowerShell, dari folder `backend`)

```powershell
$php = "$env:USERPROFILE\.config\herd\bin\php84\php.exe"
$env:APP_ENV = 'demo'

& $php artisan demo:prepare --check      # hanya verifikasi identitas, tanpa menulis
& $php artisan demo:prepare --rebuild    # bangun ulang data demo segar (disarankan pagi hari demo)
& $php artisan serve --host=127.0.0.1 --port=8010

# selesai demo:
Remove-Item Env:APP_ENV
```

- `demo:prepare` (tanpa opsi) aman dijalankan berulang dan tidak menggandakan data. Bila WO `[DEMO]` sudah ada, WO tidak dibuat ulang.
- `demo:prepare --reset-passwords` menyetel ulang password semua akun demo ke nilai `DEMO_PASSWORD` saat ini.
- Bila `.env.demo` belum ada di mesin presentasi: salin dari mesin yang sudah siap lewat jalur aman (bukan Git atau chat publik). Alternatifnya, buat file baru dengan isi minimum: `APP_ENV=demo`, `APP_KEY` (dari `php artisan key:generate --show`), `DB_CONNECTION=sqlite`, `DB_DATABASE=<path absolut>/backend/database/demo.sqlite`, `MEDIA_DISK=demo`, `PASILA_OPENER_ENABLED=true`, `APKUK_GENERATOR_ENABLED=false`, `POSKO_CREW_ANCHOR_DATE=2026-12-01`, dan `DEMO_PASSWORD=<minimal 12 karakter>`.
- Untuk akses dari HP di jaringan yang sama, jalankan `serve --host=0.0.0.0 --port=8010` dan arahkan base URL aplikasi ke `http://<IP-laptop>:8010/api/v1/mobile`. Gunakan hanya jaringan tertutup.
- **Peringatan foto:** di Windows, `artisan serve` tidak meneruskan `TEMP`/`TMP` ke server anak, sehingga semua laporan berfoto ditolak 422 "failed to upload". Untuk sistem utama gunakan `backend\scripts\serve-lan.ps1` (lihat `docs/MOBILE_INSPEKSI_HANDOVER.md`). Dashboard Admin → Kesiapan konfigurasi → item **Server: folder sementara unggah foto** menunjukkan kondisi ini.

### 1.3 URL

| Layanan | URL |
|---|---|
| Web Admin | `http://127.0.0.1:8010/login` → `/admin/dashboard` |
| Mobile API | `http://127.0.0.1:8010/api/v1/mobile` |

### 1.4 Akun demo

Password **tidak dicantumkan di dokumen ini**. Semua akun memakai nilai `DEMO_PASSWORD` di `backend/.env.demo` lokal. Email akun adalah `<username>@demo.invalid`, yang tidak dapat menerima surat.

| Username | Peran | Tim | Kanal |
|---|---|---|---|
| `demo_admin` | ADMIN | – | Web Admin |
| `demo_posko` | POSKO | DEMO-POSKO-PUGUNG (Posko DEMO PUGUNG) | Android/API |
| `demo_posko_sbw` | POSKO | DEMO-POSKO-SBW (Posko DEMO SRIBHAWONO) | Android/API |
| `demo_row` | ROW | DEMO-ROW-1 | Android/API |
| `demo_harsus` | HARSUS | DEMO-HARSUS-1 | Android/API |
| `demo_inspeksi` | INSPEKSI | DEMO-INSPEKSI-1 | Android/API (lihat catatan di §4) |

Akun lapangan tidak bisa masuk Web Admin, dan `demo_admin` tidak bisa login lewat API mobile. Keduanya sudah diuji.

### 1.5 Isi data demo (setelah `--rebuild`)

| Data | Isi |
|---|---|
| Penyulang | DEMO REOG, DEMO BEDANA |
| Section | LBS DEMO GUNUNG MAS dan LBS DEMO BEDANA → DEMO PUGUNG; REC DEMO BRAJA → DEMO SRIBHAWONO |
| Roster | Tim POSKO dengan 4 regu × 2 petugas (rotasi regu dengan anchor 2026-12-01); ROW, HARSUS, dan INSPEKSI masing-masing 3 petugas |
| APKUK | 10 kandidat `DEMO-APKUK-001..010` (BELUM EKSEKUSI) |
| Aset/keypoint | 3 |
| Vegetasi | 6 pohon, ID POHON `DEMO0001`–`DEMO0006` |
| Inspeksi | `DEMO-INS-001`: 2 temuan menunggu ACC (ROW, HARSUS) dan 1 temuan ROW sudah disetujui |
| WO POSKO (APKUK) | `-0001` DITUGASKAN, `-0002` DIKERJAKAN, `-0003` SELESAI (dengan foto), `-0004` DIKERJAKAN + limpahan ke HARSUS menunggu ACC, `-0005` reschedule diajukan |
| WO ROW | `WO-ROW-…-0001` RABAS DITUGASKAN (DEMO0001), `-0002` PANGKAS SELESAI (DEMO0002) |
| WO HARSUS | `WO-HARSUS-…-0001` PEKERJAAN KHUSUS DITUGASKAN (keypoint) |
| PASILA | Sesi shift berjalan untuk kedua Posko, plus 1 temuan PASILA sintetis di sesi DEMO PUGUNG |

Kode WO memakai tanggal saat seed dijalankan. Karena itu, **jalankan `--rebuild` pada pagi hari demo** agar WO, sesi PASILA, dan regu sesuai dengan shift yang sedang berjalan.

---

## 2. Alur per peran (langkah klik)

Menu Web Admin ada di sidebar kiri: **Dashboard**; **Pekerjaan** (POSKO, ROW, HARSUS, INSPEKSI, Antrean Temuan ACC); **Data**; **Kontrol** (Peta Jaringan, Review & Validasi, Special Case); **Analitik**; **Pengaturan & Admin**.

### 2.1 Admin — gambaran umum
1. Login `demo_admin` → **Dashboard**: ringkasan WO, Posko aktif, dan tautan PASILA.
2. **Pekerjaan → POSKO**: tab **WO APKUK**, **PASILA**, **P0**, dan **Kuota Shift**. Tunjukkan WO dengan status yang berbeda-beda.
3. **Kontrol → Peta Jaringan**: titik aset dan WO demo.

### 2.2 POSKO (APKUK)
1. Admin: **Pekerjaan → POSKO → WO APKUK** → **Buat WO APKUK Manual** (pilih kandidat DEMO-APKUK-006 s.d. 010).
2. Petugas (aplikasi Android, `demo_posko`): **Work Order** → buka WO → **Mulai** → pilih petugas dari regu yang bertugas → **Laporan** dengan foto BEFORE/AFTER. Laporan `PEMASANGAN_SELESAI` tidak memerlukan verifikasi, jadi WO langsung **SELESAI** (aturan existing).
3. Reschedule: WO `-0005` → Admin **Kontrol → Review & Validasi** → tab reschedule → **ACC reschedule** atau **Tolak**.
4. Limpahan: WO `-0004` → **Review & Validasi** → tab limpahan → **Setujui limpahan**. Tindakan ini membuat WO HARSUS anak dan menutup WO sumber sebagai SELESAI_DITERUSKAN. Guard transaksional mencegah limpahan ganda.

### 2.3 INSPEKSI
1. Pencatatan inspeksi: **Pekerjaan → INSPEKSI → Catat/buat inspeksi** (`/admin/inspeksi/create`) → **Simpan inspeksi**. Di aplikasi Android, tab Inspeksi masih *pending* (lihat §4), sehingga pencatatan saat demo dilakukan lewat Web Admin. Backend API `POST /inspections` sudah tersedia.
2. **Pekerjaan → Antrean Temuan ACC**: buka temuan `DEMO-INS-001` → **ACC temuan** / **Tolak temuan**.
3. Pada temuan yang sudah disetujui: **Buat WO dari temuan disetujui** (WO ROW, atau WO POSKO dari INSPEKSI). Selama WO untuk target yang sama masih aktif, penerbitan WO kedua ditolak oleh guard target aktif, sehingga tidak ada WO duplikat. Temuan yang belum di-ACC tidak dapat dijadikan WO.

### 2.4 ROW
1. **Pekerjaan → ROW**: daftar WO ROW (target berupa `POHON:DEMO000x`).
2. **ROW → Perencanaan** → **Pratinjau**: preview kuota 10 WO SYSTEM per tim per hari (read-only, tidak menerbitkan WO).
3. **Buat WO ROW** untuk pohon `DEMO0003`. Membuat WO kedua untuk pohon yang sama selagi WO pertama masih aktif akan ditolak oleh conflict guard.
4. Aplikasi Android (`demo_row`): **Pekerjaan** → WO RABAS → mulai → laporan `PEKERJAAN_SELESAI` → SELESAI.

### 2.5 HARSUS
1. **Pekerjaan → HARSUS**: `WO-HARSUS-…-0001` (DITUGASKAN), plus WO anak hasil limpahan bila §2.2 langkah 4 sudah dijalankan.
2. Aplikasi Android (`demo_harsus`): **Pekerjaan** → mulai → laporan.

### 2.6 PASILA dan P0
1. **Pekerjaan → POSKO → PASILA**: sesi shift DEMO PUGUNG dan DEMO SRIBHAWONO. Buka sesi DEMO PUGUNG; tab **Laporan** menampilkan temuan PASILA sintetis.
2. **Buat P0 dari PASILA** (pada sesi DEMO PUGUNG) → P0 berupa WO POSKO. Persetujuan dan penolakan dilakukan di tab **P0** (ACC/Tolak).
3. Aplikasi Android (`demo_posko`): menu **PASILA** (temuan atau laporan nihil, tutup sesi) dan menu **P0**.
4. HARSUS **bukan** P0. Tidak ada otomasi P0 baru.
5. Bila shift sudah berganti, sesi baru dibuka lewat tombol buka shift di halaman PASILA, atau dengan `demo:prepare` (idempoten).

---

## 3. Skenario demo lengkap (±25 menit)

1. (2') Pembuka: Dashboard Admin; tegaskan bahwa data adalah DEMO sintetis.
2. (5') POSKO: buat WO APKUK → petugas mulai dan melapor dari HP → WO SELESAI → ACC reschedule `-0005`.
3. (4') Limpahan POSKO → HARSUS: setujui limpahan `-0004` → tampilkan WO HARSUS anak.
4. (5') INSPEKSI: catat inspeksi di Web → ACC temuan → Buat WO ROW → tunjukkan penolakan WO duplikat.
5. (4') ROW: Perencanaan/Pratinjau kuota 10 → buat WO pohon → tunjukkan conflict guard.
6. (5') PASILA → P0: temuan PASILA → Buat P0 → tampilkan di aplikasi POSKO.

---

## 4. Status fitur

| Kategori | Fitur |
|---|---|
| **Tersedia** (Web + API, diuji) | Login dan role guard; WO POSKO/APKUK, ROW, dan HARSUS beserta lifecycle; reschedule dan limpahan dengan ACC; antrean ACC temuan INSPEKSI dan pembuatan WO; ROW perencanaan dan pratinjau kuota; PASILA (sesi, temuan, laporan nihil, tutup); P0 dari PASILA dengan ACC/Tolak; peta; audit log |
| **Tersedia di backend, belum di Android** | Pencatatan INSPEKSI dari aplikasi: tab Inspeksi masih `FeaturePendingTab`, sedangkan API `GET/POST /api/v1/mobile/inspections` sudah tersedia. Dashboard POSKO mobile: endpoint `/dashboard` (khusus POSKO) belum dipanggil aplikasi. |
| **Disimulasikan** | Seluruh data dan foto (sintetis `[DEMO]`); status awal WO dibuat oleh `demo:prepare` |
| **Belum siap / sengaja nonaktif** | Ranking risiko vegetasi (DT-8 belum terverifikasi → UNKNOWN; advisori OFF); importer personel SPS/PETUGAS_BOS_RAW (header belum tersedia); generator WO APKUK otomatis dan scheduler (tidak diaktifkan); halaman *Priority Work Orders* ML (flag OFF → 404); training ML |

---

## 5. Hal yang harus diselesaikan sebelum demo

1. **Pagi 11 Desember:** jalankan `demo:prepare --rebuild` lalu `serve`. Login uji `demo_admin` dan satu akun lapangan.
2. **Aplikasi Android:** tim mobile memastikan build mengarah ke base URL demo dan dapat dijangkau dari HP (jaringan yang sama, `--host=0.0.0.0`). Alur Android belum diuji end-to-end oleh tim backend; yang sudah lulus adalah kontrak API-nya.
3. **Gladi bersih** skenario §3 satu kali, kemudian `--rebuild` lagi agar data kembali segar.
4. **INSPEKSI di HP:** demo memakai Web Admin; sampaikan bahwa aplikasi masih dalam pengembangan.
5. Pastikan `DEMO_PASSWORD` dibagikan ke presenter lewat jalur privat, bukan lewat Git atau grup chat.
