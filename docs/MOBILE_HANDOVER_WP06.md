# Handover Mobile WP-06 — Laporan Gangguan Internal (POSKO)

Tanggal: 14 Desember 2026. Endpoint baru bersifat **aditif**; build Android saat ini tidak terpengaruh. Flutter tidak diubah dalam WP-06.

Prasyarat server: migrasi WP-06 (`2026_12_17_000001`) **belum diterapkan**, dan flag `INCIDENT_REPORTING_ENABLED` **mati**. Selama itu:

- `POST` → 403 `INCIDENT_REPORTING_DISABLED`, atau 503 `INCIDENT_SCHEMA_UNAVAILABLE` bila flag menyala tanpa skema;
- `GET /incidents` → `data: []`, `meta.available = false`.

Hanya akun **POSKO** (tim POSKO dengan `posko_id`). Akun lain → 403 `INCIDENT_POSKO_ONLY`. Cakupan: laporan milik POSKO tim; laporan POSKO lain = 404.

## 1. Buat laporan: `POST /api/v1/mobile/incidents` (multipart)

| Field | Wajib | Aturan |
|---|---|---|
| `client_request_id` | ya | ≤64, disarankan UUID v4, dibekukan di outbox |
| `penyulang_id` | ya | UUID penyulang aktif (dari bootstrap) |
| `occurred_at` | ya | waktu kejadian; ISO-8601 dengan offset, atau lokal WIB `YYYY-MM-DD HH:mm`; tidak boleh di masa depan |
| `recovered_at` | tidak | isi bila sudah pulih; ≥ `occurred_at` |
| `description` | ya | ≥5 karakter |
| `actions_taken`, `cause_note` | tidak | teks |
| `cause_code` | tidak | kode `INCIDENT_CAUSE` dari bootstrap (`reference_codes.INCIDENT_CAUSE`); kosongkan bila belum diketahui — **jangan dipaksa** |
| `no_tiang`, `asset_label`, `keypoint_id` | tidak | hanya bila diketahui |
| `latitude` + `longitude` | tidak | berpasangan; `gps_accuracy_m` opsional |
| `apkt_number` | tidak | hanya bila sudah ada dari APKT; **jangan dikarang** |
| `photos[]` | tidak | maks. 10, aturan foto sama dengan laporan WO |

Respons 201 `data` = detail laporan (`id`, `code`, `recovery_status`, `validation_status`, `duration_minutes`, `history`, `media`, …). `meta.idempotent_replay` true pada retry.

**"Diterima" ≠ "tervalidasi".** Tampilkan `validation_label` (Menunggu validasi TL / Perlu koreksi / Tervalidasi TL / Ditolak) terpisah dari status pemulihan.

## 2. Daftar dan detail

- `GET /api/v1/mobile/incidents?recovery_status=BELUM_PULIH|PULIH` — 30 per halaman, terbaru dahulu.
- `GET /api/v1/mobile/incidents/{id}` — detail + riwayat (`history[]`) + foto (`media[]`).
- `GET /api/v1/mobile/incidents/{id}/media/{mediaId}` — file foto.

Waktu di API dalam ISO-8601; aplikasi menampilkan WIB.

## 3. Pemulihan: `POST /api/v1/mobile/incidents/{id}/recovery`

`client_request_id` (wajib, kunci baru), `recovered_at` (wajib), `actions_taken`, `photos[]`.

- Sukses → 200 dengan detail terbaru.
- Sudah pulih → 409 `INCIDENT_ALREADY_RECOVERED`. Ditolak TL → 409 `INCIDENT_CLOSED`.
- Pemulihan setelah laporan tervalidasi mengembalikan status validasi ke `MENUNGGU`.

## 4. Koreksi: `POST /api/v1/mobile/incidents/{id}/corrections`

Hanya saat `validation_status = PERLU_KOREKSI` (lainnya → 409 `INCIDENT_NOT_CORRECTABLE`). Kirim `client_request_id` + field yang dikoreksi (nama sama dengan §1) + `note` + `photos[]` opsional. Hasilnya kembali `MENUNGGU`.

## 5. Rekonsiliasi: `GET /api/v1/mobile/incidents/by-client-request-id/{key}`

Read-only. Menerima kunci laporan **maupun** kunci pembaruan pemulihan/koreksi (respons menambah `matched_event`). Tidak ada → 404. Gunakan setelah timeout sebelum mengirim ulang.

## 6. Kode error

| HTTP | Kode / kasus | Tindakan klien |
|---|---|---|
| 403 | `INCIDENT_REPORTING_DISABLED` | Fitur belum aktif; simpan draf, jangan retry otomatis. |
| 403 | `INCIDENT_POSKO_ONLY` | Akun bukan POSKO; sembunyikan menu. |
| 404 | Di luar cakupan / tidak ada | Jangan retry. |
| 409 | `INCIDENT_ALREADY_RECOVERED`, `INCIDENT_CLOSED`, `INCIDENT_NOT_CORRECTABLE` | Muat ulang detail; tampilkan `current`. |
| 413 / 429 | Ukuran unggahan / batas laju | Pertahankan item di outbox; retry dengan backoff; jangan buang foto. |
| 422 | Validasi field, atau `client_request_id` dipakai untuk isi berbeda | Perbaiki isian; jangan ubah payload outbox yang sudah dibekukan. |
| 503 | `INCIDENT_SCHEMA_UNAVAILABLE` (header `Retry-After`) | Kegagalan sementara: simpan apa adanya, ulang nanti dengan kunci dan payload yang sama. |

## 7. Kriteria penerimaan Android (build berikutnya)

1. Menu "Laporan Gangguan" hanya untuk akun POSKO; tidak bergantung pada sesi PASILA atau WO aktif.
2. Form: penyulang, waktu kejadian (default sekarang, dapat diubah), status berlangsung/pulih + waktu pulih, uraian, penyebab opsional dengan pilihan "Belum diketahui", tiang/aset opsional, GPS, APKT opsional, foto.
3. Outbox membekukan payload + foto + `client_request_id`; timeout → rekonsiliasi dahulu.
4. Status validasi dan status pemulihan ditampilkan terpisah; tidak ada label "selesai" hanya karena diterima server.
5. Pembaruan pemulihan dan koreksi memakai kunci baru masing-masing.
6. Tidak ada pembuatan WO dari aplikasi untuk gangguan.
