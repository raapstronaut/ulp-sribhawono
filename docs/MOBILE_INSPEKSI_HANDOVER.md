# Handover Mobile — Pencatatan INSPEKSI

Untuk: anggota tim Flutter yang menggantikan `FeaturePendingTab` pada tab Inspeksi (role INSPEKSI).

Backend sudah siap dan diuji (feature test + smoke HTTP). Tidak ada perubahan backend yang diperlukan untuk versi pertama.

## 1. Alur bisnis

1. Akun tim INSPEKSI login → `GET /bootstrap` → simpan `team`, `personnel`, `penyulangs`, `reference_codes.INSPECTION_FINDING`.
2. Petugas mencatat **kunjungan**: tanpa temuan (wajib catatan) **atau** dengan 1–30 temuan.
3. Setiap temuan masuk **antrean validasi Admin** (`validation_status = MENUNGGU`). Admin ACC/Tolak di Web (*Antrean Temuan ACC*), lalu Admin yang membuat WO tindak lanjut (ROW/HARSUS/POSKO). Aplikasi **tidak** membuat WO.
4. Riwayat: `GET /inspections` (tab *Histori Temuan*).

## 2. Endpoint

Base: `{BASE}/api/v1/mobile`, header `Authorization: Bearer <token>`, `Accept: application/json`. Rate limit 120/menit.

### 2.1 `GET /inspections`
Hanya akun INSPEKSI (lainnya 403). Paginasi 30, terbaru dulu.

```json
{"data": [{"id": "uuid", "code": "INS-…", "visited_at": "2026-12-11T09:10:00+07:00", "has_finding": true, "finding_count": 2}],
 "meta": {"page": 1, "last_page": 1, "server_time": "…"}}
```

### 2.2 `POST /inspections` (multipart/form-data)

| Field | Wajib | Aturan |
|---|---|---|
| `client_request_id` | ya | ≤64 karakter, UUID per kunjungan. Kirim ulang dengan nilai sama → respons kunjungan yang sama (`meta.idempotent_replay=true`), tidak dobel. |
| `penyulang_id` | ya | UUID dari `bootstrap.penyulangs`, harus aktif |
| `section_name` | tidak | ≤255 |
| `visited_at` | ya | ISO-8601 dengan offset; **tidak boleh di masa depan** |
| `summary` | kondisional | **Wajib bila tanpa temuan** (mis. ruas yang diperiksa) |
| `latitude`, `longitude` | ya | GPS perangkat saat kunjungan |
| `gps_accuracy_m` | tidak | 0–100000 |
| `personnel_ids[]` | ya (min. 1) | UUID dari `bootstrap.personnel` (anggota aktif tim sendiri) |
| `personnel_names[]` | tidak | Nama petugas tambahan di luar roster |
| `findings[i][finding_code]` | per temuan | Kode dari `reference_codes.INSPECTION_FINDING` |
| `findings[i][description]` | per temuan | ≥5 karakter |
| `findings[i][keypoint_id]` | tidak | ID keypoint (integer) di penyulang yang sama |
| `findings[i][asset_label]` | tidak | Label bebas bila tanpa keypoint |
| `findings[i][latitude]`, `[longitude]` | kondisional | **Wajib bila tanpa `keypoint_id`** (gunakan GPS perangkat) |
| `findings[i][suggested_team_type]` | tidak | `POSKO` / `HARSUS` / `ROW` |
| `findings[i][apkuk_no_tiang]` + `[apkuk_target_quantity]` | kondisional | Hanya untuk kebutuhan APKUK; wajib berdua, `suggested_team_type=POSKO`, jumlah 1–1000 |
| `findings[i][photos][]` | **ya (min. 1)** | ≤10 foto, `jpg/jpeg/png/webp/heic`, ≤10 MB per foto |

Respons 201:
```json
{"data": {"id": "uuid", "code": "INS-…", "has_finding": true,
  "findings": [{"id": "uuid", "finding_code": "POHON_DEKAT_JTM", "validation_status": "MENUNGGU"}]},
 "meta": {"server_time": "…", "idempotent_replay": false}}
```

Error 422 (`errors.<field>`), contoh pesan untuk ditampilkan apa adanya:
- `summary`: "Kunjungan tanpa temuan wajib diberi catatan singkat…"
- `findings.0.finding_code`: "Pilih jenis temuan dari daftar yang tersedia."
- `findings.0.latitude`: "Setiap temuan wajib memiliki aset atau koordinat lokasi."
- `findings.0.photos`: "Setiap temuan wajib menyertakan minimal satu foto."
- `personnel_ids`: "Pilih minimal satu petugas…" / "Petugas harus anggota aktif tim…"
- `visited_at`: "Waktu kunjungan tidak boleh di masa depan."

## 3. Rancangan layar minimum

1. **Form kunjungan**: penyulang (dropdown), section (teks), waktu (default sekarang), GPS otomatis, multi-pilih petugas, catatan.
2. **Daftar temuan** (opsional, tambah/hapus): jenis temuan, uraian, foto (kamera), GPS temuan (default lokasi saat ambil foto), saran tim, field APKUK bila tim POSKO.
3. **Kirim** dengan `client_request_id` tetap; simpan draf offline dan kirim ulang aman (idempoten).
4. **Histori**: `GET /inspections`.

## 4. Catatan dan celah yang diketahui

- Bila `reference_codes.INSPECTION_FINDING` kosong, tampilkan "Kode jenis temuan belum diatur Admin" dan nonaktifkan tambah temuan; kunjungan tanpa temuan tetap bisa dikirim. Per 10 Des 2026 kode ini **masih kosong** di database dev — Admin perlu mengisinya di *Master Data → Kode Referensi*.
- Belum ada endpoint pencarian keypoint/aset untuk mobile. Versi pertama cukup memakai GPS; `keypoint_id` opsional.
- Status validasi per temuan setelah ACC/Tolak belum dikembalikan oleh `GET /inspections` (hanya jumlah temuan). Bila diperlukan, minta tambahan backend.
- Endpoint `GET /dashboard` khusus POSKO (403 untuk INSPEKSI) — jangan dipanggil dari role INSPEKSI.

## 5. Endpoint & alur minimum seluruh role lapangan

Basis `/api/v1/mobile`, header `Authorization: Bearer <token>`, `Accept: application/json`. Login dibatasi 6/menit, endpoint lain 120/menit. Semua POST memakai `client_request_id` tetap per aksi (kirim ulang aman, `meta.idempotent_replay`). Error 422 berbentuk `errors.<field>`: tampilkan pesannya apa adanya.

### 5.1 Umum (semua role)

| Method | Path | Catatan |
|---|---|---|
| POST | `/auth/login` | `username`, `password`, `device_name` → `data.token`, `data.account` (role, tim) |
| POST | `/auth/logout` | cabut token |
| GET | `/me` | akun aktif |
| GET | `/bootstrap` | data awal: tim, personel, kode referensi, shift |
| GET | `/dashboard` | **khusus POSKO** (role lain 403) |

### 5.2 Work order — POSKO, ROW, HARSUS (dan P0 untuk POSKO)

| Method | Path | Field wajib / aturan |
|---|---|---|
| GET | `/work-feed` | `scope=active\|history\|all`, `status` (kode dipisah koma), `work_date` **atau** `date_from`+`date_to` |
| GET | `/work-orders/{id}` | detail, target (tiang APKUK / keypoint / ID POHON), lampiran |
| GET | `/work-orders/{id}/media/{media}` | unduh foto |
| POST | `/work-orders/{id}/start` | dari DITUGASKAN / DIJADWALKAN_ULANG → DIKERJAKAN |
| POST | `/work-orders/{id}/reports` | multipart: `client_request_id`, `report_type`, `latitude`, `longitude`, `occurred_at` (≤ sekarang+10 mnt), `personnel_ids[]`, `photos_before[]`, `photos_after[]`, `photos_evidence[]`, `notes`, `installed_quantity` |
| POST | `/work-orders/{id}/reschedules` | `client_request_id`, `reason_code` (RESCHEDULE_REASON), `note` ≥5, `proposed_work_date`, `proposed_shift_code` |
| POST | `/work-orders/{id}/escalations` | `client_request_id`, `target_team_type`, `target_work_type`, `reason_code` (ESCALATION_REASON), `note` ≥5 |
| POST | `/work-orders/{id}/issues` | `client_request_id`, `issue_type` (TIDAK_DAPAT_DILAKSANAKAN, LOKASI_TIDAK_SESUAI, DATA_TIDAK_SESUAI, KENDALA_LAPANGAN), `description` ≥10 |

`report_type`: WO APKUK → `PEMASANGAN_SELESAI` (wajib `installed_quantity` 1–1000) atau `TEMUAN_SUDAH_LENGKAP`; WO lain (ROW, HARSUS, P0) → `PEKERJAAN_SELESAI`. Penyelesaian wajib foto BEFORE **dan** AFTER.

Alur minimum per role:
- **POSKO (APKUK):** work-feed → detail → start → reports `PEMASANGAN_SELESAI` (foto before/after, jumlah terpasang, personel shift) → selesai. Bila tidak bisa: reschedules (menunggu ACC Admin) atau escalations ke ROW/HARSUS (WO asal `SELESAI_DITERUSKAN` setelah ACC, WO baru terbit untuk tim tujuan).
- **ROW:** work-feed (WO manual dari master vegetasi, WO dari temuan INSPEKSI yang di-ACC) → start → reports `PEKERJAAN_SELESAI`.
- **HARSUS:** work-feed (WO manual pada keypoint, WO limpahan) → start → reports `PEKERJAAN_SELESAI`.
- **Kode alasan** reschedule/eskalasi divalidasi terhadap `team_type` WO; ambil daftar dari `/bootstrap`. Bila kosong, nonaktifkan tombol dan tampilkan "Kode alasan belum diatur Admin".

### 5.3 PASILA — POSKO

| Method | Path | Field wajib |
|---|---|---|
| GET | `/pasila` | sesi Posko (dibuka Admin per shift) |
| GET | `/pasila/{session}` | section tanggung jawab, temuan, status |
| POST | `/pasila/{session}/findings` | multipart: `client_request_id`, `finding_code` (PASILA_FINDING), `description` ≥5, `latitude`, `longitude` (tidak boleh 0,0), `occurred_at`, `personnel_ids[]` ≥1, `photos[]` ≥1; opsional `section`, `keypoint_id`, `asset_label`, `gps_accuracy_m` |
| POST | `/pasila/{session}/nil-report` | `client_request_id`, `note`, `latitude`, `longitude`, `occurred_at`, `personnel_ids[]` ≥1 |
| POST | `/pasila/{session}/close` | `client_request_id`, `occurred_at`, `personnel_ids[]` ≥1; opsional `note`, koordinat → `meta.warnings` |

Alur: daftar sesi → detail (section) → patroli → temuan (foto+GPS) **atau** laporan nihil → tutup sesi. Rute patroli belum dioptimasi (data jaringan jalan belum ada); tampilkan section saja, jangan menggambar rute.

### 5.4 P0 — POSKO

| Method | Path | Catatan |
|---|---|---|
| GET | `/p0` | filter `work_date`, `shift_code`, `stage`; `meta.summary`, `meta.current_shift` |
| GET | `/p0/{id}` | sumber (sesi/temuan PASILA) + WO P0 |
| GET | `/p0/{id}/media/{media}` | foto temuan sumber |

Alur: Admin menerbitkan P0 dari temuan PASILA → WO `P0` muncul di `/work-feed` → start → reports `PEKERJAAN_SELESAI` → status `MENUNGGU_VERIFIKASI` → Admin verifikasi → `SELESAI`.

### 5.5 Bukti backend (10 Des 2026)

Diuji pada skema PostgreSQL sementara berisi salinan data SPS aktual (skema dihapus setelah uji; data dev tidak berubah): APKUK selesai, guard duplikat, reschedule + ACC, limpahan POSKO→HARSUS, HARSUS manual pada keypoint, ROW manual dari ID POHON, INSPEKSI→ACC→ROW, PASILA→P0→verifikasi, laporan nihil — semua lulus melalui service yang dipakai API. **Ini bukan bukti aplikasi mobile sudah berjalan**; layar mobile belum diuji.

## 6. Menghubungkan Android ke sistem utama (port 8000)

Pemaparan dan pengembangan memakai **sistem development utama**:

- `APP_ENV=local`
- PostgreSQL 127.0.0.1:5432, database `ulp_sribhawono_dev`, skema `public`
- Web Admin `http://127.0.0.1:8000`

Lingkungan gladi (`.env.gladi`, skema `gladi_bersih`, port 8001) **tidak dipakai** untuk pemaparan.

Aplikasi membaca alamat API dari `--dart-define=ULP_API_BASE_URL=…/api/v1/mobile`. Build **rilis** wajib HTTPS, jadi gunakan build **debug**; manifest debug mengizinkan HTTP. Folder `mobile/` tidak perlu diubah.

| Cara | `ULP_API_BASE_URL` | Kebutuhan |
|---|---|---|
| **A. Kabel USB (disarankan)** | `http://127.0.0.1:8000/api/v1/mobile` | Setelah HP tersambung: `adb reverse tcp:8000 tcp:8000` (ulangi bila kabel dilepas). Server tetap `127.0.0.1:8000`; tidak ada port yang dibuka. |
| **B. Emulator Android** | `http://10.0.2.2:8000/api/v1/mobile` | Tidak ada. |
| **C. Wi-Fi yang sama** (bila diizinkan) | `http://<IP-LAN-laptop>:8000/api/v1/mobile`, mis. `http://192.168.1.11:8000/api/v1/mobile` | Server harus dijalankan ulang dengan `--host=0.0.0.0`, ditambah aturan firewall khusus subnet lokal. Lihat di bawah. |

Menjalankan server utama (PowerShell, folder `backend`, **tanpa** `APP_ENV` lain):

```powershell
powershell -ExecutionPolicy Bypass -File backend\scripts\serve-lan.ps1 -BindHost 127.0.0.1   # cara A/B
powershell -ExecutionPolicy Bypass -File backend\scripts\serve-lan.ps1                       # cara C (0.0.0.0:8000)
```

> **Jangan memakai `php artisan serve` untuk uji berfoto di Windows.** `artisan serve` tidak meneruskan `TEMP`/`TMP` ke server anak, sehingga PHP tidak bisa membuat file sementara dan **semua laporan berfoto ditolak 422 "failed to upload"** (terjadi 10/12/2026). `serve-lan.ps1` menjalankan server PHP yang sama dengan folder temp unggahan eksplisit, batas 10 MB/foto, 32 MB/kirim, 30 file. Skrip ini juga menolak jalan bila port sudah dipakai, sehingga hanya ada satu instance. Cek hasilnya di Dashboard Admin → Kesiapan konfigurasi → item **Server: …**. Log konsol skrip mencatat IP klien, jadi IP HP bisa dibaca dari situ untuk membatasi firewall.

Cara C saja (Administrator; hapus setelah pemaparan):

```powershell
ipconfig        # cari IPv4 adaptor Wi-Fi
Set-NetConnectionProfile -InterfaceAlias "Wi-Fi" -NetworkCategory Private
New-NetFirewallRule -DisplayName "ULP API 8000 (LAN)" -Direction Inbound -Protocol TCP -LocalPort 8000 -Action Allow -Profile Private -RemoteAddress LocalSubnet
# server: backend\scripts\serve-lan.ps1 (0.0.0.0:8000)
# sesudah:
Remove-NetFirewallRule -DisplayName "ULP API 8000 (LAN)"
```

`APP_DEBUG=true` di `.env` utama menampilkan detail error. Jangan membuka cara C di jaringan yang tidak dipercaya. Jangan memakai port forwarding router, ngrok, atau tunnel.

**Cek koneksi:**
- Laptop: `curl.exe -s -o NUL -w "%{http_code}" http://127.0.0.1:8000/api/v1/mobile/me -H "Accept: application/json"` harus menghasilkan `401`. Artinya server hidup tetapi belum login.
- HP: buka `http://<alamat>:8000/login` di browser; halaman Login Admin harus tampil.
- Login API:
  ```powershell
  Invoke-RestMethod -Method Post -Uri http://127.0.0.1:8000/api/v1/mobile/auth/login -ContentType application/json -Body '{"username":"posko_pugung","password":"<dari berkas kredensial>","device_name":"cek"}'
  ```
  Respons berisi `data.token` dan `data.account.role`.

**Akun tim (sistem utama):** satu akun per tim:

- POSKO: `posko_jabung` (sudah ada), `posko_pasir_sakti`, `posko_pugung`, `posko_sribhawono`, `posko_tridatu`, `posko_way_jepara`
- ROW: `row_tim_1`, `row_tim_2`
- HARSUS: `harsus`
- INSPEKSI: `inspeksi_tim_1`, `inspeksi_tim_2`, `inspeksi_tim_3`

Admin web: `ADMIN_LOCAL`. Password sementara akun baru ada di `backend/storage/app/private/provisioning/field-accounts-*.csv`. Berkas ini hanya dapat dibaca akun Windows pembuatnya dan di-ignore Git. Bagikan lewat jalur privat, lalu minta Admin mereset password setelah serah terima.

**Kode dropdown:** `/bootstrap` → `reference_codes` berisi kode yang disetujui untuk development. Kode ini adalah konfigurasi sementara, **bukan standar resmi PLN**.
