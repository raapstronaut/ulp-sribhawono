# SPS Data Utilization Matrix — Read-only Audit

Tanggal audit: 2026-12-06
Repository: `D:\PROJECT\ulp-sribhawono`
Scope: source code, migration, model, service, controller dan dokumentasi lokal.
Batasan: audit tidak mengakses Google Sheets/SPS, Neon, database production/pilot, atau API eksternal.

## Status dan batas bukti

Status di bawah ini dibedakan agar keberadaan mapping kode tidak disamakan
dengan bukti bahwa sinkronisasi runtime pernah berhasil:

| Status | Arti |
|---|---|
| `MAPPING_FOUND` | Nama tab/header dan target lokal ditemukan di source code/migration. |
| `RUNTIME_NOT_VERIFIED` | Ada command/reader, tetapi command tidak dijalankan pada audit ini. |
| `OPERATIONALLY_USED` | Model/kolom lokal dirujuk oleh service/controller operasional yang ditemukan. |
| `STORED_ONLY` | Data disimpan di staging/model, tetapi pemakaian operasional tidak terbukti. |
| `NOT_USED` | Tidak ditemukan pemakaian downstream yang relevan. |
| `UNPROVEN` | Tidak ada bukti lokal yang cukup untuk menyatakan mapping atau sinkronisasi. |

`MAPPING_FOUND` bukan bukti bahwa SPS saat ini telah tersinkron. Tidak ada
perintah import/sync yang dijalankan pada batch ini.

## Matriks utama

| SPS tab / kolom | Sync mapping lokal | Tabel/kolom target lokal (Neon tidak diverifikasi) | Model / service | Pemakaian Web Admin / WO / ML / PASILA | Status bukti |
|---|---|---|---|---|---|
| `APKUK_RAW`: `ID`, `Tanggal`, `Petugas`, `Penyulang`, `Section`, `No. Tiang/Gardu`, `Naik Dari`, `Terpasang bh`, `Kurang bh`, `Status`, `Koordinat`, `Foto` | `ApkukSourceReader` membaca range `"'APKUK_RAW'!A1:L"`; `ApkukSynchronizer` membuat `legacy_key` dari source ID + target pole, menyimpan `source_missing_at` dan `last_synced_at` | `apkuks`: `source_id`, `tanggal`, `petugas`, `penyulang`, `section`, `no_tiang`, `naik_dari`, `terpasang_bh`, `kurang_bh`, `status`, `koordinat`, `latitude`, `longitude`, `foto`, `source_missing_at`, `last_synced_at` | `Apkuk`, `ApkukSourceReader`, `ApkukSynchronizer`, `ApkukCandidateService`, target WO APKUK | Halaman APKUK, kandidat/reconciliation, peta, `WorkOrderApkukTarget`; adapter ML membaca target WO dan report, bukan source finding mentah | `MAPPING_FOUND`; `RUNTIME_NOT_VERIFIED`; `OPERATIONALLY_USED` |
| `KEYPOINT_RAW`: `PENYULANG`, `JENIS`, `NAMA`, `KOORDINAT`, `NOTE` | `SyncKeypoint` mem-parsing koordinat dan memberi `legacy_key`, sumber `SPS_BOS`, `source_row_number`, `last_synced_at` | Canonical `keypoints`: `legacy_key`, `penyulang`, `jenis`, `nama`, `latitude`, `longitude`, `note`, `source`, `source_row_number`, `last_synced_at` | `Keypoint`, `SyncKeypoint`, `LocationTargetResolver` | Master/map, target HARSUS, inspeksi dan resolver target; PASILA finding dapat merujuk keypoint, tetapi finding bukan candidate stop otomatis | `MAPPING_FOUND`; `RUNTIME_NOT_VERIFIED`; `OPERATIONALLY_USED` |
| `JTM_RAW`: `NO`, `ID JTM`, `PENYULANG`, `ID AWAL`, `NAMA AWAL`, `LATITUDE AWAL`, `LONGITUDE AWAL`, `ID AKHIR`, `NAMA AKHIR`, `LATITUDE AKHIR`, `LONGITUDE AKHIR`, `JENIS JARINGAN`, `JENIS PENGHANTAR`, `PANJANG JENIS PENGHANTAR`, `JARAK`, `FILE PENYULANG`, `BARIS EXCEL`, `TANGGAL SNAPSHOT` | `ImportSourceSheets` mendefinisikan header dan normalisasi row | `jtm_source_rows`: kolom raw endpoint, feeder, jaringan, penghantar, jarak, source row dan snapshot | `JtmSourceRow`, `ImportSourceSheets`; pemakaian downstream harus dibuktikan per consumer | Tidak ditemukan bukti bahwa row JTM menjadi ownership ROW/HARSUS, capacity, candidate stop PASILA, atau road-network travel matrix | `MAPPING_FOUND`; `STORED_ONLY` untuk tujuan ML/PASILA; runtime `UNPROVEN` |
| `ASSET_RAW`: `ID_ASET`, `NAMA_ASET`, `JENIS_ASET`, `PENYULANG`, `LATITUDE`, `LONGITUDE`, `STATUS`, `Foto`, `Section`, `Posko` | `ImportSourceSheets` menyimpan nilai raw dan source metadata | `asset_source_rows`: `id_aset_raw`, `nama_aset_raw`, `jenis_aset_raw`, `penyulang_raw`, `latitude_raw`, `longitude_raw`, `status_raw`, `foto_raw`, `section_raw`, `posko_raw` pada schema rebuild | `AssetSourceRow`, `ImportSourceSheets`, controller map/audit staging | Digunakan untuk visualisasi/audit staging; dokumentasi master menyebutnya raw/staging, bukan canonical asset master. Tidak dipakai adapter sebagai ownership atau candidate stop otomatis | `MAPPING_FOUND`; `STORED_ONLY`; `NOT_CANONICAL` |
| `VEGETASI_RAW`: `NO`, `NAMA POHON`, `UP3`, `ULP`, `PENYULANG`, `ID JTM`, `ID TIANG`, `NAMA TIANG`, `JENIS POHON`, `PERTUMBUHAN POHON`, `JARAK AMAN`, `JARAK BAHAYA`, `KONDISI`, `SECTION`, `EAM`, `LATITUDE`, `LONGITUDE`, `JARAK POHON`, `JARAK POHON SAAT INI`, `IZIN PADAM`, `IZIN TEBANG BAWAH`, `TANGGAL UPDATE`, `TANGGAL PERIKSA`, `TANGGAL PERKIRAAN BAHAYA`, `USER PEMBUAT`, `USER UPDATE`, `KETERANGAN`, `ID POHON` | `ImportSourceSheets` menyimpan raw source; `LocationTargetResolver` memakai `ID POHON` sebagai stable target key dan menolak ID ambigu/koordinat invalid | `vegetasi_source_rows`: raw vegetation fields dan source metadata | `VegetasiSourceRow`, `LocationTargetResolver`, ROW target validation dan preview planner; belum menjadi canonical territory/team ownership | `MAPPING_FOUND`; `RUNTIME_NOT_VERIFIED`; `OPERATIONALLY_USED` untuk target ROW; ownership tetap `UNVERIFIED` tanpa mapping resmi |
| `SECTION_PIC_RAW`: `PENYULANG`, `PEMUTUS`, `POSKO PIC` | `ImportSourceSheets` menyimpan grouping row; `SectionPoskoMap` membaca tanpa mengisi turun nilai kosong secara otomatis | `section_pic_source_rows`: `penyulang_raw`, `pemutus_raw`, `posko_pic_raw`, source row/snapshot metadata | `SectionPicSourceRow`, `SectionPoskoMap`, `SyncCoreTopologyMasters` | Sumber resmi Section→POSKO dan input topology; POSKO guard memakai mapping canonical ini | `MAPPING_FOUND`; `RUNTIME_NOT_VERIFIED`; `OPERATIONALLY_USED` |
| `MASTER_POSKO`: `POSKO_ID`, `POSKO`, `STATUS` | `ImportSourceSheets` menyimpan snapshot; `MasterPoskoSnapshot` memvalidasi; topology sync memakai identity resolver | `master_posko_source_rows`; identity operational ditulis ke `poskos` dan `posko_external_identifiers` oleh sync command | `MasterPoskoSourceRow`, `MasterPoskoSnapshot`, `PoskoIdentityResolver`, `SyncCoreTopologyMasters` | Master identity POSKO dan pivot POSKO–Penyulang; dipakai eligibility/ownership POSKO; sync runtime tidak dijalankan | `MAPPING_FOUND`; `RUNTIME_NOT_VERIFIED`; `OPERATIONALLY_USED` |
| SPS source metadata (`source row`, `snapshot`, `last_synced_at`, `source_missing_at`) | Diisi oleh reader/synchronizer/import staging sesuai sumber | Kolom metadata pada tabel terkait | Source readers/synchronizers dan model read-only | Berguna untuk availability/provenance, tetapi belum menjadi label supervised ML secara otomatis | `MAPPING_FOUND`; runtime freshness `UNPROVEN` |

## Jalur pemakaian yang terbukti

```text
SPS tab
  -> reader/import/synchronizer lokal
  -> staging atau canonical model lokal
  -> resolver/master/target/service
  -> Web Admin, Work Order, ML preview atau PASILA
```

- APKUK: source menjadi data APKUK dan dapat menjadi target WO; hanya WO resmi
  yang masuk antrean ML. Temuan/source yang belum menerbitkan WO tidak dihitung
  sebagai pekerjaan aktif.
- `SECTION_PIC_RAW` + `MASTER_POSKO`: dipakai untuk topology dan ownership
  POSKO. Ini tidak membuktikan adanya ownership generic ROW/HARSUS.
- Vegetasi dan keypoint menyediakan target material/canonical location melalui
  resolver masing-masing. Keduanya bukan bukti assignment team wilayah.
- `JTM_RAW` dan `ASSET_RAW` belum membuktikan adanya road-network matrix,
  service duration, shift capacity, atau route candidate PASILA.

## Tidak ditemukan / belum dapat dibuktikan

1. Tidak ada connector Neon atau runtime sync yang diverifikasi pada audit ini.
2. Tidak ada tabel/model lokal yang terbukti sebagai canonical territory ROW/HARSUS
   dengan aturan assignment team.
3. Tidak ada sumber resmi koordinat Kantor ULP Sribhawono yang terverifikasi
   untuk kontrak PASILA.
4. Tidak ada candidate-stop catalog PASILA yang dapat dipakai preview route.
   `PasilaFinding` tetap laporan temuan; adapter tidak mengubah semua finding
   menjadi stop.
5. Tidak ada road-network snapshot, `travel_minutes`, source, dan TTL yang
   tersedia secara lokal.
6. Tidak ada sumber universal effort, service duration, skill, atau capacity
   seluruh team.

## Consequence untuk Batch-01

- Dashboard workload boleh menampilkan jumlah WO aktif dan overdue yang terbukti
  dari snapshot, tetapi `capacity` tetap `UNKNOWN` tanpa sumber resmi.
- Priority preview tetap per lane. APKUK boleh mempertahankan baseline b2.1;
  ROW/HARSUS/P0 tidak mendapat bobot global yang belum disahkan.
- PASILA tetap `BLOCKED` bila candidate stop, destination, policy, atau
  road-network belum tersedia. Shift window hanya dipetakan bila WO memiliki
  work date dan kode shift resmi.
- Status `RUNTIME_NOT_VERIFIED` tidak boleh dipresentasikan sebagai “SPS sudah
  tersinkron”.
