# Penyimpanan Lokal Mobile (SQLite)

**Tanggal:** 29 November 2026 · **Acuan:** `OFFLINE_SYNC_SPEC.md`, `MOBILE_API_GUIDE.md` §8
**Kode:** `mobile/lib/core/storage/`, `mobile/lib/core/sync/` · **Tes:** `mobile/test/core/storage/`, `mobile/test/core/sync/`

## 1. Prinsip

1. **Bukan replika PostgreSQL.** HP hanya menyimpan:
   - data yang sudah diunduh dan dibutuhkan saat offline (WO tim, data awal `bootstrap`),
   - data yang belum diterima server (draf dan outbox).

   Data server disimpan sebagai **JSON respons apa adanya**, tidak dinormalisasi.
2. **Dipisah per akun.**
   - Setiap baris membawa `owner_key` (`FieldSession.accountKey`, berdasarkan ID akun server).
   - Repository hanya bisa didapat lewat `AppServices.localStoreFor(accountKey)`, dan semua query menyaring kolom ini.
3. **Tanpa token dan password.**
   - Token Sanctum tetap di secure storage (Android Keystore).
   - Sesi di secure storage hanya berisi `token`, `account`, `bootstrap`, dan `bootstrap_fetched_at` (waktu HP saat bootstrap diunduh). `RoleShell` memperbarui `me` dan `bootstrap` lewat `SessionManager.refresh` saat aplikasi kembali aktif dan setiap 15 menit selama terbuka, minimal berjarak 1 menit. Dengan begitu `current_shift` dan tanggal operasional mengikuti server setelah shift berganti. Saat offline sesi lama tetap dipakai, dan layar menampilkan kapan data shift diunduh.
   - Semua penulisan JSON melewati `encodeSafeJson`, yang menolak kunci `token`, `password`, `authorization`, dan `access_token` di tingkat mana pun.
4. **Outbox tidak pernah hilang diam-diam.**
   - Trigger `outbox_keep_unsent` menolak `DELETE` atas kiriman yang belum `ACKNOWLEDGED`/`SUPERSEDED`.
   - Logout, token kedaluwarsa, dan ganti akun tidak menyentuh outbox.

## 2. Tabel (skema v2)

| Tabel | Isi | Kunci |
|---|---|---|
| `work_order_cache` | Ringkasan WO dari `work-feed` (`summary_json`) dan detail `work-orders/{id}` (`detail_json`), urutan server, waktu unduh | `(owner_key, id)` |
| `reference_cache` | Bagian `bootstrap`: `team`, `personnel`, `reference_codes`, `issue_types`, `shifts`, `current_shift`, `penyulangs`, `posko_crews`, `account_personnel` | `(owner_key, kind)` |
| `drafts` | Isian form yang belum di-SUBMIT dan `form_version`. Foto draf ada di `PhotoStore` dengan `draft_key` yang sama. | `(owner_key, draft_key)` |
| `outbox` | Kiriman beku: `client_request_id` (unik), `path`, `payload_json`, `form_version`, `group_key` (urutan per grup), `depends_on`, status, percobaan, jadwal ulang, galat terakhir, ID server, `response_meta_json` (v2: `meta.warnings` server saat diterima) | `id` |
| `media` | Referensi foto per kiriman: field multipart, path file, SHA-256, ukuran, waktu ambil | `(outbox_id, field)` |
| `sync_meta` | Status dan waktu sinkronisasi per akun (mis. `feed.active.fetched_at`) | `(owner_key, key)` |

## 3. Status outbox

| Status | Teks UI | Masuk |
|---|---|---|
| `QUEUED` | Tersimpan di HP — menunggu kirim | `enqueue`, Kirim Ulang |
| `SENDING` | Mengirim ke server | `markSending` (percobaan +1) |
| `ACKNOWLEDGED` | Terkirim ke server | 2xx, termasuk `idempotent_replay` |
| `RETRYABLE_ERROR` | Menunggu jaringan / mencoba lagi | jaringan, timeout, 5xx, 429. Jeda 30 dtk × 2^n (maks. 30 menit) atau `Retry-After`. |
| `ACTION_REQUIRED` | Gagal — ketuk Kirim Ulang | 401/403/404/409, lalu `retryNow` dengan kunci yang sama |
| `REJECTED_VALIDATION` | Perlu perbaikan sesuai pesan | 422. Perbaikan dikirim lewat `supersedeRejected` dengan kunci baru. |
| `SUPERSEDED` | (tidak tampil) | Kiriman 422 yang sudah diganti |

Urutan pengiriman diatur `nextReady`:
- **FIFO**, hanya untuk kiriman yang jadwalnya sudah tiba.
- **`depends_on`** harus sudah ACK lebih dulu.
- **`group_key`**: kiriman di grup yang sama dikirim berurutan. Contoh: semua temuan sesi PASILA sebelum penutupannya.

`recoverInterrupted` mengembalikan kiriman `SENDING` yang terputus karena aplikasi mati ke `RETRYABLE_ERROR`, dengan kunci yang sama.

## 4. Versi skema dan migrasi

- **Versi skema** disimpan di `PRAGMA user_version`. Nilainya = jumlah langkah di `LocalSchema.migrations`.
- **Menambah perubahan:** tambahkan fungsi baru di akhir daftar. **Jangan mengubah langkah yang sudah dirilis.**
- **Migrasi berjalan dalam transaksi.** Kalau gagal, perubahannya dibatalkan utuh dan versi tidak naik (diuji).
- **v2** menambah kolom `outbox.response_meta_json` agar peringatan penutupan PASILA dari kiriman offline tetap tampil setelah terkirim.
- **Turun versi ditolak** dengan `LocalSchemaException`, dan data tidak dihapus (diuji).

## 5. Status penerapan

- Sudah dipakai aplikasi:
  - `SqliteOutboxStore`: jumlah laporan tertunda saat logout dan saat sesi berakhir. Kalau database gagal dibuka, logout tetap jalan dan jumlahnya dianggap tidak diketahui.
  - **Outbox laporan WO** (lihat §6).
  - **Draf form laporan WO** (`drafts`, `kind` `WO_REPORT`): petugas, jumlah terpasang, catatan, dan waktu pelaksanaan disimpan sesaat setelah diubah lalu dipulihkan saat form dibuka lagi. Lokasi GPS sengaja tidak disimpan karena wajib diambil ulang. Petugas yang sudah tidak aktif dibuang saat dipulihkan. Draf dihapus dalam transaksi yang sama dengan `enqueue`.
  - **Mulai pekerjaan** (`WO_START`, `work-orders/{id}/start`): dikirim langsung bila server terjangkau. Bila offline, timeout, 5xx, atau 429, masuk outbox grup `wo-<id>` sehingga terkirim sebelum laporan WO yang sama. Server idempoten untuk start, jadi pengiriman ulang aman. 409 tidak diantrekan; pesannya ditampilkan.
  - **Cache WO** (`ApiWorkOrderSource`): halaman 1 `work-feed` mengganti isi cakupannya, halaman berikutnya ditambahkan, dan detail disimpan saat dibuka. Saat server tidak terjangkau, Daftar WO halaman 1 dan Detail WO tampil dari cache dengan waktu unduhnya. Pemuatan halaman berikutnya tetap butuh sinyal. Beranda tidak memakai cache ini; Beranda punya snapshot angka sendiri (`sync_meta` `dashboard.posko`).
  - Cakupan tim diperiksa ulang di HP (`WorkOrderTeamScope`): `team_type` harus sama dengan role akun, dan untuk POSKO `posko.id` harus Posko akun. WO di luar cakupan tidak ditampilkan dan tidak disimpan.
  - **PASILA** (grup outbox `pasila-<sesi>`): temuan (multipart `photos[]`, foto dibekukan), laporan nihil, dan penutupan dikirim berurutan, sehingga penutupan tidak pernah mendahului laporan patroli. Daftar dan detail sesi terakhir disimpan di `sync_meta` (`pasila.list`, `pasila.<id>`) untuk tampilan offline.
  - **Pekerjaan harian HARSUS/ROW** (`ApiWorkOrderSource.day`, `work-feed?scope=all&work_date=`): tidak punya tabel cache sendiri. Saat offline, daftar diambil dari cache `active`/`history` yang bertanggal sama, dengan waktu unduh terlama sebagai penanda.
  - **P0** (`ApiP0Source`): halaman 1 `GET /p0` terakhir disimpan di `sync_meta` (`p0.list`) per akun untuk tampilan offline. Pelaksanaan WO P0 memakai cache detail WO dan outbox WO (grup `wo-<id>`) yang sama dengan WO lain.
- Belum dipakai:
  - Cache referensi `bootstrap` untuk mode offline.


## 6. Pengiriman offline-first

1. **SUBMIT** (`features/reports/data/report_submitter.dart`):
   - Foto draf disalin ke `<dokumen>/outbox/<akun>/<client_request_id>/` dan SHA-256-nya dicatat (`OutboxMediaStore`).
   - Satu transaksi SQLite menyimpan payload beku, `client_request_id` (UUID v4), `group_key` `wo-<id>`, dan referensi foto.
   - Baru setelah itu foto draf dihapus. Kalau transaksi gagal, salinan dibuang dan foto draf tetap utuh.
   - **Belum ada request ke server pada tahap ini.**
2. **Kirim** (`core/sync/outbox_sync_engine.dart`):
   - Mengambil kiriman yang siap lewat `nextReady`.
   - Memeriksa foto: harus masih ada dan SHA-256-nya sama.
   - Mengirim multipart (atau JSON bila tanpa foto) dengan **payload, file, dan `client_request_id` yang sama di setiap percobaan**.
   - Hanya satu putaran per proses yang berjalan pada satu waktu.
3. **Hasil per kiriman:**

   | Respons | Status | Tampil |
   |---|---|---|
   | 2xx (termasuk `idempotent_replay`) | ACKNOWLEDGED | SYNCED |
   | Jaringan putus, timeout, 5xx, 429 (dengan `Retry-After`), respons tak terbaca | RETRYABLE_ERROR + backoff. Putaran berhenti. | QUEUED |
   | 401 / 403 akun nonaktif | Antrean ditahan. Lanjut setelah login ulang akun yang sama dengan token baru. | QUEUED |
   | 409, 403, 404, 413 | ACTION_REQUIRED (Kirim ulang, kunci sama) | FAILED |
   | 422 | REJECTED_VALIDATION + pesan per field | FAILED |
   | Foto beku hilang/berubah | ACTION_REQUIRED, tidak dikirim | FAILED |

4. **Pemicu:**
   - Setelah SUBMIT.
   - Saat login dan sesi dipulihkan (`RoleShell`).
   - Saat aplikasi kembali ke depan.
   - Tombol "Kirim sekarang" di halaman **Antrean kiriman**, yang bisa dibuka dari Profil dan dari banner di Beranda.
   - **WorkManager** (`app/background_sync.dart`): tugas berkala sekitar 15 menit dan tugas sekali jalan setelah offline, keduanya dengan syarat jaringan tersambung. **Best effort**: Android (Doze, penghemat baterai, force-stop) yang menentukan kapan tugas berjalan.
5. **Pemulihan setelah restart:** kiriman yang tertinggal di status SENDING lebih dari 3 menit dijadwalkan ulang dengan kunci yang sama.
6. **Retensi:** kiriman yang sudah ACK dan salinan fotonya dibersihkan setelah 7 hari.
