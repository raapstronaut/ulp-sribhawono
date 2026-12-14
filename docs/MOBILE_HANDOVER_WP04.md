# Mobile Handover — WP-04 (revisi target, siklus kerja, versi laporan)

Dokumen ini untuk koordinasi backend dengan pemilik Android. Status: **draf, belum dikirim ke Radit.** WP-04 tidak mengubah Flutter/Android. Semua perubahan API bersifat **aditif**: client lama tetap berjalan.

Migrasi WP-04 (`2026_12_15_000001`) sudah diterapkan di DB dev lokal (batch 14), tetapi belum di DB bersama atau produksi. WP-04 **tidak memiliki feature flag**: begitu skema ada, fitur aktif. Di server tanpa migrasi, server selalu mengirim `target_revision = 1` dan `work_cycle = 1`, dan mengabaikan nilai revisi dari client.

## Apa yang berubah di sisi operasi

TL Teknik (Web Admin) sekarang dapat:

1. **Mengganti target** WO yang belum pernah dimulai. Kode dan id WO tetap, tetapi tiang atau titiknya berubah. WO pindah ke urutan terakhir di daftar kerja.
2. **Membuka kembali** WO `SELESAI`. WO kembali `DITUGASKAN` dengan jadwal baru, siklus kerja +1, `started_at` dan `completed_at` kosong.
3. **Mengoreksi laporan**. Koreksi membuat laporan versi baru; versi lama dan fotonya tetap ada.

Akibatnya, data WO di HP bisa basi. Contohnya, outbox berisi laporan untuk tiang lama, atau laporan siklus yang sudah ditutup.

## Field baru (aditif)

`GET /work-feed` dan `GET /work-orders/{id}` (setiap item WO):

```json
{
  "id": "…", "code": "WO-APKUK-20261028-0001", "status": "DITUGASKAN",
  "target": {"label": "F.REOG.BARU", "latitude": -5.2, "longitude": 105.7, "apkuk_target_quantity": 5},
  "target_revision": 2,
  "work_cycle": 1,
  "priority_requeued": true
}
```

`GET /work-orders/{id}` → `reports[]` bertambah:

```json
{
  "id": "…", "report_type": "PEMASANGAN_SELESAI", "installed_quantity": 3,
  "work_cycle": 1, "target_revision": 1, "report_revision": 2,
  "is_current": true, "is_correction": true,
  "supersedes_report_id": "<id versi lama>", "superseded_by_report_id": null,
  "correction_reason": "Salah input jumlah",
  "photos": []
}
```

- Tampilkan versi `is_current = true` sebagai nilai berlaku.
- Versi lama (`is_current = false`) tetap memuat foto aslinya. Versi koreksi tidak membawa foto; ikuti `supersedes_report_id` untuk menampilkan foto asli.
- Urutan: terbaru dahulu; pada waktu yang sama, versi tertinggi di atas.

`GET /work-orders/{id}/reports/by-client-request-id/{key}` **tidak berubah**: struktur respons rekonsiliasi dibekukan. Revisi, siklus, dan versi laporan dibaca dari `GET /work-orders/{id}`.

## Field request baru (opsional, sangat disarankan)

Kirim `target_revision` dan `work_cycle` dari data WO **saat pekerjaan disiapkan di HP**:

- `POST /work-orders/{id}/start`: body JSON `{ "target_revision": 1, "work_cycle": 1 }`
- `POST /work-orders/{id}/reports`: multipart, tambahkan kedua field
- `POST /work-orders/{id}/reschedules`, `/escalations`, `/issues`: tambahkan kedua field

Simpan kedua nilai bersama payload di outbox, dan bekukan seperti `client_request_id`.

## Respons konflik baru

`409`:

```json
{
  "message": "Target WO sudah diganti TL Teknik sejak data WO diunduh. Muat ulang WO dan kerjakan target yang baru; kiriman untuk target lama tidak diterima.",
  "errors": {"workflow": ["…"], "code": ["WO_TARGET_CHANGED"]},
  "current": {"work_order_id": "…", "code": "WO-…", "status": "DITUGASKAN", "target_revision": 2, "work_cycle": 1}
}
```

| `errors.code[0]` | Arti | Tindakan client |
|---|---|---|
| `WO_TARGET_CHANGED` | Target WO diganti setelah data diunduh | **Jangan retry.** Tandai kiriman outbox "Ditolak: target berubah", unduh ulang WO, tunjukkan target baru. Petugas harus bekerja di target baru dengan `client_request_id` **baru**. |
| `WO_CYCLE_CHANGED` | WO dibuka kembali (siklus baru) setelah data diunduh | **Jangan retry.** Unduh ulang WO. Kiriman siklus lama tidak diterima; pekerjaan siklus baru memakai kunci baru. |
| `WO_TARGET_REVISION_REQUIRED` | WO pernah diganti targetnya, tetapi kiriman tidak menyebut `target_revision` (build lama) | **Jangan retry.** Build baru wajib mengirim revisi. Build lama: tampilkan pesan; pekerjaan dicatat lewat Web Admin atau build baru. |
| (tanpa `code`) | Konflik status lama (mis. WO sudah selesai/dibatalkan) | Perilaku lama: muat ulang WO. |

Dampak ke build lama (Flutter saat ini tidak mengirim revisi; `start` diantrekan offline; laporan membawa `occurred_at` waktu kerja):

- WO yang **tidak pernah** diganti targetnya: tidak ada perubahan perilaku.
- WO yang **pernah** diganti targetnya: semua mutasi tanpa `target_revision` ditolak `409 WO_TARGET_REVISION_REQUIRED`. Ini mencegah pekerjaan di tiang lama yang dikerjakan offline setelah penggantian tercatat sebagai pekerjaan tiang baru. Akibatnya, WO itu tidak dapat dikerjakan dari build lama.
- WO yang dibuka kembali: laporan dengan `occurred_at` sebelum buka kembali ditolak `409 WO_CYCLE_CHANGED`. Laporan siklus baru dari build lama tetap diterima.

## Idempotensi dan rekonsiliasi (tetap)

- Retry identik (kunci dan isi sama) → `201` replay, termasuk setelah target diganti atau WO dibuka kembali, karena itu kiriman yang sudah ter-commit.
- Kunci sama dengan `target_revision`/`work_cycle` berbeda → `422 errors.client_request_id`.
- Timeout → `GET …/reports/by-client-request-id/{key}`. `200 DITERIMA` = ter-commit. `404` = belum ter-commit; kirim ulang payload yang sama, dan jawabannya bisa `409 WO_TARGET_CHANGED`.

## Kompatibilitas

- Tidak ada field yang dihapus atau diganti tipenya.
- WO yang dibuka kembali muncul lagi di `work-feed` aktif dengan status `DITUGASKAN`. Client tidak boleh mengunci WO secara lokal hanya karena pernah `SELESAI` di HP.
- `report_types` tidak berubah. Laporan koreksi tidak bisa dikirim dari mobile.

## Joint test minimum (belum dilakukan)

1. Unduh WO → TL ganti target → kirim laporan offline lama → `409 WO_TARGET_CHANGED`, outbox ditandai, WO terunduh ulang.
2. WO `SELESAI` → TL buka kembali hari ini → WO muncul di feed → laporan siklus lama ditolak `WO_CYCLE_CHANGED` → laporan siklus baru diterima.
3. Koreksi laporan oleh TL → detail WO menampilkan versi berlaku dan foto versi asli.
4. Timeout saat kirim laporan, lalu rekonsiliasi (`200`/`404`), lalu replay.
5. Build lama tanpa field revisi tetap dapat membuka feed, detail, dan mengirim laporan normal untuk WO yang tidak pernah diganti; WO yang pernah diganti → `409 WO_TARGET_REVISION_REQUIRED`.
