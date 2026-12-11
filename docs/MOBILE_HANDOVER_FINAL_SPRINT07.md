# Handover Mobile Final — konsolidasi Sprint 03–07

> **Untuk review Rafi. Belum dikirim ke Radit.** Dokumen ini dikirim utuh setelah disetujui, bukan sebagian.
> Menggantikan `MOBILE_HANDOVER_SPRINT05.md`. Bila ada perbedaan, dokumen ini yang berlaku.

Untuk: pengembang Flutter (outbox INSPEKSI, POSKO, ROW, HARSUS).
Cakupan: semua perubahan backend sejak `eeaab9a` yang memengaruhi aplikasi. Dokumen rujukan tetap berlaku: `MOBILE_API_GUIDE.md` (kontrak umum), `MOBILE_INSPEKSI_HANDOVER.md`, `MOBILE_WO_PASILA_RECONCILIATION_HANDOVER.md`.

## 1. Commit backend

| Commit | Isi | Dampak ke aplikasi |
|---|---|---|
| `3ce3fa1` | Health check server, start LAN | Tidak ada perubahan API |
| `f198702` | Fondasi dataset ML (riset) | Tidak ada |
| `e21b6d9` | `GET /inspections/by-client-request-id/{key}` | Endpoint baru (additive) |
| `6a0df3b` | Rekonsiliasi laporan WO dan temuan PASILA; aturan kunci GET = POST | Dua endpoint baru (additive); validasi kunci GET INSPEKSI dilonggarkan |
| `173c07d` | Halaman Admin Rekonsiliasi Kiriman; pesan 422 kunci berbahasa Indonesia; eksperimen ML retrospektif | Teks 422 kunci berubah ke Bahasa Indonesia (struktur sama) |
| `deae83b` | Shadow scoring riset dan capture point-in-time (hanya Web Admin/CLI) | Tidak ada perubahan API |
| Sprint 07 — `feat(ops): add production readiness, backup foundation and security hardening` | Preflight, backup, monitoring (CLI Admin); penguatan login | Batas login per username (§5a). Kontrak lain tidak berubah |

Commit Sprint 07 adalah commit yang memuat dokumen ini; hash-nya disebut di pesan pengantar. Untuk memeriksa: `git log --oneline eeaab9a..origin/main`.

## 2. Tiga endpoint rekonsiliasi

Basis `{BASE}/api/v1/mobile`. Header `Authorization: Bearer <token>` dan `Accept: application/json`. Tanpa body, tanpa foto. Semua hanya membaca data bisnis.

| Kiriman | Endpoint | Siapa |
|---|---|---|
| Kunjungan INSPEKSI | `GET /inspections/by-client-request-id/{key}` | Akun INSPEKSI; hanya kiriman tim sendiri |
| Laporan WO (APKUK, ROW, HARSUS, P0) | `GET /work-orders/{work_order_id}/reports/by-client-request-id/{key}` | Akun yang dapat membuka `GET /work-orders/{id}` |
| Temuan PASILA | `GET /pasila/{pasila_session_id}/findings/by-client-request-id/{key}` | Akun POSKO; sesi Posko timnya |

**Aturan `{key}`:**
- Sama dengan POST yang menyimpannya: wajib, teks, maksimal 64 karakter. Spasi di tepi dibuang.
- Aplikasi sudah membuat UUID v4 (`newClientRequestId()`), jadi tidak perlu perubahan.
- Selalu `Uri.encodeComponent(key)`.
- **Tidak semua kunci yang diterima POST dapat dicari lewat path.** Kunci berisi `/` (juga `%2F`) tidak cocok dengan route dan dijawab 404 (terverifikasi). Kunci `.`/`..` dapat dinormalisasi oleh klien HTTP. UUID v4 tidak terkena keduanya.

**Efek samping:** endpoint ini tidak mengubah kiriman, status, foto, atau audit. Middleware tetap memperbarui `last_used_at` token dan menghitung kuota 120 permintaan/menit per akun. Jangan polling lebih cepat dari jadwal di §6.

## 3. Respons aktual

Ditangkap dari server uji (SQLite, data sintetis). Waktu dari server selalu **UTC** (`+00:00`); tampilkan dalam WIB di aplikasi.

**INSPEKSI 200**
```json
{
  "data": {
    "client_request_id": "3b1f2c4d-5e6f-4a7b-8c9d-0e1f2a3b4c5d",
    "submission_status": "DITERIMA",
    "id": "01a26166-1936-70d1-ab5c-3ce993508de9",
    "code": "INS-20261028-0001",
    "visited_at": "2026-10-28T01:00:00+00:00",
    "received_at": "2026-10-28T02:00:00+00:00",
    "has_finding": true,
    "finding_count": 1,
    "findings_by_validation_status": {"MENUNGGU_VALIDASI": 1, "DISETUJUI": 0, "DITOLAK": 0},
    "findings": [
      {"id": "01a26166-193e-73b4-bb53-7eb59e4ac06f", "finding_code": "POHON_DEKAT", "validation_status": "MENUNGGU_VALIDASI", "photo_count": 2}
    ]
  },
  "meta": {"server_time": "2026-10-28T02:00:00+00:00"}
}
```

**Laporan WO 200** (APKUK; kiriman berisi 1 foto before, 1 after, 1 evidence)
```json
{
  "data": {
    "client_request_id": "7c2e9a10-41d3-4b6e-9f28-5a0b1c2d3e4f",
    "submission_status": "DITERIMA",
    "report_id": "01a26166-1a2b-704b-9917-91e9a014c585",
    "report_type": "PEMASANGAN_SELESAI",
    "verification_status": "TIDAK_PERLU",
    "received_at": "2026-10-28T02:00:00+00:00",
    "photo_counts": {"before": 1, "after": 2, "total": 3},
    "work_order": {"id": "01a26166-19e8-70f7-8016-d8cd4dd32e0c", "code": "WO-APKUK-20261028-0001", "status": "SELESAI", "status_label": "Selesai"}
  },
  "meta": {"server_time": "2026-10-28T02:00:00+00:00"}
}
```
- `photo_counts.after` = `photos_after` + `photos_evidence`, karena server menyimpan evidence sebagai AFTER.
- `verification_status` ≠ status WO. Laporan P0 selesai tetap `MENUNGGU_VERIFIKASI` sampai Admin memverifikasi. WO dihitung selesai hanya bila `work_order.status == "SELESAI"`.

**Temuan PASILA 200** (setelah Admin membuat P0 dari temuan ini)
```json
{
  "data": {
    "client_request_id": "a5d4c3b2-1e0f-4a9b-8c7d-6e5f4a3b2c1d",
    "submission_status": "DITERIMA",
    "finding_id": "01a26166-1a91-7154-a47c-0aed9ca73003",
    "sequence": 1,
    "finding_code": "POHON_DEKAT_JTM",
    "occurred_at": "2026-10-28T01:45:00+00:00",
    "received_at": "2026-10-28T02:00:00+00:00",
    "photo_count": 2,
    "status": "TERCATAT",
    "status_label": "Tercatat",
    "pasila_session": {"id": "01a26166-17ad-70c2-afc1-f23b0db492fb", "code": "PSL-20261028-A-PUGUNG", "status": "DIBUKA"},
    "follow_ups": [
      {"p0_id": "01a26166-1aba-71d9-a5dc-13d829d44f7b", "p0_code": "P0-20261028-A-PUGUNG-01", "stage": "AKTIF", "work_order_id": "01a26166-1abd-71fe-b8d4-fb6821b8014e"}
    ]
  },
  "meta": {"server_time": "2026-10-28T02:00:00+00:00"}
}
```
- `follow_ups` adalah **daftar** (bisa `[]`), urut waktu dibuat. Isinya hanya P0 yang juga terlihat di `GET /p0`. P0 yang menunggu ACC atau ditolak tidak muncul.
- Jangan mengasumsikan paling banyak satu elemen.

## 4. Otorisasi per modul

| Modul | Akun yang boleh | Akun lain |
|---|---|---|
| INSPEKSI | INSPEKSI aktif, kiriman tim sendiri | POSKO/ROW/HARSUS → 403 "Hanya akun tim INSPEKSI yang dapat mencatat inspeksi." |
| Laporan WO | Cakupan sama dengan `GET /work-orders/{id}`: POSKO = WO POSKO Posko-nya; ROW/HARSUS = WO jenis timnya yang belum ditunjuk atau ditunjuk ke tim itu | WO di luar cakupan dan akun INSPEKSI → 404 "WO tidak ditemukan." |
| Temuan PASILA | POSKO aktif, sesi Posko-nya | ROW/HARSUS/INSPEKSI → 403 "Hanya akun tim POSKO yang dapat memakai PASILA." |

Kunci milik tim, WO, atau sesi lain dijawab dengan 404 yang sama seperti kunci yang tidak ada. Respons tidak membocorkan keberadaan data lain.

## 5. Galat

| Status | Body aktual | Tindakan aplikasi |
|---|---|---|
| 401 | `{"message": "Unauthenticated."}` | Tahan antrean, login ulang dengan akun yang sama |
| 403 nonaktif | `{"message": "Akun tidak berhak memakai aplikasi lapangan atau sudah dinonaktifkan.", "errors": {"auth": ["..."]}}` | Tahan antrean, hubungi Admin |
| 403 role | `{"message": "Hanya akun tim ... "}` | Bug aplikasi (endpoint salah untuk role); jangan retry |
| 404 | INSPEKSI `"Kiriman dengan client_request_id ini tidak ditemukan untuk tim Anda."`; WO `"WO tidak ditemukan."` atau `"Laporan dengan client_request_id ini tidak ditemukan pada WO ini."`; PASILA `"Sesi PASILA tidak ditemukan untuk Posko tim ini."` atau `"Temuan dengan client_request_id ini tidak ditemukan pada sesi ini."` | Lihat §6. **Bukan bukti gagal** |
| 422 | `{"message": "...", "errors": {"client_request_id": ["client_request_id maksimal 64 karakter."]}}` | Bug kunci di draf; tandai perlu pemeriksaan |
| 413 | `{"message": "The POST data is too large."}` (`Content-Type: application/json`). Dijawab sebelum autentikasi, sehingga **tidak ada** transaksi yang tercipta | Tampilkan pesan ukuran unggahan terlalu besar; draf, foto, dan kunci tetap, tanpa kunci baru otomatis. Server tidak menyimpan apa pun dari request 413, jadi setelah foto dikompres atau dikurangi, kirim ulang dengan kunci yang sama. Pengecualian: bila kunci itu pernah "Belum pasti" sebelumnya, rekonsiliasikan dulu (§6), karena isi berbeda dengan kunci yang sudah diterima ditolak 422 |
| 429 | `{"message": "Too Many Attempts."}` + header `Retry-After` | Tunggu `Retry-After`, kunci tetap |

### 5a. Login (`POST /auth/login`) — perubahan Sprint 07

| | Sebelum | Sesudah Sprint 07 |
|---|---|---|
| Batas percobaan | 6 per menit per IP | 6 per menit per IP **dan** 10 per menit per username (huruf besar/kecil disamakan) |
| Respons saat batas terlampaui | 429 `{"message": "Too Many Attempts."}` + `Retry-After` | Sama |
| Username tidak ada vs kata sandi salah | 422 `errors.username: ["Username atau kata sandi salah."]` | Sama. Beda waktu respons dikurangi (tidak dijamin identik) |
| Masa berlaku token | Tidak kedaluwarsa | Tidak berubah. `SANCTUM_EXPIRATION` dapat diaktifkan nanti; itu butuh keputusan Rafi dan pemberitahuan ke aplikasi lebih dulu |

Dampak ke aplikasi: tidak ada perubahan kode yang wajib. Aplikasi sudah perlu menangani 429 di login. Tampilkan "Terlalu banyak percobaan, coba lagi setelah N detik" dari header `Retry-After`, dan jangan mengulang login otomatis dalam loop. Banyak HP di belakang satu Wi-Fi (satu IP publik/NAT) tetap terbatas 6 percobaan **gagal maupun berhasil** per menit untuk IP itu, sama seperti sebelumnya.

Token yang sudah ada tetap berlaku. Token dicabut server hanya bila Admin mereset kata sandi atau menonaktifkan akun (sudah berlaku sejak sebelum Sprint 07); setelah itu 401 → login ulang.

Pesan 422 berbahasa Indonesia untuk kunci (`wajib diisi` / `maksimal 64 karakter`) berlaku sejak `173c07d`. Di `6a0df3b` pesan bawaannya masih berbahasa Inggris. Aplikasi sebaiknya membaca `errors.client_request_id`, bukan mencocokkan teks.

## 6. Kiriman yang hasilnya tidak pasti

**Kapan POST dianggap diterima.** Tidak semua 2xx adalah bukti diterima. Kiriman dianggap diterima hanya bila **semua** ini terpenuhi:
- status sesuai kontrak endpoint (201 untuk kiriman baru maupun `meta.idempotent_replay=true`);
- `Content-Type` adalah `application/json`;
- body dapat di-parse sebagai envelope `{"data": {...}, "meta": {...}}`;
- `data` memuat identitas transaksi sesuai endpoint (mis. `id`/`code` INSPEKSI, `report_id` laporan WO, `finding_id` temuan PASILA) dan `client_request_id` sama dengan kunci draf.

Respons yang tidak memenuhi salah satunya (2xx berisi HTML/teks, JSON rusak atau terpotong, envelope tanpa identitas, kunci berbeda) diperlakukan sebagai **"Belum pasti"**, bukan gagal pasti. Draf, foto, dan `client_request_id` asli dipertahankan, lalu penerimaan dipastikan lewat rekonsiliasi (butir 3). Contoh nyata: sebelum perbaikan `serve-lan.ps1` (11 Des 2026), request di atas 32 MB dijawab HTTP 200 berisi warning HTML PHP; sekarang dijawab 413 JSON. Aplikasi tetap harus tahan terhadap respons seperti itu.

1. Timeout, jaringan putus, aplikasi tertutup saat POST, atau respons tidak sah seperti di atas → draf **"Belum pasti"**, bukan gagal dan bukan terkirim. Jangan membuat `client_request_id` baru secara otomatis.
2. **Payload dan semua foto utuh** → kirim ulang POST dengan kunci **dan isi identik**. Server menjawab 201 (kiriman baru atau `meta.idempotent_replay=true`). Ini cara utama.
3. **Foto/payload rusak, hilang, atau upload ulang terlalu berat** → panggil endpoint rekonsiliasi pada 0 s, 5 s, 15 s, 45 s, 2 menit, 5 menit (dengan jitter).
   - 200 → Terkirim; simpan ID; muat ulang daftar/detail.
   - 404, 429, 5xx, timeout → coba lagi di jadwal berikutnya, kunci **tidak** diganti.
4. 404 berulang atau retry habis **bukan bukti gagal**. Request lama bisa commit belakangan. Tidak adanya POST berjalan di HP juga bukan bukti server selesai.
5. Retry habis dan payload rusak → **"Perlu pemeriksaan Admin"**. Tampilkan `client_request_id`, kode WO/sesi, dan waktu kirim terakhir.
6. Kiriman baru dengan UUID baru hanya atas keputusan sadar petugas, setelah Admin memastikan kiriman lama tidak ada. Aplikasi tidak melakukannya otomatis.
7. Jangan pernah mengirim foto pengganti atau isi berbeda dengan kunci lama: server menolak 422 ("client_request_id sudah dipakai untuk permintaan dengan isi berbeda").

## 7. Foto draf hilang atau rusak

- Endpoint rekonsiliasi tidak butuh foto. Bila 200, kiriman dan record fotonya sudah diterima; draf boleh dibersihkan walau foto lokal hilang.
- Angka foto pada respons adalah jumlah **record** foto di database (SHA-256 dicatat saat diterima). Angka itu bukan jaminan file fisik masih ada di storage. Pemeriksaan file dilakukan Admin (§10).
- Bila belum 200: draf dan metadata tetap disimpan, status "Perlu pemeriksaan Admin".

## 8. Kapan draf boleh dihapus

Hanya setelah:
- POST 201, termasuk replay; atau
- rekonsiliasi 200 untuk kunci draf itu, pada akun yang sedang login.

Draf **tidak** dihapus setelah 404 (berapa kali pun), 401, 403, 422, 429, 5xx, timeout, retry habis, atau logout. Draf dipisah per akun; rekonsiliasikan hanya draf akun yang login.

## 9. Perubahan status dan WO pindah tim

- Respons selalu menunjukkan status **saat ini**: status validasi temuan INSPEKSI, `verification_status` laporan, `work_order.status`, status sesi PASILA, dan `stage` P0.
- WO `SELESAI`/`DIBATALKAN` atau sesi PASILA `DITUTUP`: lookup tetap bisa.
- WO dipindah ke tim/Posko lain setelah laporan dikirim: tim lama mendapat 404 "WO tidak ditemukan.", karena akses tidak diperluas untuk histori. Laporan tetap ada di server. Tandai "Perlu pemeriksaan Admin"; Admin dapat melihatnya di Web (§10).
- Limpahan (eskalasi) membuat WO baru untuk tim tujuan. Laporan di WO asal dicari lewat WO asal.

## 10. Pemeriksaan lewat Web Admin

Halaman **Pengaturan & Admin → Rekonsiliasi Kiriman** (`/admin/rekonsiliasi-kiriman`).
- Admin memasukkan `client_request_id` persis. Halaman mencari di INSPEKSI, laporan WO, dan temuan PASILA sekaligus. Kunci unik per jenis, jadi satu kunci bisa muncul di dua jenis.
- Ditampilkan: jenis, ID/kode, akun dan tim pengirim, waktu diterima, status penerimaan, status operasional saat ini, jumlah record foto, dan tautan ke halaman detail. Ada catatan bila WO sudah dipindah ke tim lain, WO sudah berstatus akhir, atau sesi sudah ditutup.
- "Tidak ditemukan" ditulis apa adanya: bukan bukti gagal, dan Admin tidak dapat menjamin request lama tidak commit kemudian.
- Tombol opsional **Periksa keberadaan file foto**: mengecek file fisik ada/hilang/gagal diperiksa, tanpa mengunduh dan tanpa klaim integritas SHA-256.
- Tidak ada tombol ubah, hapus, ACC, atau kirim ulang. Halaman ini hanya untuk membaca.

Yang perlu disebut petugas ke Admin: `client_request_id` dari layar draf, jenis kiriman, dan kode WO/sesi.

## 11. Kode referensi aktif

Database utama dibaca ulang read-only pada 11 Des 2026 (Sprint 07): 24 kode aktif, tidak berubah sejak Sprint 05. Kode masih **USULAN**, belum ditetapkan PLN. Aplikasi wajib membaca kode dari `GET /bootstrap` (`reference_codes`) dan `GET /pasila/{id}` (`finding_codes`), bukan hard-code.

| Kategori | Kode aktif |
|---|---|
| INSPECTION_FINDING (8) | BENDA_ASING, ISOLATOR_BEKAS_FLASHOVER, ISOLATOR_RETAK, KEBUTUHAN_APKUK, KONDUKTOR_KENDOR, PERALATAN_PROTEKSI, TIANG_MIRING_RUSAK, VEGETASI_DEKAT_JTM |
| PASILA_FINDING (6) | BENDA_ASING, ISOLATOR_BEKAS_FLASHOVER, ISOLATOR_RETAK, KONDUKTOR_KENDOR, POHON_DEKAT_JTM, TIANG_MIRING_RUSAK |
| RESCHEDULE_REASON (6) | AKSES_TERHALANG, CUACA, DIALIHKAN_GANGGUAN, IZIN_WARGA_BELUM_ADA, MATERIAL_BELUM_TERSEDIA, MENUNGGU_PEMADAMAN |
| ESCALATION_REASON (4) | BUTUH_ALAT_KHUSUS, BUTUH_PADAM, DI_LUAR_LINGKUP_TIM, VEGETASI_PERLU_ROW |

## 12. Batas unggah: server vs aplikasi

| Lapisan | Batas |
|---|---|
| Validasi aplikasi server (Laravel) | jpg/jpeg/png/webp/heic, maks 10 MB per foto; maks 10 foto per field (`photos_before`, `photos_after`, `photos_evidence`, PASILA `photos` 1–10, INSPEKSI `findings.*.photos`) |
| Server LAN (`serve-lan.ps1`) | `upload_max_filesize=10M`, `post_max_size=32M`, `max_file_uploads=30`; `display_errors=0` sehingga request > 32 MB dijawab **413 JSON** (terverifikasi lewat HTTP pada `/inspections`, `/work-orders/{id}/reports`, `/pasila/{id}/findings`) |
| PHP bawaan (mis. `php artisan serve`) | 2 MB per file, 8 MB per request: foto lebih besar ditolak 422 "gagal diunggah". Request lebih besar dapat dijawab 200 berisi warning HTML bila `display_errors` aktif; jangan dipakai untuk uji |
| Production | Belum ditetapkan |

Aplikasi perlu mengompres foto ke sisi panjang ±1600–2048 px, JPEG kualitas ±80, dan menjaga total satu request di bawah 7 MB sampai batas production pasti. Batas efektif server yang sedang berjalan tampil di Dashboard Admin (item **Server: batas ukuran unggah PHP**).

## 13. Kompatibilitas APK baseline

Dua hal berbeda yang tidak boleh disamakan:

| | Commit | Keterangan |
|---|---|---|
| **APK demo Radit (baseline)** | `e6c9b3d` di `origin/feat/mobile-p0` (10 Des 2026, versi `1.0.0+1`) | Commit ini **tidak** ada di `main` |
| Source mobile di `main` | `356f09d` | Kebetulan ada di repo backend; berbeda 7 berkas dengan baseline (mis. layar INSPEKSI dan tesnya hanya di baseline) |

Status mobile terkini ada di cabang dan perangkat Radit. Dokumen ini tidak menyimpulkan status aplikasi dari working tree backend. Fakta yang diperiksa di source `e6c9b3d`:
- `client_request_id` dibuat sebagai UUID v4 (`Random.secure`, bit versi 4 dan varian diset), sesuai rekomendasi §2.
- Belum ada panggilan ke endpoint `.../by-client-request-id/...`.

Kompatibilitas backend:
- Semua perubahan backend sejak `eeaab9a` bersifat additive. POST, GET lama, envelope, dan kode status tidak berubah.
- Sprint 07: batas login per username ditambahkan (§5a). Bentuk respons tidak berubah.
- Satu perubahan perilaku: lookup INSPEKSI dulu menolak (422) kunci di luar pola huruf/angka/`._:-`; sekarang memakai aturan POST (wajib, teks, maks 64), kecuali batas URL di §2. Ini hanya melonggarkan; UUID v4 tidak terpengaruh.
- `follow_ups` (daftar) adalah satu-satunya bentuk untuk PASILA. Tidak ada field `follow_up` tunggal yang pernah dirilis.
- APK baseline tetap berfungsi tanpa perubahan. Rekonsiliasi baru aktif setelah aplikasi menambah panggilan di §2.

## 14. Checklist uji: API live dan HP Android fisik

Belum ada yang diuji di HP fisik. Backend lulus uji otomatis, tetapi fitur mobile **belum** terbukti berjalan.

**Persiapan**
- [ ] Server dijalankan dengan `backend/scripts/serve-lan.ps1` (bukan `artisan serve`). Cek Dashboard Admin → Kesiapan konfigurasi, semua item Server OK.
- [ ] HP dan laptop di Wi-Fi yang sama. `GET {BASE}/up` dari browser HP → 200.
- [ ] Login akun uji tiap role (kredensial lewat jalur privat, bukan dokumen ini).
- [ ] Transaksi uji ditandai **UJI INTEGRASI** dan dicatat ID-nya. Jangan dicatat sebagai pekerjaan lapangan nyata.

**Per modul (INSPEKSI, laporan WO APKUK/ROW/HARSUS/P0, temuan PASILA)**
- [ ] Kirim normal → 201. Lookup dengan kunci yang sama → 200, ID sama, jumlah foto sesuai.
- [ ] Matikan Wi-Fi tepat setelah tombol kirim → draf "Belum pasti". Nyalakan → POST ulang dengan kunci dan isi sama → 201 `idempotent_replay` atau 201 baru, tanpa duplikat di Web Admin.
- [ ] Hapus foto lokal draf yang sudah diterima server → lookup 200 → draf dibersihkan.
- [ ] Kunci yang belum pernah dikirim → 404 berulang → draf tetap, status "Perlu pemeriksaan Admin", kunci tampil.
- [ ] Logout lalu login ulang → draf tetap ada untuk akun itu.
- [ ] Akun role lain memanggil endpoint → 403/404 sesuai §4, draf tidak terhapus.

**Kasus status**
- [ ] Laporan P0 selesai → lookup menunjukkan `MENUNGGU_VERIFIKASI` sampai Admin memverifikasi.
- [ ] Admin memindah WO ke tim lain → tim lama 404 → Admin menemukan laporan di Rekonsiliasi Kiriman.
- [ ] Sesi PASILA ditutup → lookup temuan tetap 200.
- [ ] Foto 9 MB tunggal → diterima (201) bila total request < 32 MB.
- [ ] Request total > 32 MB → 413 JSON → pesan ukuran unggahan tampil; draf, foto, dan kunci tetap; tidak ada kunci baru otomatis.
- [ ] Respons 2xx yang bukan JSON atau tanpa identitas transaksi (bisa disimulasikan dengan proxy/mock di sisi aplikasi) → draf "Belum pasti" → rekonsiliasi.

**Login**
- [ ] Kata sandi salah 7× dalam satu menit dari satu HP → percobaan ke-7 mendapat 429; aplikasi menampilkan waktu tunggu dari `Retry-After` dan tidak mengulang otomatis.
- [ ] (Hanya akun uji, dengan persetujuan Rafi) Setelah Admin mereset kata sandi akun uji → request berikutnya 401 → aplikasi meminta login ulang tanpa menghapus draf.

**Web Admin**
- [ ] Cari `client_request_id` dari layar draf → jenis dan kode cocok.
- [ ] Periksa keberadaan file foto → jumlah ada/hilang masuk akal.

## 15. Startup server LAN

Dijalankan Rafi di laptop server, dari PowerShell:

```powershell
powershell -ExecutionPolicy Bypass -File backend\scripts\serve-lan.ps1
```

- Port 8000, bind `0.0.0.0`. Skrip menolak jalan bila port 8000 sudah dipakai; hentikan instance lama dulu (hanya satu server).
- Jangan pakai `php artisan serve`: di Windows semua unggah foto gagal 422, dan batas PHP bawaannya 2 MB/foto.
- Skrip mematikan tampilan error PHP ke klien (`display_errors=0`, `display_startup_errors=0`); warning PHP dicatat (`log_errors=1`) ke `backend/storage/logs/php-lan-errors.log` (tidak masuk Git).
- Skrip tidak mengubah `.env`, database, firewall, atau kredensial. Ia mengosongkan `APP_ENV` sisa shell agar `.env` utama berlaku.
- Setelah jalan: buka Dashboard Admin → Kesiapan konfigurasi; item Server harus OK. Lalu `GET {BASE}/up` dari browser HP → 200.
- Log akses (termasuk IP HP) tampil di konsol skrip.

## 16. Konfigurasi jaringan

- **IP LAN wajib dikonfirmasi ulang setiap sesi uji.** Base URL LAN memakai IP laptop server yang **sementara** (DHCP). Verifikasi ulang dengan `ipconfig` setiap kali berada di jaringan yang sama, lalu cek `GET {BASE}/up` dari HP.
- Nilai IP terakhir yang tercatat disimpan di catatan privat Rafi, bukan di dokumen ini.
- Aplikasi harus memakai pengaturan base URL, bukan IP yang ditanam di kode.
- Tidak ada port forwarding atau akses internet publik.
