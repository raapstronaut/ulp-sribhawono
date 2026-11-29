# Penyimpanan Lokal Mobile (SQLite)

**Tanggal:** 29 November 2026 · **Acuan:** `OFFLINE_SYNC_SPEC.md`, `MOBILE_API_GUIDE.md` §8
**Kode:** `mobile/lib/core/storage/` · **Tes:** `mobile/test/core/storage/local_storage_test.dart`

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
   - Semua penulisan JSON melewati `encodeSafeJson`, yang menolak kunci `token`, `password`, `authorization`, dan `access_token` di tingkat mana pun.
4. **Outbox tidak pernah hilang diam-diam.**
   - Trigger `outbox_keep_unsent` menolak `DELETE` atas kiriman yang belum `ACKNOWLEDGED`/`SUPERSEDED`.
   - Logout, token kedaluwarsa, dan ganti akun tidak menyentuh outbox.

## 2. Tabel (skema v1)

| Tabel | Isi | Kunci |
|---|---|---|
| `work_order_cache` | Ringkasan WO dari `work-feed` (`summary_json`) dan detail `work-orders/{id}` (`detail_json`), urutan server, waktu unduh | `(owner_key, id)` |
| `reference_cache` | Bagian `bootstrap`: `team`, `personnel`, `reference_codes`, `issue_types`, `shifts`, `current_shift`, `penyulangs`, `posko_crews`, `account_personnel` | `(owner_key, kind)` |
| `drafts` | Isian form yang belum di-SUBMIT dan `form_version`. Foto draf ada di `PhotoStore` dengan `draft_key` yang sama. | `(owner_key, draft_key)` |
| `outbox` | Kiriman beku: `client_request_id` (unik), `path`, `payload_json`, `form_version`, `group_key` (urutan per grup), `depends_on`, status, percobaan, jadwal ulang, galat terakhir, ID server | `id` |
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
- **Turun versi ditolak** dengan `LocalSchemaException`, dan data tidak dihapus (diuji).

## 5. Status penerapan

- Sudah dipakai aplikasi:
  - `SqliteOutboxStore`: jumlah laporan tertunda saat logout dan saat sesi berakhir. Kalau database gagal dibuka, logout tetap jalan dan jumlahnya dianggap tidak diketahui.
- Siap dipakai modul berikutnya:
  - Cache WO dan referensi untuk mode offline.
  - Draf form laporan.
  - Outbox dan referensi foto untuk pengiriman laporan.
  - Worker sinkronisasi (WorkManager) dan halaman Antrean.
