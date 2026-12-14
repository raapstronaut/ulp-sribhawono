# WP-06 — Laporan Gangguan Internal

Tanggal: 14 Desember 2026. Status: **implementasi lokal di `main`, belum di-push.**

Migrasi WP-06 `2026_12_17_000001_create_incident_reports_wp06` **sudah diterapkan** ke DB development lokal `ulp_sribhawono_dev` (batch 16) atas izin Rafi; lihat §11. Flag `INCIDENT_REPORTING_ENABLED` tetap **mati**.

Dokumen ini mencatat keputusan development, **bukan pengesahan PLN**. Validasi TL atas laporan gangguan adalah default development, bukan prosedur resmi PLN.

## 1. Status per bagian

| Bagian | Status |
|---|---|
| Laporan POSKO tanpa SPS/AppSheet, tanpa sesi PASILA atau WO aktif | Implemented, Tested. Not activated (flag mati; skema sudah ada di DB dev lokal). |
| Pembaruan pemulihan, koreksi POSKO setelah diminta TL | Implemented, Tested. |
| Validasi TL (setujui / minta koreksi / tolak beralasan), riwayat status + koreksi | Implemented, Tested. |
| Duplikat (APKT sama, penyulang + waktu berdekatan, riwayat SPS) | Implemented, Tested. Hanya ditandai; tidak pernah digabung otomatis. |
| Pembaca gabungan tanpa hitung ganda | Implemented, Tested. |
| Web Admin: ringkasan, daftar, berlangsung, pulih, antrean validasi, riwayat SPS, filter, detail, foto, riwayat, koreksi, tindak lanjut, sebaran koordinat, ekspor CSV | Implemented, Tested. |
| API mobile POSKO | Implemented, Tested. Flutter **tidak** diubah. |
| Ekspor Excel/PDF | **Pending.** Hanya CSV (UTF-8 + BOM, terbuka di Excel). Tidak ada dependensi baru. |
| Peta dengan peta dasar | **Pending.** Halaman menampilkan sketsa sebaran koordinat tanpa peta dasar; Leaflet hanya dibundel untuk Peta Jaringan dan aset tidak dibangun ulang. |
| Daftar penyebab resmi | **Blocked by PLN/TL decision.** Kategori `INCIDENT_CAUSE` tersedia di Master Data tetapi tidak di-seed. Penyebab opsional. |

## 2. Audit model lama dan keputusan

- `gangguans` (534 baris, `id_gangguan` = ID APKT format `J172…`, `sumber_data=PLN_PUSAT`) diisi `gangguan:sync` dengan **upsert** dan dibandingkan seluruhnya dengan sumber (`GangguanSyncDiff`, fingerprint tabel). Dataset ML (`DatasetSourceReader`, `PointInTimeCapture`, `MlValidationGate`) membacanya sebagai label.
- Memperluas `gangguans` **tidak aman**: baris internal akan terbaca sebagai selisih sinkronisasi dan masuk dataset ML sebagai label tanpa validasi.
- Keputusan: tabel terpisah `incident_reports` (+ `incident_report_events`, `incident_report_media`) dan pembaca gabungan `IncidentReader`. Analitik lama, sinkronisasi SPS, dan dataset ML **tidak diubah** dan tetap hanya membaca riwayat SPS. Tidak ada training ML.

## 3. Data laporan

| Kebutuhan | Kolom |
|---|---|
| ID internal stabil | `id` (UUID) + `code` `GGI-YYYYMMDD-NNNN` (tanggal WIB server), unik |
| Asal data | `source = INTERNAL`; riwayat SPS ditampilkan sebagai `LEGACY_SPS` |
| POSKO, tim pelapor | `posko_id`, `field_team_id` (null untuk entri Web Admin), `entry_channel` `MOBILE`/`ADMIN` |
| Penyulang | `penyulang_id` (wajib, aktif) |
| Section | `section_name` + `section_source`; **tidak diisi otomatis** (belum ada sumber sah dari tiang) |
| Tiang/aset/keypoint | `no_tiang`, `keypoint_id` (FK, divalidasi), `asset_label` — semuanya opsional |
| Koordinat | `latitude`/`longitude` berpasangan, `gps_accuracy_m` |
| Waktu | `occurred_at` (kejadian), `recovered_at` (pulih), `received_at` (diterima server), `validated_at` (validasi); semuanya disimpan UTC, ditampilkan WIB |
| Durasi | **tidak disimpan**; dihitung dari `recovered_at − occurred_at` |
| Penyebab | `cause_code` (opsional, harus kode `INCIDENT_CAUSE` aktif) + `cause_note` |
| Uraian, tindakan | `description` (wajib), `actions_taken` |
| Foto | `incident_report_media` (`KEJADIAN`/`PEMULIHAN`/`KOREKSI`), tidak dapat diubah/dihapus |
| Status pemulihan | `recovery_status` `BELUM_PULIH`/`PULIH` (turunan dari `recovered_at`) |
| Status validasi TL | `validation_status` `MENUNGGU`/`PERLU_KOREKSI`/`DISETUJUI`/`DITOLAK` |
| Nomor APKT | `apkt_number` opsional, tidak pernah dikarang |
| Identitas pelapor | `reported_by_user_id` |
| Idempotensi | `client_request_id` unik (laporan), unik juga pada event (pemulihan/koreksi) |
| Tautan | `linked_gangguan_id` (riwayat SPS, tanpa FK agar sinkronisasi tidak terganggu), `follow_up_work_order_id` |

## 4. Alur

1. POSKO mengirim laporan (berlangsung atau sudah pulih). Server menyimpan → `MENUNGGU`. "Diterima" ≠ "tervalidasi".
2. POSKO mengirim pembaruan pemulihan (sekali). Laporan yang sudah pulih → 409 `INCIDENT_ALREADY_RECOVERED`; perubahan waktu pulih lewat koreksi TL.
3. TL: setujui, minta koreksi (catatan wajib), atau tolak (alasan wajib). Koreksi (POSKO saat `PERLU_KOREKSI`, TL saat `MENUNGGU`/`PERLU_KOREKSI`) selalu kembali `MENUNGGU`.
4. Pemulihan yang masuk setelah `DISETUJUI` mengembalikan laporan ke `MENUNGGU` (data analitik berubah → validasi ulang). *Default development.*
5. TL dapat menautkan WO tindak lanjut yang dibuat lewat menu WO yang ada (hanya laporan `DISETUJUI`). **Tidak ada WO otomatis.**
6. TL dapat menautkan laporan ke `id_gangguan` SPS bila itu kejadian yang sama. SPS tidak diubah.
7. Semua perubahan: event append-only (sebelum/sesudah) + audit log.

## 5. Duplikat dan identitas

- `client_request_id` sama + isi sama → replay 201 (`meta.idempotent_replay=true`), tanpa foto/event kedua. Isi berbeda → 422 `client_request_id`.
- Penanda "kemungkinan duplikat" di detail Admin: laporan internal lain dengan APKT sama atau penyulang sama dalam ±`INCIDENT_DUPLICATE_WINDOW_MINUTES` (120), dan riwayat SPS dengan `id_gangguan` = APKT atau penyulang + tanggal WIB sama. Tidak pernah digabung atau ditolak otomatis.
- Riwayat SPS tidak pernah dihapus atau diubah; tidak ada identitas APKT historis baru.

## 6. Analitik tanpa hitung ganda

`IncidentReader::summary()` memisahkan: riwayat SPS, internal belum tervalidasi (`MENUNGGU`+`PERLU_KOREKSI`), internal tervalidasi, ditolak, dan sedang berlangsung.

**Gabungan tervalidasi = SPS + internal tervalidasi − internal tervalidasi yang sudah terwakili di SPS** (ditautkan TL atau APKT sama dengan `id_gangguan`). Laporan belum tervalidasi tidak pernah dihitung dan bukan label ML yang sah. Riwayat SPS tidak memiliki POSKO, sehingga angka SPS/gabungan tidak ditampilkan saat filter POSKO dipakai.

## 7. Web Admin

Menu **Pekerjaan → Laporan Gangguan** (`/admin/gangguan`):

- kartu ringkasan, tab Semua internal / Sedang berlangsung / Sudah pulih / Antrean validasi TL / Riwayat SPS;
- filter tanggal (WIB), penyulang, POSKO, penyebab (termasuk "belum diketahui"), sumber, status validasi;
- label `INTERNAL` vs `SPS` jelas; tanggal terbaca WIB, tanpa ISO mentah;
- detail: waktu, lokasi/aset, uraian, kemungkinan duplikat, foto, riwayat status & koreksi, aksi TL, tautan SPS, tindak lanjut;
- entri cadangan TL (`/admin/gangguan/create`) dengan alasan wajib (audit);
- ekspor CSV sesuai filter (`/admin/gangguan/ekspor`), teks dilindungi dari formula injection.

## 8. Skema (aditif, tanpa backfill)

- `incident_reports`, `incident_report_events`, `incident_report_media` — lihat §3.
- FK: `poskos`, `penyulangs` (restrict), `field_teams`/`users`/`work_orders` (set null), `keypoints` (restrict). Unik: `code`, `client_request_id` (laporan dan event), `storage_path`. Index: (`posko_id`, `occurred_at`), (`penyulang_id`, `occurred_at`), (`validation_status`, `occurred_at`), `apkt_number`, `linked_gangguan_id`, (`incident_report_id`, `created_at`).
- **Pemeriksaan:**
  - `up/down/up` lulus pada SQLite `:memory:` terisolasi; tabel WP-05 utuh setelah rollback.
  - Pretend PostgreSQL di `ulp_sribhawono_dev` (`APP_ENV=local`, satu-satunya migrasi tertunda): 30 statement — 3 `create table`, 7 `create index`, 17 `add constraint`, 3 `add primary key`. Semuanya pada tabel baru; tidak ada tabel lama yang disentuh. **Tidak diterapkan.**
- **Rollback:** `down()` menghapus tiga tabel baru beserta isinya. Jalankan hanya sebelum ada data operasional; setelah dipakai, rollback berarti kehilangan laporan internal.
- **Tanpa skema:** halaman Admin tetap tampil (riwayat SPS), daftar mobile kosong dengan `meta.available=false`, kiriman baru → 503 `INCIDENT_SCHEMA_UNAVAILABLE` (tidak diterima lalu dibuang).

## 9. Pengujian

- `tests/Feature/Operations/IncidentReportWp06Test.php`: 8 tes, SQLite `:memory:`.
- Cakupan: laporan tanpa WO/PASILA; berlangsung; pulih; durasi; penyebab tidak diketahui; APKT opsional; validasi waktu; validasi TL, minta koreksi, koreksi POSKO, tolak beralasan; riwayat event dan audit; isolasi POSKO/peran dan flag; retry identik; rekonsiliasi setelah timeout; kunci sama isi beda; duplikat ditandai; analitik tanpa hitung ganda; tautan SPS; riwayat SPS utuh; ekspor mengikuti filter; entri cadangan TL; skema tidak ada.
- Konkurensi PostgreSQL **tidak** diuji (kode laporan memakai retry pada bentrok unik; idempotensi memakai unique index).

## 10. Keputusan terbuka

- Penerapan migrasi WP-06 dan aktivasi `INCIDENT_REPORTING_ENABLED` untuk UAT: **Rafi**.
- Daftar penyebab gangguan resmi (`INCIDENT_CAUSE`): **TL/PLN**.
- Apakah validasi TL menjadi prosedur resmi, dan apakah pemulihan setelah validasi wajib divalidasi ulang: **Rafi/PLN** (default §4).
- Penentuan section dari tiang/keypoint: menunggu WP-07 (pemetaan section–POSKO) — saat ini tidak diisi otomatis.
- Format Excel/PDF dan peta dengan peta dasar: pending (§1).

## 11. Catatan penerapan migrasi (DB development lokal)

- Target diverifikasi: `APP_ENV=local`, PostgreSQL 18.7 lokal, `ulp_sribhawono_dev`, schema `public`.
- Snapshot read-only sebelum: 69 tabel (jumlah baris + hash isi per tabel).
- Pretend `--path` khusus WP-06: 30 statement (3 create table, 7 index, 17 constraint, 3 primary key), semuanya pada tabel baru. Tipe kolom referensi cocok (`poskos`/`field_teams`/`penyulangs`/`work_orders` uuid, `keypoints`/`users` bigint).
- Apply `--path` khusus WP-06: batch 16. Diverifikasi: `incident_reports` 34 kolom / 7 FK / 2 unique / 8 index, `incident_report_events` 3 FK / 1 unique, `incident_report_media` 3 FK / 1 unique; tidak ada constraint yang tidak tervalidasi; ketiga tabel kosong.
- Snapshot sesudah: hanya tiga tabel baru (kosong) dan `migrations` yang berubah. Tidak ada backfill.
- Smoke read-only (transaksi `READ ONLY`): halaman Laporan Gangguan, validasi, riwayat SPS, form, ekspor, dasbor, Master Data HTTP 200.

## 12. Penutupan gap (14 Desember 2026)

- **Dedup saat validasi TL** (tidak ada penggabungan otomatis):
  - nomor APKT yang sama dengan laporan internal lain yang sudah DISETUJUI ditolak keras (`INCIDENT_DUPLICATE_APKT`);
  - laporan internal tervalidasi lain di penyulang dan jendela waktu yang sama, atau riwayat SPS di hari dan penyulang yang sama yang belum ditautkan, menahan validasi (`INCIDENT_POSSIBLE_DUPLICATE`) sampai TL mencentang "kejadian berbeda". Konfirmasi tercatat di catatan validasi.
- **Analitik:**
  - `IncidentReader::breakdown()` per bulan, penyulang dan penyebab memisahkan legacy SPS, internal tervalidasi baru, internal tervalidasi yang tumpang tindih SPS, internal belum tervalidasi, dan gabungan tanpa hitung ganda;
  - halaman Analitik tab Gangguan menampilkan panel gabungan, sedangkan tabel lama tetap SPS-only;
  - `validatedEvents()` menjadi satu-satunya sumber label baseline WP-08: legacy + internal DISETUJUI yang tidak tumpang tindih, tanpa laporan yang belum tervalidasi.
- Setelah koreksi atau pemulihan, laporan kembali MENUNGGU dan otomatis keluar dari angka tervalidasi sampai divalidasi ulang. Label dataset ML (`DatasetSourceReader`) **tidak** diubah.
- **Peta Jaringan:**
  - layer "Gangguan internal" (default mati) dengan sub-filter "hanya tervalidasi";
  - popup menampilkan waktu, pemulihan, penyulang, POSKO, aset/tiang, penyebab, status validasi, dan tautan detail;
  - koordinat di luar wilayah operasi tidak ditampilkan (dihitung `incident_internal_unmapped`); laporan DITOLAK tidak ditampilkan;
  - tanpa GPS live, dan susunan default peta tidak berubah.
