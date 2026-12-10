# ML-01 — Fondasi Dataset (BINATANG, Section × minggu)

Status: **fondasi dataset riset, bukan model.**
- `training_ready = false` sampai ML-0 disahkan. Keputusan ML-0 dicatat di dokumen keputusan internal, yang tidak disimpan di Git.
- Jenis dataset: **`RETROSPECTIVE_RESEARCH`**, dengan `point_in_time_valid = false` (lihat §Batas).

## Menjalankan

```powershell
# backend/, PostgreSQL development utama, APP_ENV=local
& $php artisan ml:dataset-snapshot --dry-run     # ringkasan saja
& $php artisan ml:dataset-snapshot               # tulis artefak
& $php artisan ml:dataset-snapshot --horizon=60  # kandidat horizon lain
```

Guard lingkungan (`MlDatasetEnvironment`) hanya mengizinkan dua sumber:
- APP_ENV=local pada database utama `127.0.0.1:5432/ulp_sribhawono_dev` dengan skema `public`. Identitas ini diverifikasi juga ke server PostgreSQL.
- APP_ENV=testing pada SQLite `:memory:`.

Gladi, demo, Neon/Railway, produksi, dan koneksi lain selalu ditolak. Guard ini lebih ketat daripada `LocalOperationalDatabase`, yang sengaja mengizinkan gladi/demo untuk provisioning.

Cara kerja:
- Semua bacaan berjalan dalam satu transaksi `REPEATABLE READ READ ONLY` yang selalu di-rollback.
- Artefak ditulis ke `backend/storage/app/private/ml-datasets/<dataset_version>/`, di luar Git.

## Artefak

| File | Isi |
|---|---|
| `rows.csv` | Satu baris per Section × `as_of_date` (Senin): fitur, label, status label |
| `events.csv` | Kejadian gangguan terpakai: tanggal, penyulang, kelas penyebab, Section, metode pencocokan |
| `schema.json` | Tipe dan definisi setiap kolom (`ml01.section_week.v2`) |
| `quality_report.json` | Kematangan label per bulan, profil ketersediaan dan cakupan, resolusi Section, duplikasi, penghalang training |
| `evaluation_contract.json` | Kontrak evaluasi temporal: fold rolling-origin dan baris yang di-purge |
| `manifest.json` | Versi, waktu snapshot, identitas kode, provenance + hash sumber, parameter, definisi cut-off, SHA-256 per file |
| `manifest.sha256` | SHA-256 `manifest.json` |

Reproduksibilitas:
- Data dan parameter yang sama menghasilkan isi dan `dataset_version` yang sama.
- Versi yang sudah ada tidak pernah ditimpa. Saat dipakai ulang, seluruh rantai hash diverifikasi:
  - `manifest.json` harus cocok dengan `manifest.sha256`;
  - versi dan `content_sha256` di manifest harus cocok;
  - setiap file di disk harus cocok dengan hash di manifest dan dengan isi yang baru dihitung.
- Bila salah satu tidak cocok, versi itu ditolak.

Identitas kode di manifest (`code_identity`):
- `git_head`: commit yang ter-checkout saat snapshot. Ini **bukan** bukti bahwa kode extractor ada di commit itu.
- `extractor_source_files` + `extractor_sources_sha256`: SHA-256 setiap file sumber yang menentukan isi dataset. Inilah identitas kode yang mengikat.
- `extractor_dirty`: status file-file itu di Git (`true`/`false`, atau `null` bila Git tidak dapat diperiksa).

## Definisi cut-off dan label

**Fitur:**
- Hanya kejadian dengan **tanggal kejadian** `< as_of_date`.
- Hanya kejadian yang Section-nya terpetakan.

**Label:**
- `1`: ada BINATANG terpetakan pada `[as_of_date, as_of_date + horizon)`.
- `0`: tidak ada kejadian, atau hanya penyebab lain. Selain itu tidak boleh ada kejadian BINATANG atau tanpa penyebab yang tak terpetakan pada penyulang yang sama.

**Label null (tidak pernah ditebak 0):**
- `IMMATURE`: jendela label melewati bulan terakhir yang labelnya matang. Bulan dianggap matang bila memenuhi semua syarat ini, berurutan dari awal histori:
  - sudah berakhir;
  - memiliki minimal satu kejadian;
  - porsi gangguan tanpa penyebab ≤ 5%.
- `AMBIGUOUS`: tidak ada BINATANG, tetapi ada gangguan tanpa penyebab pada Section ini.
- `AMBIGUOUS_UNRESOLVED`: tidak ada BINATANG terpetakan, tetapi pada penyulang yang sama ada kejadian BINATANG atau tanpa penyebab yang Section-nya tidak terpetakan. Kejadian itu bisa saja milik Section ini. Label positif tidak terpengaruh.
- Kejadian BINATANG tak terpetakan yang penyulangnya tidak dikenal dihitung di `summary.unresolved_binatang_events_unattributable`.

**Fitur dikecualikan:** kolom APKUK yang diperbarui di tempat (status, kebutuhan, Section), karena tidak ada versi per tanggal.

## Batas yang tidak dapat diatasi dari sumber

**Ketersediaan point-in-time (temuan A).**
- `tanggal kejadian < as_of_date` **tidak** membuktikan bahwa penyebab dan Section kejadian sudah diketahui pada `as_of_date`.
- `gangguans.created_at` adalah waktu baris dimuat ke sistem ini; seluruh histori dimuat retroaktif. Jadi tidak ada tanggal ketersediaan yang dapat dipercaya.
- Extractor tidak mengarang tanggal ketersediaan. Ia hanya memprofilkan `created_at` di `quality_report.json → source_quality.availability`.
- Akibatnya dataset hanya sah untuk **riset retrospektif**. Hasil evaluasinya bukan perkiraan kinerja operasional. Penghalang: `NO_POINT_IN_TIME_AVAILABILITY`.
- Dataset point-in-time operasional memerlukan sumber yang mencatat kapan setiap kejadian, penyebab, dan Section pertama kali diketahui. Sumber seperti itu belum ada.

**Cakupan observasi (temuan C).**
- `last_synced_at` hanya waktu sinkronisasi terakhir. Ia bukan bukti bahwa semua gangguan pada periode itu tercatat.
- Bulan tanpa kejadian berstatus `COVERAGE_UNKNOWN` dan menghentikan kematangan label.
- Kelengkapan pencatatan tetap tidak terverifikasi (`coverage.verified = false`, penghalang `COVERAGE_UNVERIFIED`).

**Kepemilikan Section kanonik (temuan G).**
- Hanya entri `SectionPoskoMap` tanpa alasan ditahan (`reason = null`) yang dipakai sebagai Section.
- Keypoint yang cocok dengan Section yang ditahan berstatus `SECTION_REFERENCE_NOT_VERIFIED`, dan Section itu tidak masuk grain. Section yang ditahan meliputi:
  - Section multi-penyulang, atau milik penyulang lain;
  - penyulang tidak dikenal;
  - Posko PIC kosong, tidak dikenal, atau ambigu.
- Penyulang yang tidak cocok berstatus `PENYULANG_MISMATCH`.
- Alias Section (USULAN maupun AKTIF) tidak dipakai untuk pencocokan, sehingga nama alias menjadi `UNKNOWN_SECTION`.

## Kontrak evaluasi (temuan D)

Jendela label mingguan 30 hari saling tumpang tindih. Karena itu:
- **Split acak dan group shuffle dilarang.**
- Hanya rolling origin (forward chaining): data latih selalu sebelum data uji, dan blok uji 4 minggu berurutan.
- **Purge:** baris latih wajib memenuhi `as_of_date + horizon ≤ awal blok uji` (gap = horizon). Baris di antaranya dibuang, tidak dipindah ke uji.
- Hanya baris `MATURE` dengan jendela fitur lengkap yang dievaluasi.
- Fold konkret untuk setiap snapshot ada di `evaluation_contract.json`.

## Minimisasi dan pengecualian

- **Kolom yang dibaca:** hanya kolom `gangguans` yang tercatat di `provenance.gangguans.columns_read`, ditambah referensi Section dan agregat aset.
- **Tidak dibaca:** nama petugas, akun, foto, uraian bebas, serta tabel transaksi operasional (WO, PASILA, INSPEKSI, laporan). WO simulasi seperti "UJI INTEGRASI" tidak mungkin masuk.
- **Sumber gangguan selain `PLN_PUSAT`** dikecualikan dan dihitung di laporan kualitas.
- **Penjaga di writer:** menolak nama kolom yang mengandung `petugas`, `user`, `foto`, `uraian`, `password`, `token`, dan sejenisnya.

## Penghalang training (selalu tercatat)

- `ML0_NOT_APPROVED`
- `SHORT_MATURE_HISTORY` (bila kurang dari 12 bulan matang)
- `NO_AS_OF_HISTORY`
- `SECTION_JOIN_UNVALIDATED`
- `NO_POINT_IN_TIME_AVAILABILITY`
- `COVERAGE_UNVERIFIED`

Angka per snapshot (baris, positif, fold) hanya ada di artefak privat dan tidak dicatat di Git.

## Kontrak eksperimen retrospektif (Sprint 04)

```powershell
& $php artisan ml:experiment-plan <dataset_version>            # validasi + rencana, tanpa menulis
& $php artisan ml:experiment-plan <dataset_version> --write    # simpan plan.json ke storage/app/private/ml-experiments/
& $php artisan ml:experiment-plan <dataset_version> --features=month,binatang_30d
```

Perintah ini hanya membaca artefak dataset, tanpa database. Ia tidak melatih model, tidak menghitung metrik, dan tidak pernah mengubah `training_ready`.

**Validasi dataset fail-closed** (`DatasetArtifactValidator`). Dataset ditolak, tanpa perbaikan otomatis, bila:
- ada file yang hilang;
- `manifest.json` tidak cocok dengan `manifest.sha256`, atau hash file tidak cocok dengan manifest;
- nama folder berbeda dengan `dataset_version`;
- schema bukan `ml01.section_week.v2` (artefak v1 lama otomatis ditolak);
- dataset bukan `RETROSPECTIVE_RESEARCH`/`point_in_time_valid=false`, atau `training_ready` bukan `false`;
- header `rows.csv` tidak cocok dengan parameter;
- label terisi pada baris yang bukan `MATURE`, atau label `MATURE` bukan 0/1.

**Fitur (allowlist eksplisit):**
- Diizinkan: `month`, `days_since_last_binatang`, `binatang_{d}d`, `all_causes_{d}d`.
- Selalu ditolak: `label`, `label_event_count`, `label_status`, serta kolom identitas/waktu (`section_id`, `section_key`, `penyulang`, `as_of_date`, `iso_week`) dan filter `feature_window_complete`.

**Split:**
- Rolling origin dari `evaluation_contract.json`: blok uji 4 minggu, minimal 8 minggu latih, maksimal 3 fold.
- Purge sebesar horizon.
- Indeks baris dimaterialisasi lalu diperiksa: tidak ada baris di latih dan uji sekaligus, tidak ada jendela label latih yang menembus blok uji, blok uji antar fold tidak tumpang tindih, dan tidak ada fold kosong.

**Reproduksibilitas:**
- `experiment_id` = hash dari versi kontrak, `dataset_version`, `content_sha256`, daftar fitur, dan parameter split.
- `plan.json` mencatat hash indeks latih/uji per fold dan `code_identity`.

Hasil eksperimen apa pun kelak hanya boleh dilaporkan sebagai riset retrospektif, bukan validasi point-in-time dan bukan dasar keputusan operasional.
