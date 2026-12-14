# Mobile Handover — WP-03 (P0 lapangan, temuan, limpahan UTAMA/INDEPENDEN)

Dokumen ini untuk koordinasi backend dengan pemilik Android. Status: **draf, belum dikirim ke Radit.** Tidak ada perubahan Flutter/Android pada WP-03.

Semua fitur baru berada di balik flag `P0_FIELD_WORKFLOW_ENABLED`, yang secara bawaan mati, dan membutuhkan migrasi WP-03. Selama flag mati, endpoint mutasi baru menjawab `403` dengan `errors.code[0] = "FIELD_P0_DISABLED"`. Client wajib menampilkan pesan dan **tidak** mengulang kiriman.

## Prinsip reliability (Mobile Reliability V2, tetap)

- Setiap mutasi wajib `client_request_id` (maksimal 64 karakter), dibekukan bersama payload dan foto saat submit.
- Retry identik mengembalikan record yang sama: `201` dengan `meta.idempotent_replay = true`, tanpa record atau media ganda.
- Kunci sama dengan isi berbeda menghasilkan `422` dengan `errors.client_request_id`. Client harus membuat kunci baru untuk kiriman baru.
- Timeout atau respons tidak pasti: panggil endpoint rekonsiliasi.
  - `200` + `submission_status = "DITERIMA"` berarti sudah ter-commit. Hapus outbox.
  - `404` berarti belum ada yang ter-commit dengan kunci itu, atau record kini di luar cakupan tim. Ini **bukan** bukti kiriman ditolak. Kirim ulang payload yang sama secara aman.
- Diterima ≠ diverifikasi. Status verifikasi atau validasi tetap menunggu TL Teknik.
- Kontrak lain tidak berubah:
  - respons non-JSON dari proxy diperlakukan sebagai respons tidak pasti;
  - `413` (payload terlalu besar) memecah atau mengompres foto;
  - `429` memakai backoff dengan `Retry-After`.

## Endpoint baru

### `POST /api/v1/mobile/p0` — P0 lapangan (tim POSKO)

```json
{
  "client_request_id": "p0-6f1c…",
  "source_type": "WORK_ORDER",
  "source_id": "<uuid WO APKUK tim yang sudah dimulai>",
  "description": "Ranting menyentuh JTM di dekat tiang kerja",
  "latitude": -5.2005,
  "longitude": 105.7005,
  "asset_label": "Tiang sebelah",
  "occurred_at": "2026-10-29T09:20:00+07:00"
}
```

Untuk sumber PASILA:

- isi `source_type: "PASILA_SESSION"` dan `source_id` berisi id sesi;
- `section` opsional, bawaannya Section sesi;
- `occurred_at` wajib di dalam jendela shift sesi. Kiriman offline yang tiba setelah shift berakhir tetap diterima.

Respons `201`: objek P0, sama dengan `GET /p0/{id}`, dengan field berikut:

- `workflow_version`: `"FIELD_V1"`
- `origin`: `"FIELD"`
- `source_work_order`: `{id, code}`
- `pasila_session`: `null` untuk P0 dari WO harian
- `operational_date`, `occurred_at`, `latitude`, `longitude`, `asset_label`, `client_request_id`
- `work_order`: WO P0 baru, `DITUGASKAN`
- `stage`: `AKTIF`

Galat:

| Kode | Arti |
|---|---|
| `403` | Bukan tim POSKO, atau flag mati |
| `422 source_id` | WO tidak dalam cakupan tim, bukan WO APKUK, belum dimulai, atau dibatalkan; atau sesi bukan milik Posko |
| `422 occurred_at` | Di luar jendela shift, atau di masa depan |
| `422 section` | Section bukan milik Posko sesi |
| `422 source` | Titik sudah punya WO P0 aktif |

Pelaksanaan memakai endpoint yang sudah ada:

1. `POST /work-orders/{wo_p0}/start`
2. `POST /work-orders/{wo_p0}/reports` dengan `report_type = PEKERJAAN_SELESAI`, minimal satu `photos_before[]` dan satu `photos_after[]`

Status setelah laporan adalah `MENUNGGU_VERIFIKASI`. Bila TL menolak, WO kembali `DITUGASKAN`, foto tetap tersimpan, dan **tidak ada P0 pengganti**. Tidak ada alias `POST p0/{id}/report`.

### `POST /api/v1/mobile/p0/{id}/to-finding` — P0 tidak tuntas menjadi temuan

Request multipart:

| Field | Keterangan |
|---|---|
| `client_request_id` | wajib |
| `reason` | wajib, minimal 10 karakter |
| `notes` | opsional |
| `latitude`, `longitude` | opsional |
| `occurred_at` | opsional |
| `photos_before[]`, `photos_after[]` | opsional, maksimal 10, jpg/jpeg/png/webp/heic, maksimal 10 MB |

Respons `201`:

```json
{
  "data": {
    "id": "…",
    "code": "TMN-P0L-20261029A-PUGUNG-01",
    "kind": "P0_TIDAK_TUNTAS",
    "p0_item_id": "…",
    "reason": "…",
    "operational_date": "2026-10-29",
    "shift_code": "A",
    "validation_status": "MENUNGGU_VALIDASI",
    "follow_up": null,
    "photo_counts": {"before": 1, "after": 0}
  },
  "meta": {"server_time": "…", "idempotent_replay": false}
}
```

Efek konversi:

- WO P0 menjadi `SELESAI_DITERUSKAN`. Ini bukan selesai fisik.
- Tahap P0 menjadi `MENJADI_TEMUAN` di `monitoring_stage`.
- `409` bila P0 sudah selesai, dibatalkan, atau sudah menjadi temuan dengan kunci lain.

### Rekonsiliasi (read-only, tidak tergantung flag)

- `GET /p0/by-client-request-id/{key}`: P0 lapangan milik tim pengirim.
- `GET /p0/{id}/findings/by-client-request-id/{key}`
- `GET /work-orders/{id}/escalations/by-client-request-id/{key}`: respons memuat `status` (`MENUNGGU_ACC`/`DISETUJUI`/`DITOLAK`), `escalation_kind`, dan `child_work_order_id`.

## Endpoint yang berubah (aditif)

### `POST /work-orders/{id}/escalations`

Field opsional baru:

- `escalation_kind`: `UTAMA` atau `INDEPENDEN`
- `latitude`, `longitude`, `asset_label`

Aturan:

- Tanpa `escalation_kind`, perilaku lama berlaku. Setelah flag aktif, TL Teknik mengklasifikasikan saat ACC.
- `escalation_kind` hanya diterima bila flag aktif. Bila flag mati, server menjawab `422 escalation_kind`.
- INDEPENDEN:
  - boleh diajukan dari WO yang sudah dimulai, termasuk yang sudah selesai;
  - boleh lebih dari satu;
  - ACC tidak mengubah status WO induk.
- UTAMA: satu menunggu per WO. ACC menutup induk sebagai `SELESAI_DITERUSKAN`.
- Respons lama `{escalation_id, status}` bertambah `escalation_kind`, `target_team_type`, `target_work_type`, dan `child_work_order_id`.

### `GET /p0` dan `GET /p0/{id}`

- **Potensi breaking:** `pasila_session` dapat `null` (P0 dari WO harian). Sebelumnya field ini selalu berupa objek `{id, code}`.
- `stage` tetap memakai nilai lama. `MENJADI_TEMUAN` dikirim sebagai `TIDAK_DILANJUTKAN` agar client lama tidak menganggapnya aktif. Nilai baru ada di `monitoring_stage`.
- Filter `stage` menerima `MENJADI_TEMUAN`. `SELESAI_DITERUSKAN` tidak lagi mencakup P0 yang menjadi temuan.
- Field aditif:
  - `workflow_version`, `origin`, `source_work_order`
  - `operational_date`, `occurred_at`, `latitude`, `longitude`, `asset_label`
  - `client_request_id`
  - `field_finding`: `{code, validation_status, follow_up, …}`

### `GET /work-feed` dan `GET /work-orders/{id}` (blok `p0`)

- `p0.pasila_session_code` dapat `null` (**potensi breaking**).
- Field aditif: `p0.source_work_order_id` dan `p0.monitoring_stage`.
- `p0.stage` tidak pernah bernilai `MENJADI_TEMUAN`.

### Tidak berubah

Bootstrap, dashboard POSKO, PASILA, dan gate readiness tidak berubah. P0 tetap dihitung terpisah dari kuota.

## Kompatibilitas client lama

Client lama yang tidak memanggil endpoint baru tetap berjalan. Ada dua risiko yang perlu dicek Radit:

1. Akses `pasila_session.code` atau `p0.pasila_session_code` tanpa null-check. Ini baru terjadi setelah flag aktif dan ada P0 dari WO harian.
2. Enum filter atau tahap yang di-hardcode.

## Rencana aktivasi (belum dijalankan)

1. Rafi menyetujui migrasi.
2. Migrasi diterapkan di lingkungan uji.
3. Joint test Android:
   - P0 dari WO harian dan dari PASILA;
   - laporan dan penolakan;
   - konversi menjadi temuan;
   - limpahan INDEPENDEN;
   - timeout dan rekonsiliasi.
4. Flag diaktifkan.
5. Rollback: flag dimatikan. Data tetap terbaca.
