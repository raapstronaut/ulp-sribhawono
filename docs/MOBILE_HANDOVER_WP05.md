# Handover Mobile WP-05 — Vegetasi pada Laporan ROW dan Temuan INSPEKSI

Tanggal: 14 Desember 2026. Seluruh perubahan bersifat **aditif**: build Android saat ini tetap berfungsi tanpa perubahan. Flutter tidak diubah dalam WP-05.

Prasyarat server: migrasi WP-05 (`2026_12_16_000001`) **sudah diterapkan di DB dev lokal** (batch 15), belum di DB bersama. Di server yang belum bermigrasi, kiriman yang **membawa** field vegetasi ditolak **503** `VEGETATION_SCHEMA_UNAVAILABLE` (tidak dibuang diam-diam; lihat §5), kiriman tanpa field vegetasi tetap 201, dan endpoint riwayat mengembalikan `meta.available = false`.

## 1. Laporan WO ROW: `POST /api/v1/mobile/work-orders/{id}/reports`

Field baru (opsional, multipart). Berlaku hanya untuk WO ROW dengan `report_type = PEKERJAAN_SELESAI`:

| Field | Tipe | Aturan |
|---|---|---|
| `vegetation_id_pohon` | string ≤64 | Untuk WO bertarget pohon (`POHON:<id>`), boleh dikosongkan; server memakai ID target. Bila diisi dan berbeda dari target, server menjawab 422. Untuk WO bertarget lokasi temuan, wajib diisi bila field vegetasi lain dikirim. |
| `vegetation_condition_note` | string ≤2000 | Kondisi pohon setelah pekerjaan, teks bebas. |
| `vegetation_distance_value` | string ≤32 | Angka positif, maksimal 3 desimal. Koma atau titik diterima. Nilai mentah disimpan apa adanya. |
| `vegetation_distance_unit` | `M` \| `CM` | **Wajib bila ada jarak**, dan dilarang bila tidak ada jarak. |
| `vegetation_contract` | integer | Build baru mengirim `1`. Dengan `1`, `vegetation_condition_note` + `vegetation_distance_value` + `vegetation_distance_unit` **wajib** pada `PEKERJAAN_SELESAI` ROW (422 bila kosong). Build lama tidak mengirimnya dan tetap diterima. |

**Rollout kontrak.** Fase 1: hanya build yang mengirim `vegetation_contract=1` diwajibkan. Fase 2: setelah semua perangkat ROW memakai build baru, server menyalakan `ROW_REPORT_VEGETATION_REQUIRED=true` dan semua laporan ROW selesai wajib membawa kondisi + jarak.

Field yang sudah ada tetap berlaku: foto BEFORE dan AFTER wajib, `personnel_*`, `occurred_at`, `client_request_id`, dan `target_revision`/`work_cycle` (WP-04). Jenis tindakan (RABAS/PANGKAS/TEBANG) diambil server dari jenis WO; klien tidak mengirimnya.

Respons tidak berubah. Rekonsiliasi `GET .../reports/by-client-request-id/{key}` juga tidak berubah.

**Idempotensi.** Field vegetasi yang dikirim ikut dibandingkan saat retry dengan `client_request_id` yang sama:

- isi sama → replay 201, `meta.idempotent_replay = true`, tanpa observasi kedua;
- isi berbeda → 422.

Klien lama yang tidak mengirim field vegetasi tetap mendapat replay seperti sebelumnya.

## 2. Temuan INSPEKSI: `POST /api/v1/mobile/inspections`

Field baru per temuan (opsional): `findings.N.vegetation_id_pohon`, `findings.N.vegetation_condition_note`, `findings.N.vegetation_distance_value`, `findings.N.vegetation_distance_unit`.

Aturan sama dengan §1, ditambah satu syarat: bila ada field vegetasi, **ID POHON wajib** diisi. Observasi dicatat saat kunjungan diterima. Status validasi temuan dapat dilihat di riwayat.

## 3. Riwayat: `GET /api/v1/mobile/vegetation/{idPohon}/observations`

Hanya untuk akun **ROW** dan **INSPEKSI**. Akun lain mendapat 403. Menampilkan paling banyak 50 observasi terbaru.

```json
{
  "data": [{
    "id": "uuid", "id_pohon": "PH-001", "source": "ROW_LAPORAN",
    "observed_at": "2026-10-28T09:00:00+07:00", "action_type": "PANGKAS",
    "condition_note": "Dahan dipangkas", "distance_value": "2.500", "distance_unit": "M",
    "work_order_code": "WO-ROW-...", "finding_code": null, "finding_validation_status": null,
    "validation_state": "TERVALIDASI", "validation_label": "Tervalidasi"
  }],
  "meta": { "server_time": "...", "available": true, "note": "Kondisi aktual tercatat, bukan penilaian risiko PLN." }
}
```

`source` bernilai `ROW_LAPORAN` atau `INSPEKSI`. Aplikasi **tidak boleh** menampilkan nilai ini sebagai tingkat risiko.

`validation_state` (baru): `BELUM_TERVALIDASI` (temuan INSPEKSI menunggu ACC / laporan menunggu verifikasi), `TERVALIDASI`, `TIDAK_SAH` (ditolak atau perlu koreksi), `DIGANTI` (laporan digantikan). Hanya `TERVALIDASI` yang boleh ditampilkan sebagai kondisi acuan; selain itu tampilkan dengan penanda jelas. "Diterima server" ≠ "tervalidasi".

## 4. Status validasi temuan baru

`validation_status` dapat bernilai `PERLU_KOREKSI`, yaitu TL Teknik meminta data dilengkapi. Nilai ini muncul di:

- `GET /inspections/by-client-request-id/{key}` (`findings[].validation_status` dan kunci baru di `findings_by_validation_status`);
- respons `POST /inspections`.

Build saat ini tidak mem-parsing nilai ini (sudah diperiksa), sehingga aman. Build baru sebaiknya menampilkan label "Perlu koreksi".

## 5. Kode error relevan

| HTTP | Kasus | Tindakan klien |
|---|---|---|
| 422 `vegetation_id_pohon` | ID POHON berbeda dari target WO, atau kosong di WO non-pohon | Perbaiki isian; jangan retry otomatis. |
| 422 `vegetation_distance_unit` / `_value` | Jarak tanpa satuan, satuan tanpa jarak, atau nilai tidak sah | Perbaiki isian. |
| 422 (retry) | `client_request_id` sama dengan isi berbeda | Jangan ubah payload outbox. Pertahankan foto dan payload asli. |
| 409 `WO_TARGET_CHANGED` / `WO_TARGET_REVISION_REQUIRED` / `WO_CYCLE_CHANGED` | WP-04, tidak berubah | Lihat handover WP-04. |
| 422 `vegetation_condition_note` / `vegetation_distance_value` | Kontrak `vegetation_contract=1` (atau fase 2 aktif) tetapi kondisi/jarak kosong | Lengkapi isian sebelum kirim. |
| 503 `VEGETATION_SCHEMA_UNAVAILABLE` | Server belum bermigrasi WP-05 tetapi kiriman membawa field vegetasi. Laporan **tidak** tersimpan, foto tidak disimpan. Header `Retry-After`. | Pertahankan item di outbox apa adanya; ulang nanti dengan `client_request_id` dan payload yang sama. Jangan hapus field vegetasi untuk "memaksa" lolos. |
| 413 / 429 | Ukuran unggahan atau batas laju, tidak berubah | Pertahankan item di outbox. Retry dengan backoff. Jangan buang foto. |

Timeout atau status kirim tidak pasti: pertahankan foto dan payload, lalu cek rekonsiliasi dengan `client_request_id` (perilaku yang sudah ada).

## 6. Kriteria penerimaan Android (untuk build berikutnya)

1. Form laporan ROW menampilkan input kondisi, jarak, dan pilihan satuan **M/CM** yang wajib dipilih bila jarak diisi. Tidak ada satuan default diam-diam.
2. Untuk WO bertarget pohon, ID POHON terisi dari target dan tidak dapat diubah.
3. Payload outbox (termasuk field vegetasi) dibekukan. Retry memakai payload dan `client_request_id` yang sama.
4. Form temuan INSPEKSI memungkinkan ID POHON, kondisi, dan jarak dengan satuan.
5. Riwayat per ID POHON ditampilkan apa adanya, tanpa warna atau label risiko.
6. Build lama tanpa field vegetasi tetap dapat mengirim laporan dan temuan (sudah diuji server).
7. Build baru mengirim `vegetation_contract=1` dan memvalidasi kondisi + jarak + satuan sebelum laporan ROW selesai masuk outbox.
8. 503 `VEGETATION_SCHEMA_UNAVAILABLE` diperlakukan sebagai kegagalan sementara (retry dengan backoff), bukan kegagalan permanen.
9. Riwayat menampilkan `validation_label` dan tidak menyajikan observasi non-`TERVALIDASI` sebagai acuan.
