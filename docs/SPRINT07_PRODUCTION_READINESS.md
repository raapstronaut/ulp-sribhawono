# Sprint 07 — Fondasi Kesiapan Produksi

> Untuk review Rafi. Final review checkpoint Sprint 07 sudah diterapkan (§7). Semua hasil di bawah berasal dari server lokal
> (`APP_ENV=local`, PostgreSQL `ulp_sribhawono_dev`, schema `public`) pada 11 Des 2026, kecuali disebut lain.
> Tidak ada akses ke production, Neon, atau akun cloud.

## 1. Ringkasan status

| Area | Status | Bukti |
|---|---|---|
| Preflight produksi | Alat siap; lokal PASS 16 · **FAIL 1** (pg_dump 17 vs server 18) · UNVERIFIED 5 · N/A 6 | `ops:preflight` |
| Backup DB + media | Alat siap; **belum ada backup fisik**, sesuai larangan. Dengan `.env` saat ini backup ditolak karena versi pg_dump | Tes sintetis + dry-run `ops:backup` |
| Recovery | **Belum teruji.** Restore rehearsal butuh DB terisolasi dan persetujuan Rafi | Tidak dijalankan |
| Keamanan mobile login | Diperkuat (batas per username, beda waktu respons dikurangi) | Tes `MobileApiSecurityTest` |
| Monitoring sinkronisasi | Alat siap; ketiga sumber **POSSIBLY_STALE** (terakhir 30 Nov 2026), scheduler **UNVERIFIED** | `ops:sync-status` |
| Handover mobile final | Disiapkan: `docs/MOBILE_HANDOVER_FINAL_SPRINT07.md`. **Belum dikirim ke Radit** | — |

Status PASS hanya berarti konfigurasi lokal memenuhi syarat. Itu bukan bukti layanan produksi tersedia. `production_ready` hanya `true` bila dijalankan di produksi tanpa FAIL **dan** tanpa UNVERIFIED. Exit code 0 berarti "tidak ada FAIL", bukan "siap produksi"; pakai `--strict` agar UNVERIFIED juga menghasilkan exit 1.

## 2. Preflight produksi — `php artisan ops:preflight [--json]`

Baca saja. Tidak mencetak `APP_KEY`, password, token, atau URL database. Exit code 1 bila ada FAIL (dengan `--strict` juga bila ada UNVERIFIED).

- Status: **PASS**, **FAIL**, **UNVERIFIED** (tidak dapat dibuktikan dari dalam aplikasi), **NOT_APPLICABLE** (syarat khusus produksi, dilewati di lokal).
- Setiap pemeriksaan diberi cakupan: `config`, `cli` (proses PHP CLI yang menjalankan preflight; proses web server dapat berbeda), `service`, atau `external`.
- Cakupan 28 pemeriksaan:
  - aplikasi: APP_ENV/APP_DEBUG, APP_KEY, APP_URL/HTTPS, TLS, trusted proxies;
  - database: koneksi, driver pgsql, sslmode, migration;
  - PHP (proses CLI): ekstensi, batas unggah, folder temp; proses web server: UNVERIFIED, dilihat di Dashboard Admin;
  - media: dapat ditulisi, tidak publik, ketahanan;
  - sesi (driver `database` tanpa tabel sesi = FAIL), cookie, cache, queue, jadwal, runner scheduler;
  - aset Vite: manifest harus JSON sah, memuat entri layout (`resources/css/app.css`, `resources/js/app.js`), dan semua berkas yang dirujuk ada;
  - alat backup: versi mayor pg_dump harus >= server;
  - guard: generator APKUK, pembuka PASILA otomatis, strategi P0;
  - level log.
- Hasil lokal, FAIL: alat backup (pg_dump di PATH 17.12, server 18.7).
- Hasil lokal, UNVERIFIED:
  - TLS di depan aplikasi: di luar aplikasi;
  - trusted proxies `*`;
  - proses PHP web server (dilihat di Dashboard);
  - antrean: aplikasi belum mengirim job;
  - runner scheduler: tidak ada heartbeat.
- Hasil lokal, N/A: APP_ENV/DEBUG, APP_URL, sslmode DB, ketahanan media, cookie secure, level log. Semuanya menjadi FAIL bila `APP_ENV=production` dan nilainya belum diubah (terverifikasi di tes).

**Perubahan pendukung:**
- Trusted proxies kini dapat dikonfigurasi lewat `TRUSTED_PROXIES` (`config/app.php`, middleware `TrustConfiguredProxies`).
- Bawaan tetap `*`, jadi perilaku lokal dan LAN tidak berubah.
- Di produksi isi dengan IP reverse proxy. Bila tidak, klien dapat memalsukan `X-Forwarded-For`, sehingga batas login per IP dapat dilewati.

## 3. Backup dan recovery

| Command | Fungsi |
|---|---|
| `ops:media-audit [--hash]` | Inventaris media privat ketiga modul (WO, INSPEKSI, PASILA) vs file fisik. Status: OK, MISSING, SIZE_MISMATCH, HASH_MISMATCH, NO_DB_HASH, UNREADABLE. Baca saja |
| `ops:backup` | **Dry-run bawaan.** Menulis hanya dengan `--execute --confirm-database=<nama DB aktif>` |
| `ops:backup-verify {backup_id}` | Memeriksa manifest, dump, indeks media, dan setiap salinan media terhadap SHA-256 |

**Isi satu backup** (`storage/app/private/backups/bkp-<UTC>-<rand>/`, atau `BACKUP_ROOT`):
- `database.dump`: `pg_dump` format custom, `--no-owner --no-privileges --no-password`. Password hanya lewat env `PGPASSWORD`, tidak di argumen. Galat proses tidak diteruskan apa adanya. Versi pg_dump diperiksa lebih dulu; backup ditolak bila versi mayornya lebih lama dari server.
- `media/<disk>/<path>`: salinan semua file media yang tercatat di database. Hanya disk di `BACKUP_MEDIA_DISKS` (bawaan: `MEDIA_DISK`) dan path relatif tanpa traversal yang dibaca. Salinan diperiksa ukurannya terhadap sumber; salinan parsial dihapus dan dicatat UNREADABLE.
- `media-index.csv`: indeks media dari snapshot read-only.
- `manifest.json` dan `manifest.sha256`: berisi `status`, `consistency.atomic: false`, dan `restore_verified: false`. `COMPLETE` hanya bila **setiap** media tersalin dan cocok dengan ukuran dan SHA-256 di DB. Selain itu `INCOMPLETE_MEDIA` (MISSING, UNREADABLE, SIZE_MISMATCH, HASH_MISMATCH, NO_DB_HASH, DISK_NOT_ALLOWED, UNSAFE_PATH), dan command keluar dengan exit 1.
- Folder ditulis sebagai `.tmp-*` lalu di-rename. Backup setengah jadi tidak pernah tampak lengkap.

**Batas yang jujur:**
- Dump DB (`pg_dump`, satu snapshot) dan indeks media (snapshot read-only terpisah) **tidak atomik satu sama lain**. Media yang diunggah di antara keduanya bisa tercatat di indeks tanpa ada di dump, atau sebaliknya. Jalankan backup saat lalu lintas unggah rendah.
- `ops:backup-verify` membuktikan backup utuh sejak ditulis: hash manifest, ID folder, ukuran dan hash dump, header dan baris indeks, kesesuaian status manifest dengan indeks, serta ukuran dan hash setiap salinan. Artefak rusak menghasilkan kode masalah, bukan exception. Itu **bukan** bukti backup dapat dipulihkan.
- Isi `database.dump` tidak divalidasi selain hash dan ukurannya (tidak ada `pg_restore --list`).
- Retensi: simpan 7 harian, 4 mingguan, 6 bulanan. Ini **USULAN**; command hanya menampilkan rencana dan tidak menghapus apa pun.
- Lokasi bawaan berada di disk yang sama dengan aplikasi. Backup di host yang sama tidak melindungi dari kehilangan host.

**Hasil lokal:**
- Media 0 catatan.
- Dry-run backup: tidak ada yang ditulis.
- Tes sintetis: media OK, hilang, dan rusak terdeteksi. Manifest, dump, atau media yang dirusak terdeteksi. Backup bersih lolos verifikasi.

**Versi PostgreSQL (diperiksa 11 Des 2026):** server 18.7. `pg_dump`/`pg_restore` di PATH berasal dari instalasi PostgreSQL 17 (17.12) dan **tidak dapat** men-dump server 18. Biner 18.7 sudah ada di folder instalasi PostgreSQL 18 (layanan `postgresql-x64-18`); tidak perlu instalasi. Keputusan: isi `BACKUP_PG_DUMP` dengan path lengkap biner 18 di `.env` server (belum diubah). Di produksi, versi client harus disamakan dengan server penyedia.

**Belum dilakukan (blocker, butuh persetujuan Rafi):**
1. Restore rehearsal ke database **terpisah** (bukan `ulp_sribhawono_dev`, bukan production). Sprint ini dilarang membuat database baru, jadi recovery **belum teruji**.
2. Penetapan lokasi backup off-host dan siapa yang memegangnya.
3. Penetapan retensi.

## 4. Keamanan

**Diperbaiki (tanpa mengubah kontrak API mobile):**

| Item | Perubahan |
|---|---|
| Rate limit login mobile | Dari 6/menit per IP menjadi 6/menit per IP **dan** 10/menit per username. Mencegah tebak kata sandi satu akun dari banyak IP. Respons 429 sama. Username bukan teks (array, angka) → 422, bukan 500 |
| Enumerasi akun lewat waktu respons | Username yang tidak ada tetap melalui satu `Hash::check` terhadap hash bcrypt tetap berbiaya 12 (sama dengan hash akun), tanpa `Hash::make` per request. Ini mengurangi beda waktu, **tidak** diklaim constant-time (query DB dan cek akun nonaktif tetap berbeda). Pesan 422 sama |
| Trusted proxies | Dapat dikonfigurasi (§2). Dengan bawaan `*`, klien di LAN dapat memalsukan `X-Forwarded-For` dan melewati batas per IP; batas per username tetap berlaku. Bawaan dipertahankan agar LAN dev dan deployment di belakang proxy tidak berubah |
| Masa berlaku token | `SANCTUM_EXPIRATION` (menit) dapat dikonfigurasi. **Bawaan tetap tanpa kedaluwarsa**, jadi token aplikasi yang sedang terpasang tidak tiba-tiba gagal |

**Sudah ada sebelum Sprint 07 (diperiksa, tidak diubah):**
- Token dicabut saat Admin mereset kata sandi atau menonaktifkan akun.
- Akun atau tim nonaktif → 403.
- Token ability `field`.
- Login Admin dibatasi 5 percobaan.
- Otorisasi Admin per route.
- Media hanya lewat controller terotorisasi dengan `nosniff`.
- Validasi unggah: mime dan 10 MB.
- Galat probe diredaksi.
- Tidak ditemukan logging password atau `request->all()`.

**Butuh keputusan Rafi:**

| ID | Keputusan | Rekomendasi |
|---|---|---|
| S-1 | Masa berlaku token mobile | Aktifkan setelah aplikasi menangani 401 → login ulang tanpa kehilangan draf (checklist handover §14). Usulan 30 hari (`SANCTUM_EXPIRATION=43200`). Beri tahu Radit sebelum diaktifkan |
| S-2 | Batas perangkat per akun | Belum dibatasi. Usulan: biarkan tanpa batas sampai pola pemakaian lapangan diketahui, dan pantau jumlah token aktif per akun |
| S-3 | `TRUSTED_PROXIES` produksi | Isi dengan IP reverse proxy hosting, jangan `*` |
| S-4 | `SESSION_SECURE_COOKIE=true`, `APP_DEBUG=false`, `LOG_LEVEL=info` di produksi | Wajib; preflight akan FAIL tanpa ini |

Tidak ada password yang direset, token yang dicabut, atau akun yang diubah.

## 5. Monitoring dan scheduler — `php artisan ops:sync-status [--json]`

Baca saja (transaksi READ ONLY). Tidak menjalankan sinkronisasi.

| Sumber | Bukti yang tersedia | Status yang dapat dibedakan |
|---|---|---|
| APKUK | Tabel `apkuk_sync_runs` per eksekusi | NEVER_SYNCED, LAST_SUCCEEDED, LAST_FAILED (+ tahap gagal), RUNNING |
| Gangguan, Keypoint | Hanya `last_synced_at` per baris. Tidak ada catatan eksekusi, sehingga sync yang gagal **tidak tercatat** | NEVER_SYNCED atau LAST_RESULT_UNKNOWN |
| Kesegaran | Umur dihitung dari keberhasilan terakhir. Ambang 60 menit per sumber (**USULAN**, `OPS_STALE_*_MINUTES`). Ambang bukan bilangan bulat positif tidak diganti diam-diam. Toleransi selisih jam 5 menit | FRESH, POSSIBLY_STALE, FUTURE_TIMESTAMP, INVALID_THRESHOLD |
| Scheduler | Waktu tulis terakhir log khusus scheduler (`storage/logs/*-sync.log`) | Selalu **UNVERIFIED**. Log bukan heartbeat |
| Capture point-in-time | Capture terbaru dan verifikasi SHA-256-nya | NO_CAPTURE, LATEST_VERIFIED, LATEST_CORRUPT (+ capture valid terakhir) |

**Hasil lokal (11 Des 2026):**
- APKUK LAST_SUCCEEDED pada 2026-11-30 08:29 UTC; gangguan dan keypoint terakhir 2026-11-30 07:06 UTC. Ketiganya POSSIBLY_STALE (±10 hari).
- Log scheduler terakhir ditulis 2026-10-17, lebih tua dari data. Sync 30 Nov kemungkinan dijalankan manual tanpa log scheduler.
- Capture `pit-20261210T195931Z-df94169cf363` LATEST_VERIFIED.

**Celah yang tidak ditutup di sprint ini:**
- Gangguan dan keypoint tidak punya tabel eksekusi, sehingga kegagalan sync hanya tampak di output konsol atau log. Menambah tabel butuh migration, dan itu butuh persetujuan.
- Tidak ada heartbeat scheduler.

Sinkronisasi, scheduler, generator APKUK, ROW, PASILA otomatis, dan P0 otomatis tetap tidak dijalankan atau diaktifkan.

## 6. Catatan dari Sprint 06 yang tetap terbuka

- **Kuota SPS legacy:** `ApkukShiftQuota` menghitung WO manual ke batas 6 dan menolak WO manual bila sudah penuh. INSPEKSI dan ROW hanya menghitung SYSTEM. Perbedaan ini butuh keputusan Rafi, belum diubah.
- **ML:** shadow scoring tetap riset dan tidak dipakai untuk penugasan WO.

## 7. Final review checkpoint (11 Des 2026)

| Area | Temuan | Perbaikan |
|---|---|---|
| Backup | pg_dump 17.12 di PATH tidak kompatibel dengan server 18.7 | Pemeriksaan versi sebelum dump; dry-run dan preflight melaporkan TIDAK SIAP/FAIL; `--execute` ditolak |
| Backup | Nama disk dari DB dipakai langsung (disk lain atau `..` sebagai segmen folder) | Allowlist `BACKUP_MEDIA_DISKS` + validasi nama disk; status DISK_NOT_ALLOWED / UNSAFE_PATH |
| Backup | Salinan stream parsial dan ukuran berbeda dari DB tidak terdeteksi | Jumlah byte tersalin dan ukuran berkas dicek; salinan parsial dihapus (UNREADABLE); SIZE_MISMATCH terhadap `size_bytes` |
| Backup | Status `COMPLETE_WITH_MEDIA_PROBLEMS` memuat kata COMPLETE; NO_DB_HASH dianggap lengkap | `INCOMPLETE_MEDIA` untuk setiap media yang tidak OK; exit 1 |
| Backup | Manifest menyebut konsistensi seolah terjamin | `consistency.atomic: false` dan penjelasan S1/S2 |
| Backup | Exception proses (mis. timeout) dapat membawa command line | Dibungkus menjadi pesan aman; `--no-password`, `PGSSLMODE` lewat env |
| Backup | Verifier dapat exception pada CSV rusak; tidak cek nama disk, ukuran, ID folder, atau manifest COMPLETE palsu | Semua dicek; artefak rusak → kode masalah |
| Preflight | Driver sesi `database` tanpa tabel sesi = PASS | FAIL di semua lingkungan |
| Preflight | Manifest Vite rusak/kosong/tanpa entri layout/berkas css hilang tidak terdeteksi | Validasi manifest lengkap |
| Preflight | Hasil CLI tampak seperti hasil web server; exit 0 tampak seperti siap | Kolom cakupan, item `php.http_server` UNVERIFIED, `production_ready`, `--strict` |
| Keamanan | `Hash::make` dijalankan untuk username tak dikenal (sekali per proses) | Hash bcrypt tetap berbiaya 12; tidak diklaim constant-time |
| Keamanan | Username array → "Array to string conversion" di rate limiter → 500 | Kunci limiter hanya dari teks (di-hash); validasi menjawab 422 |
| Monitoring | Timestamp masa depan terbaca FRESH; ambang tidak sah menjadi 0 | FUTURE_TIMESTAMP, INVALID_THRESHOLD; log scheduler bertanggal masa depan diberi catatan |

Kontrak API mobile tidak berubah selain batas login per username (§4). Tidak ada backup fisik, restore, sinkronisasi, atau perubahan akun/token.
