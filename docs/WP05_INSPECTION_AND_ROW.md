# WP-05 — INSPEKSI, Kolam Kandidat, Generator ROW, dan Observasi Vegetasi

Tanggal: 14 Desember 2026. Status: **implementasi lokal di `main`, belum di-push.**

Migrasi WP-05 `2026_12_16_000001_add_inspection_row_vegetation_wp05` **belum diterapkan** ke DB mana pun selain DB uji terisolasi. Penerapannya menunggu persetujuan terpisah dari Rafi. Tanpa migrasi, kode berjalan aman; lihat §8.

Dokumen ini mencatat keputusan development, **bukan pengesahan PLN**.

## 1. Status per bagian

| Bagian | Status |
|---|---|
| Validasi temuan INSPEKSI (ACC / tolak / **minta koreksi** / koreksi klasifikasi) | Implemented, Tested. Bekerja tanpa migrasi. |
| Kolam kandidat internal (status turunan) | Implemented, Tested. Bekerja tanpa migrasi. **Blocked by data:** DB dev belum memiliki temuan INSPEKSI internal, sehingga semua hitungan bernilai 0. |
| Integrasi temuan POSKO ke generator APKUK per shift | Implemented, Tested. Generator POSKO tetap mati (`APKUK_GENERATOR_ENABLED=false`). |
| Generator ROW harian (pukul 08:15, 10 WO SYSTEM per tim) | Implemented, Tested. **Not activated.** Ready for activation setelah migrasi WP-05 diterapkan, flag dinyalakan, dan Admin mengisi rencana tim + jenis kerja. |
| Kandidat ROW dari data vegetasi SPS | **Blocked by PLN decision** (referensi vegetasi belum disahkan) dan **blocked by data** (16.983 baris UNKNOWN). Tidak ada kandidat yang dibuat. |
| Observasi vegetasi append-only (laporan ROW dan temuan INSPEKSI) | Implemented, Tested. Butuh migrasi WP-05; tanpa migrasi, field vegetasi diabaikan. |
| Penilaian risiko vegetasi (ambang aman, satuan legacy, DT8, laju tumbuh, tanggal bahaya) | **Blocked by PLN decision.** Tidak diimplementasikan. |
| Aturan limpahan/susulan ROW | **Blocked by PLN decision.** Default konservatif berlaku (§4.4). |
| Web Admin: kolam kandidat, minta koreksi, pratinjau generator ROW, riwayat observasi | Implemented, Tested, smoke read-only HTTP 200. |
| API mobile: field vegetasi di laporan ROW dan temuan INSPEKSI, riwayat per ID POHON | Implemented, Tested. Flutter **tidak** diubah. |

## 2. Validasi temuan oleh TL Teknik

Temuan tetap mulai dari `MENUNGGU_VALIDASI`. Dari status itu, TL dapat:

- **ACC** (`DISETUJUI`). Tanpa WO tindak lanjut, temuan menjadi kandidat rutin. Dengan WO tindak lanjut, temuan menjadi penerbitan manual untuk kasus mendesak (perilaku yang sudah ada).
- **Tolak** (`DITOLAK`, alasan wajib).
- **Minta koreksi** (`PERLU_KOREKSI`, baru, alasan wajib). Temuan keluar dari kolam kandidat dan tidak dapat di-ACC sampai dikoreksi.

Koreksi klasifikasi dilakukan TL di detail inspeksi. TL mengisi tim tujuan, nomor tiang, dan kebutuhan APKUK. Temuan lalu kembali ke `MENUNGGU_VALIDASI`. Nilai lama dan baru tercatat di audit log. Foto, petugas, koordinat, dan waktu kunjungan tidak berubah.

`PERLU_KOREKSI` muat di kolom `validation_status` yang sudah ada (varchar 24), sehingga tidak perlu skema baru. Flutter tidak mem-parsing `validation_status` (sudah diperiksa), dan rekonsiliasi INSPEKSI hanya menambah kunci baru bila status itu ada.

Rute bebas dan laporan nihil tetap seperti sebelumnya. Kunjungan tanpa temuan wajib diberi catatan. Tidak ada pelacakan GPS langsung, dan tidak ada target jumlah temuan.

## 3. Kolam kandidat internal

`InspectionCandidatePool` menurunkan status dari data yang ada, tanpa kolom status kedua yang bisa menyimpang. Sumber datanya adalah validasi, rencana ROW Admin, tautan WO tindak lanjut, dan status WO.

| Status | Arti |
|---|---|
| Menunggu validasi / Perlu koreksi / Ditolak | Belum atau tidak boleh dipakai. |
| Disetujui (terbit manual) | HARSUS dengan keypoint. Tidak ada generator HARSUS, jadi penerbitan dilakukan manual. |
| Kandidat tersedia | POSKO dengan tiang dan kebutuhan sah serta penyulang aktif, **atau** ROW yang sudah punya rencana tim + jenis kerja dari Admin. |
| Sudah mendapat penugasan | WO tindak lanjut belum selesai. |
| Sudah ditangani | WO tindak lanjut `SELESAI` atau `SELESAI_DITERUSKAN`. |
| Tertahan (alasan) | Tim tujuan kosong, tiang/kebutuhan tidak sah, penyulang tidak aktif, klasifikasi ROW belum dipilih, lokasi tidak ada, HARSUS tanpa keypoint, atau WO tindak lanjut dibatalkan. |

Pemetaan Section–Posko, konflik target aktif, temuan ganda di satu tiang/titik, dan kuota tetap dinilai generator saat berjalan. Status "kandidat tersedia" bukan janji WO.

Penerbitan WO selalu menautkan `follow_up_work_order_id` di bawah kunci baris temuan. Satu temuan tidak dapat menghasilkan dua WO.

Halaman: **INSPEKSI → Kolam kandidat** (`/admin/inspeksi/kolam-kandidat`), ditautkan dari Antrean ACC.

## 4. Generator

### 4.1 POSKO (APKUK per shift)

`ApkukShiftGenerator` kini memasukkan temuan INSPEKSI POSKO yang di-ACC, lewat `InspectionFullCandidatePool` yang sudah ada:

- **Identitas target:** `penyulang + no tiang` (kunci yang sama dengan SPS).
- **Kepemilikan wilayah:** `SectionPoskoMap`. Bila tidak terpetakan, temuan ditahan dengan alasan.
- **Urutan:** temuan internal tervalidasi TL didahulukan, lalu kandidat SPS menurut ranking baseline. Ini keputusan development; bukan ranking ML.
- **Laporan SPS pada tiang yang sama** dengan temuan internal tidak direncanakan, sehingga satu tiang tidak menjadi dua WO. Kunci unik `active_target_key` juga menolak duplikasi di tingkat DB.
- WO dibuat sebagai `SYSTEM` dengan `apkuk_id = NULL`, `inspection_finding_id` terisi, dan entri ledger `GENERATOR`. Status log mencatat `origin=INSPEKSI`.
- Temuan internal tidak memerlukan sync SPS.
- Dapat dimatikan dengan `APKUK_GENERATOR_INSPECTION_CANDIDATES=false` (default `true`). Generator APKUK sendiri tetap mati.

### 4.2 ROW harian

`RowDailyGenerator` adalah promosi terkendali dari pilot V9/V12. Planner (`RowDailyPreviewPlanner`) dan rencana Admin (`RowInspectionPlanService`) dipakai ulang.

- **Jadwal dan kuota:** 08:15 WIB (`row.generator.run_at`), maksimal 10 WO SYSTEM per tim ROW aktif per hari operasional (08:00–08:00). WO manual Admin tidak mengurangi slot.
- **Kandidat:** temuan `DISETUJUI` dengan tim tujuan ROW, tanpa WO, dan dengan rencana tim + jenis kerja dari Admin. Tanpa rencana, temuan ditahan dengan alasan `BUTUH_JENIS_DAN_TIM_ROW`. Tidak ada klasifikasi RABAS/PANGKAS/TEBANG otomatis.
- **Konflik pohon/titik aktif:** `RowPointConflictGuard`. Temuan ganda di satu titik ditahan keduanya.
- **Idempoten:** klaim `row_daily_allocations` unik per tim + tanggal sebelum WO dibuat. Run ulang menghasilkan `ALREADY_DONE`. Kekurangan kandidat tidak diisi ulang otomatis.
- **Konkurensi:** kunci advisory ROW yang sama dengan WO manual (urutan: advisory, lalu baris temuan). Temuan dikunci dan dinilai ulang sebelum WO dibuat. Kandidat yang berubah dilewati dengan alasan dan tidak menggagalkan run.
- **Audit:** setiap eksekusi (pratinjau CLI atau generate) tercatat di `row_generation_runs` beserta ringkasan per tim dan daftar kandidat tertahan.
- **Pengaman:** flag `ROW_GENERATOR_ENABLED` (default `false`) dan skema WP-05. Run sebelum 08:15 menghasilkan `NOT_YET`; run setelah hari operasional berakhir menghasilkan `CUTOFF`.
- **Perintah dan scheduler:** `php artisan row:generate-daily [--date=] [--generate]`. Scheduler hanya terdaftar bila flag menyala (`routes/console.php`), tanpa catch-up otomatis.
- **Halaman:** ROW → Perencanaan → **Generator harian** (`/admin/row/generator`). Halaman ini hanya pratinjau, dibaca di dalam transaksi yang selalu di-rollback, dan menampilkan alokasi per tim, kandidat tertahan, flag, kesiapan waktu, dan riwayat run.
- **Akses environment:** perencanaan ROW sebelumnya hanya terbuka di dev lokal. Kini halaman juga terbuka bila flag generator menyala (keputusan aktivasi).

### 4.3 Vegetasi sebagai sumber kandidat

Tidak dipakai. Referensi vegetasi belum disahkan PLN, dan 16.983 baris berstatus UNKNOWN. Pratinjau menampilkan alasan ini. Tes memastikan baris UNKNOWN tidak pernah menjadi WO.

### 4.4 Limpahan/susulan ROW (default development)

WO ROW hari sebelumnya yang belum selesai **tidak** dihitung ke kuota hari ini dan **tidak** digenerate ulang. Titiknya tetap terkunci oleh target aktif. Aturan POSKO sengaja tidak disalin. Aturan ini perlu keputusan Rafi/PLN.

## 5. Observasi vegetasi

Tabel `vegetation_observations` bersifat append-only. Model menolak update dan delete.

- **Identitas:** ID POHON stabil (`POHON:<id>` dari target WO), bukan id baris staging.
- **Sumber laporan ROW `PEKERJAAN_SELESAI`:**
  - foto BEFORE/AFTER wajib (aturan laporan yang sudah ada);
  - tindakan = jenis WO;
  - waktu = `occurred_at`;
  - petugas/tim dari laporan;
  - relasi WO dan laporan;
  - satu observasi per laporan (unik).
- **Sumber temuan INSPEKSI:** relasi ke temuan dan kunjungan. Observasi dicatat saat kunjungan diterima, sebelum validasi TL. Status validasi temuan ditampilkan di riwayat.
- **Kondisi sebelumnya:** disalin ke `previous_snapshot`. Isinya observasi internal terakhir, atau bila belum ada, baris SPS mentah apa adanya. SPS tidak pernah diubah. Rantai riwayat tersimpan di `previous_observation_id`. Pada PostgreSQL, pencatatan diserialkan per ID POHON dengan advisory lock.
- **Jarak:** nilai mentah (`distance_raw`), angka (`distance_value`), dan satuan eksplisit `M` atau `CM`. Tidak ada konversi data legacy dan tidak ada ambang jarak aman. Jarak tanpa satuan ditolak (422).
- **Kondisi:** catatan teks petugas. Tidak ada kode risiko yang dikarang.
- **Halaman:** ROW → Observasi vegetasi (`/admin/vegetasi/observasi?id_pohon=`). Data internal dan data SPS legacy (mentah) ditampilkan terpisah, dengan peringatan bahwa halaman ini bukan penilaian risiko.

Pencatatan kondisi aktual (WP-05) dipisahkan dari penetapan risiko menurut standar PLN, yang belum ada.

## 6. Skema (aditif, tanpa backfill)

- `row_generation_runs`: audit run generator ROW.
- `row_daily_allocations`: unik `(operational_date, field_team_id)`.
- `vegetation_observations`:
  - unik `work_order_report_id` dan unik `inspection_finding_id`;
  - index `(id_pohon, observed_at)`;
  - FK ke tabel sendiri dipasang setelah PK.

**Pemeriksaan migrasi:**

- `up/down/up` lulus pada SQLite `:memory:`.
- Pretend di `ulp_sribhawono_dev`: 19 statement, seluruhnya `create table`, `create index`, `add constraint`, atau `add primary key`.
- Pretend pertama menemukan cacat nyata, yaitu FK ke tabel sendiri dibuat sebelum PK (ditolak PostgreSQL). Cacat ini sudah diperbaiki sebelum dokumen ini ditulis.
- Status: **pending, tidak diterapkan.**

## 7. Pengujian

- `tests/Feature/Operations/InspectionRowWp05Test.php`: 10 tes, SQLite `:memory:`.
- Cakupan:
  - status kolam;
  - minta koreksi dan koreksi;
  - temuan menunggu, ditolak, atau perlu koreksi tidak masuk generator;
  - generator POSKO tanpa SPS, tanpa duplikasi tiang, idempoten, dan bisa dimatikan;
  - flag dan scheduler ROW mati secara bawaan;
  - kuota 10 per tim, WO manual di luar kuota, idempoten;
  - `NOT_YET`/`CUTOFF`;
  - konflik titik aktif;
  - UNKNOWN tidak diklasifikasi;
  - observasi dengan satuan, data SPS mentah, rantai riwayat, dan append-only;
  - retry/replay dan payload berbeda (422);
  - isolasi peran;
  - klien lama tanpa field vegetasi;
  - skema tidak ada.
- Konkurensi PostgreSQL **tidak** diuji. Klaim unik dan kunci advisory dirancang untuk itu, tetapi belum dibuktikan pada PostgreSQL.

## 8. Tanpa migrasi WP-05

- Kolam kandidat, minta koreksi, dan integrasi POSKO bekerja.
- Pratinjau generator ROW bekerja, tetapi `--generate` gagal dengan pesan bahwa skema belum dipasang.
- Field vegetasi pada laporan dan temuan diterima tetapi diabaikan; laporan tetap tersimpan.
- Halaman riwayat vegetasi menampilkan "skema belum dipasang".
- Smoke read-only di DB dev (skema WP-05 belum ada): 15 halaman Admin HTTP 200 tanpa galat SQL. Snapshot semantik data bisnis identik sebelum dan sesudah smoke, sama dengan snapshot pasca-WP-04.

## 9. Keputusan terbuka

- Penerapan migrasi WP-05 ke DB dev lokal, lalu ke DB bersama: **Rafi**.
- Aktivasi `ROW_GENERATOR_ENABLED` dan scheduler: **Rafi**, setelah rencana ROW diisi dan joint test Android.
- Aturan limpahan/susulan ROW: **Rafi/PLN** (default §4.4).
- Urutan temuan internal vs SPS pada generator POSKO (default: internal dahulu): **Rafi**.
- Standar risiko vegetasi (ambang, satuan legacy, DT8, laju tumbuh, tanggal bahaya) dan pengesahan referensi vegetasi: **PLN**.
- Apakah observasi dari temuan INSPEKSI baru dianggap sah setelah ACC (saat ini tercatat saat diterima, dengan status validasi terlihat): **Rafi**.
