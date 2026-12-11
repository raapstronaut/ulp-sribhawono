# Handover Mobile — Pencatatan INSPEKSI

Untuk: anggota tim Flutter yang menggantikan `FeaturePendingTab` pada tab Inspeksi (role INSPEKSI).

Backend sudah siap dan diuji (feature test + smoke HTTP). Tambahan Sprint 03 (additive): endpoint rekonsiliasi §2.3.

## 1. Alur bisnis

1. Akun tim INSPEKSI login → `GET /bootstrap` → simpan `team`, `personnel`, `penyulangs`, `reference_codes.INSPECTION_FINDING`.
2. Petugas mencatat **kunjungan**: tanpa temuan (wajib catatan) **atau** dengan 1–30 temuan.
3. Setiap temuan masuk **antrean validasi Admin** (`validation_status = MENUNGGU_VALIDASI`). Admin ACC/Tolak di Web (*Antrean Temuan ACC*), lalu Admin yang membuat WO tindak lanjut (ROW/HARSUS/POSKO). Aplikasi **tidak** membuat WO.
4. Riwayat: `GET /inspections` (tab *Histori Temuan*).

## 2. Endpoint

Base: `{BASE}/api/v1/mobile`, header `Authorization: Bearer <token>`, `Accept: application/json`. Rate limit 120/menit.

### 2.1 `GET /inspections`
Hanya akun INSPEKSI (lainnya 403). Paginasi 30, terbaru dulu.

```json
{"data": [{"id": "uuid", "code": "INS-…", "visited_at": "2026-12-11T02:10:00+00:00", "has_finding": true, "finding_count": 2}],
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
  "findings": [{"id": "uuid", "finding_code": "POHON_DEKAT_JTM", "validation_status": "MENUNGGU_VALIDASI"}]},
 "meta": {"server_time": "…", "idempotent_replay": false}}
```

Error 422 (`errors.<field>`), contoh pesan untuk ditampilkan apa adanya:
- `summary`: "Kunjungan tanpa temuan wajib diberi catatan singkat…"
- `findings.0.finding_code`: "Pilih jenis temuan dari daftar yang tersedia."
- `findings.0.latitude`: "Setiap temuan wajib memiliki aset atau koordinat lokasi."
- `findings.0.photos`: "Setiap temuan wajib menyertakan minimal satu foto."
- `personnel_ids`: "Pilih minimal satu petugas…" / "Petugas harus anggota aktif tim…"
- `visited_at`: "Waktu kunjungan tidak boleh di masa depan."

### 2.3 `GET /inspections/by-client-request-id/{client_request_id}`: rekonsiliasi kiriman

Dipakai bila HP **tidak tahu** apakah `POST /inspections` sudah diterima server. Contohnya: timeout, koneksi putus setelah upload, aplikasi tertutup saat mengirim, atau foto draf hilang/rusak sehingga payload identik tidak bisa dikirim ulang.

Endpoint ini hanya membaca:
- tidak membuat, mengubah, atau menghapus kunjungan/temuan/foto/petugas;
- tidak menjalankan ulang submit;
- tidak mengubah status apa pun.

**1. Method dan URL**

`GET {BASE}/api/v1/mobile/inspections/by-client-request-id/{client_request_id}`

Tanpa body, tanpa multipart, tanpa foto. Sebaiknya URL-encode nilainya (UUID tidak berubah saat di-encode).

**2. Format `client_request_id`**
- Aplikasi membuat **UUID v4** sekali per kunjungan (sama dengan §2.2).
- Sejak commit `6a0df3b` aturan GET **sama dengan POST** (`required|string|max:64`, spasi tepi dibuang). Batas URL: kunci berisi `/` (juga `%2F`) tidak cocok dengan route dan tidak dapat dicari (terverifikasi). Kunci `.`/`..` dapat dinormalisasi oleh klien HTTP, jadi hindari. Format yang direkomendasikan untuk aplikasi: UUID v4. Sebelumnya GET menolak karakter di luar huruf, angka, `.`, `_`, `:`, `-`; perubahan ini hanya melonggarkan, UUID v4 tidak terpengaruh.
- Kosong atau lebih dari 64 karakter → 422. Kunci berisi `/` tidak dapat dibawa di path URL.

**3. Autentikasi dan cakupan**
- Header `Authorization: Bearer <token>`, `Accept: application/json`, dengan token Sanctum dari `POST /auth/login`.
- Hanya akun INSPEKSI yang aktif, terikat tim INSPEKSI yang aktif.
- Cakupannya **tim** login, sama dengan `GET /inspections`: akun lain di tim yang sama dapat melihat kunjungan timnya.
- Server tidak mengenal draf. **Pemisahan draf per akun adalah tanggung jawab aplikasi**: rekonsiliasikan hanya draf milik akun yang sedang login. Jangan menandai draf akun lain sebagai terkirim hanya karena tim yang sama mendapat 200.
- Kunci milik tim lain selalu dijawab 404 yang **identik** dengan kunci yang tidak ada. Server tidak mengungkap keberadaannya.
- Rate limit 120 request/menit (bersama endpoint lain).

**4. Respons 200 (aktual)**

```json
{
  "data": {
    "client_request_id": "7f3c1d2e-4b5a-4c6d-8e9f-0a1b2c3d4e5f",
    "submission_status": "DITERIMA",
    "id": "01a1xxxx-xxxx-xxxx-xxxx-xxxxxxxxxxxx",
    "code": "INS-20261211-0001",
    "visited_at": "2026-12-11T02:10:00+00:00",
    "received_at": "2026-12-11T02:12:41+00:00",
    "has_finding": true,
    "finding_count": 1,
    "findings_by_validation_status": {"MENUNGGU_VALIDASI": 1, "DISETUJUI": 0, "DITOLAK": 0},
    "findings": [
      {"id": "01a1yyyy-...", "finding_code": "POHON_DEKAT", "validation_status": "MENUNGGU_VALIDASI", "photo_count": 2}
    ]
  },
  "meta": {"server_time": "2026-12-11T02:20:00+00:00"}
}
```

Arti field:
- `submission_status`: selalu `DITERIMA`. Kunjungan sudah ter-commit di database server.
- `received_at`: waktu server menyimpan kunjungan.
- `id` dan `code`: sama dengan yang dikembalikan `POST /inspections`.
- `photo_count`: jumlah **record** foto yang tersimpan di database server untuk temuan itu (SHA-256 setiap foto juga tersimpan saat diterima). Ini bukan jaminan bahwa file fisik di storage masih utuh: integritas file hanya dapat dipastikan lewat pemeriksaan storage oleh Admin.
- Kunjungan tanpa temuan: `has_finding=false`, `finding_count=0`, `findings=[]`.

**5. Galat** (envelope sama dengan endpoint lain)

| Status | Kapan | Body |
|---|---|---|
| 401 | Tanpa token / token tidak valid / sudah logout | `{"message": "Unauthenticated."}` |
| 403 | Akun bukan INSPEKSI (POSKO/ROW/HARSUS) | `{"message": "Hanya akun tim INSPEKSI yang dapat mencatat inspeksi."}` |
| 403 | Akun atau tim dinonaktifkan | `{"message": "...", "errors": {"auth": ["..."]}}` |
| 404 | Tidak ada dalam cakupan tim (belum ada, masih diproses, atau milik tim lain) | `{"message": "Kiriman dengan client_request_id ini tidak ditemukan untuk tim Anda."}` |
| 422 | ID kosong atau > 64 karakter | `{"message": "...", "errors": {"client_request_id": ["..."]}}` |
| 429 | Terlalu sering | backoff |

**6. Strategi rekonsiliasi setelah timeout**

1. Kiriman yang hasilnya tidak diketahui ditandai **"Belum pasti"**, bukan "gagal" dan bukan "terkirim".
2. **Bila payload dan foto draf masih utuh:** cara utama tetap mengirim ulang `POST /inspections` dengan `client_request_id` dan isi yang **sama**. Bila sudah tersimpan, server membalas 201 dengan `meta.idempotent_replay=true`.
3. **Bila foto draf hilang/rusak** (atau sebelum mengirim ulang upload besar): panggil endpoint rekonsiliasi ini.
   - 200 → tandai **Terkirim**, simpan `id`/`code`, lalu muat ulang `GET /inspections`.
   - 404 → lanjut ke langkah 7.
4. Jangan pernah mengirim ulang dengan foto pengganti atau isi berbeda memakai kunci yang sama: server menolak dengan 422 `errors.client_request_id`.

**7. Arti 404 dan hasil yang tetap tidak pasti**
- 404 **tidak membuktikan** kiriman gagal. Request pertama bisa masih diunggah atau diproses di server: transaksi baru terlihat setelah commit, dan foto disimpan sebelum commit.
- Ulangi pengecekan dengan batas, misalnya pada 0 s, 5 s, 15 s, 45 s, 2 menit, lalu 5 menit, dengan jitter.
- **Berakhirnya retry yang terbatas bukan bukti gagal.** 404 berulang tidak menjamin request lama tidak akan commit belakangan.
- Tidak adanya POST yang berjalan di HP juga **tidak** membuktikan server sudah selesai memproses. HP bisa sudah memutus koneksi sementara server masih bekerja.
- Selama hasilnya belum pasti:
  - **jangan** membuat `client_request_id` baru secara otomatis;
  - **jangan** menghapus draf;
  - simpan `client_request_id`, waktu simpan, waktu kirim terakhir, dan hasil setiap pengecekan bersama draf.
- Bila payload dan semua foto asli masih utuh: kirim ulang `POST /inspections` dengan kunci **dan** isi yang identik. Server mengembalikan 201: kunjungan baru, atau replay bila request lama ternyata sudah commit.
- Bila payload atau foto asli rusak/hilang dan hasil masih 404: tandai draf **"Perlu pemeriksaan Admin"**. Tampilkan `client_request_id` (dan waktu kirim) agar petugas dapat meminta Admin memeriksa di Web. Aplikasi tidak membuat kunjungan baru sendiri.
  - Kunjungan baru dengan UUID baru hanya boleh dibuat atas keputusan sadar petugas, setelah Admin memastikan kiriman lama memang tidak ada. Jika tidak, ada risiko data ganda.
- 401 → tahan antrean, login ulang dengan akun yang sama, lalu lanjutkan.
- 403 → tahan antrean dan hubungi Admin. Jangan hapus draf.

**8. Foto draf hilang atau rusak**
- Endpoint ini tidak memerlukan foto. Bila 200, kunjungan dan record fotonya sudah diterima server (`photo_count`), jadi draf boleh dibersihkan walau foto lokal sudah hilang.
- Bila belum 200, lihat langkah 7: draf dan metadata tetap disimpan dengan status "Perlu pemeriksaan Admin". Draf jangan dihapus diam-diam, dan jangan mengirim foto pengganti dengan kunci yang sama (server menolak 422).

**9. Kapan draf boleh dihapus**
Hanya setelah salah satu dari ini:
- `POST /inspections` 201 (termasuk `idempotent_replay=true`), atau
- endpoint rekonsiliasi 200 untuk `client_request_id` draf itu.

Draf **tidak boleh** dihapus setelah: 404 (berapa kali pun), 401, 403, 422, 5xx, timeout, retry habis, atau pengguna logout.

**10. Diterima vs tervalidasi**
- `200`/`DITERIMA` hanya berarti kunjungan tersimpan di server. **Bukan** berarti temuan sudah di-ACC Admin.
- Status validasi ada per temuan: `MENUNGGU_VALIDASI`, `DISETUJUI` (ACC), atau `DITOLAK`. Status ini dapat berubah setelah Admin bertindak, dan endpoint ini selalu menampilkan status terkini.
- Kunjungan tanpa temuan tidak punya status validasi.
- WO tindak lanjut tetap dibuat Admin, bukan aplikasi.

**11. Contoh integrasi (pseudo-Dart, tanpa data nyata)**

```dart
Future<SyncResult> reconcile(Draft d) async {
  const delays = [0, 5, 15, 45, 120, 300]; // detik
  for (final s in delays) {
    await Future.delayed(Duration(seconds: s));
    if (outbox.isInFlight(d.clientRequestId)) continue;          // tunggu POST di HP (bukan bukti server selesai)
    final r = await api.get('/inspections/by-client-request-id/${Uri.encodeComponent(d.clientRequestId)}');
    if (r.statusCode == 200) { await drafts.markSent(d, r.data['data']); return SyncResult.sent; }
    if (r.statusCode == 401) return SyncResult.needLogin;          // draf tetap
    if (r.statusCode == 403 || r.statusCode == 422) return SyncResult.needAction;
    // 404, 429, 5xx, timeout → coba lagi, kunci TIDAK diganti
  }
  // Retry habis BUKAN bukti gagal: draf + client_request_id tetap disimpan.
  return d.payloadIntact ? SyncResult.retryPostSameKeySamePayload : SyncResult.needAdminCheck;
}
```

## 3. Rancangan layar minimum

1. **Form kunjungan**: penyulang (dropdown), section (teks), waktu (default sekarang), GPS otomatis, multi-pilih petugas, catatan.
2. **Daftar temuan** (opsional, tambah/hapus): jenis temuan, uraian, foto (kamera), GPS temuan (default lokasi saat ambil foto), saran tim, field APKUK bila tim POSKO.
3. **Kirim** dengan `client_request_id` tetap; simpan draf offline dan kirim ulang aman (idempoten). Hasil tidak pasti → rekonsiliasi §2.3.
4. **Histori**: `GET /inspections`.

## 4. Catatan dan celah yang diketahui

- Bila `reference_codes.INSPECTION_FINDING` kosong, tampilkan "Kode jenis temuan belum diatur Admin" dan nonaktifkan tambah temuan; kunjungan tanpa temuan tetap bisa dikirim. Per 11 Des 2026 database utama berisi 8 kode INSPECTION_FINDING aktif (diverifikasi langsung dan lewat filter bootstrap untuk ketiga akun INSPEKSI).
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
