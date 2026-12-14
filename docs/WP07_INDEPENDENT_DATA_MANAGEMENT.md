# WP-07 — Pengelolaan Data Mandiri (Independen dari SPS/AppSheet)

Tanggal: 14 Desember 2026. Status: **implementasi lokal di `main`, belum di-push.**

Migrasi WP-07 `2026_12_18_000001_add_data_independence_wp07` **sudah diterapkan** ke DB development lokal `ulp_sribhawono_dev` (batch 17) atas izin Rafi; lihat §8.

Dokumen ini mencatat keputusan development, **bukan pengesahan PLN**. SPS/AppSheet diposisikan sebagai sumber historis/transisi. Tidak ada data legacy yang dihapus, tidak ada sinkronisasi yang dijalankan, dan tidak ada alias usulan yang diterapkan.

## 1. Status per bagian

| Bagian | Status |
|---|---|
| C2 POSKO dan penyulang dikelola TL (tambah, ubah, nonaktif, hapus hanya tanpa riwayat, relasi penyulang–POSKO, audit) | Implemented, Tested. Skema tersedia di DB dev lokal; belum ada data internal yang dibuat. |
| C2 Tim, personel, jadwal shift/rotasi, kode referensi | Sudah ada sebelum WP-07 (Master Data). WP-07 memperluas pemeriksaan "sedang dipakai" ke tabel WP-05/WP-06. |
| C2 Identitas pohon (`vegetation_trees`) | Implemented, Tested. Baris SPS mentah tidak pernah diubah. |
| C2 Tiang, gardu, keypoint, aset jaringan | **Pending.** Tetap read-only dari sinkronisasi topologi/aset. Atribut teknis tidak boleh dikarang; butuh sumber data sah dari PLN sebelum dikelola internal. |
| C3 Review mapping Section–POSKO (pratinjau dampak, setujui/tolak/cabut, riwayat) | Implemented, Tested. Empat alias usulan **tetap USULAN**; 134 kandidat APKUK yang ditahan tetap ditahan. |
| C4 Kebutuhan APKUK internal tanpa SPS | Implemented (mekanisme WP-04/WP-05), Tested dengan tabel `apkuks` kosong. Tidak ada baris SPS palsu. |
| C5 Vegetasi internal | Identitas pohon: Implemented. Entri kondisi oleh TL: **Pending** (hanya lewat laporan lapangan WP-05). Tidak ada asumsi jarak aman/DT8/risiko; tidak ada rekomendasi TEBANG/PANGKAS/RABAS otomatis. |
| C6 Relasi aset | Implemented, Tested. Hanya padanan persis; data tak bertaut ditampilkan sebagai kondisi kualitas data. |
| C7 Workspace kualitas data dengan scheduler SPS mati | Implemented, Tested. |
| C8 Ekspor (WO+realisasi, temuan, gangguan, aset, vegetasi, riwayat per tim) | CSV: Implemented, Tested. Excel/PDF: **Pending** (tidak ada library di proyek; tidak menambah dependensi). |
| API mobile | **Tidak berubah.** Tidak ada `MOBILE_HANDOVER_WP07.md` karena tidak ada kontrak mobile baru. Flutter tidak diubah. |

## 2. Audit sebelum implementasi

- **Tim, personel, kode referensi, jadwal shift** sudah memiliki CRUD di Master Data dengan pemeriksaan "sedang dipakai" dan audit. Pemeriksaan tim diperluas ke `vegetation_observations`, `row_daily_allocations`, `incident_reports`, dan `incident_report_events.actor_team_id` (masing-masing dijaga `Schema::hasTable`). Kode referensi `INCIDENT_CAUSE` ikut dicek.
- **POSKO dan penyulang** berasal dari sinkronisasi (`topology:sync-core-masters`). Sinkronisasi menimpa nama/status penyulang lewat `updateOrCreate` dan menyamakan pivot POSKO. Inilah alasan kolom `managed_internally`.
- **Alias section** berasal dari `config/section_aliases.php` (4 entri, semuanya USULAN). Halaman kualitas data lama bersifat read-only.
- **Pohon** hanya ada sebagai baris mentah `vegetasi_source_rows`; tidak ada identitas internal.

## 3. Desain

### 3.1 Penanda kepemilikan

- `poskos.managed_internally` dan `penyulangs.managed_internally` (boolean, default `false`) menjadi `true` saat TL menyimpan baris lewat Web Admin.
- `SyncCoreTopologyMasters` **tidak menimpa** penyulang yang `managed_internally` (nama, status aktif, pivot POSKO dilewati). Penyulang lain tetap disinkronkan seperti semula. Bila skema belum ada, perilaku sinkronisasi persis sama dengan sebelum WP-07.

### 3.2 Identitas stabil dan penghapusan aman

- Kode POSKO, kode penyulang, dan ID pohon unik. Kode **tidak dapat diubah** setelah dipakai.
- Hapus hanya bila tidak ada riwayat (tim, WO, temuan, observasi, gangguan, pivot, dsb.) dan wajib beralasan. Selain itu hanya **nonaktif**.
- Semua perubahan tercatat di `audit_logs` (CREATED / UPDATED / DEACTIVATED / DELETED, sebelum/sesudah, aktor, alasan).

### 3.3 Keputusan alias (`section_alias_decisions`, append-only)

- Hanya alias yang terdaftar di `config/section_aliases.php` yang dapat diputuskan. Referensi (nomor nota dinas/BA) wajib, minimal 3 karakter.
- Keputusan: `APPROVED`, `REJECTED`, `REVOKED` (mencabut keputusan terakhir, kembali ke USULAN). Keputusan identik berturut-turut ditolak.
- Setiap keputusan menyimpan cuplikan pratinjau dampak (`impact`) dari `SectionMappingSimulation` saat diputuskan.
- `SectionAliasRegistry` menimpa status konfigurasi dengan keputusan DB terakhir: APPROVED → AKTIF (approval dengan sumber DB), REJECTED → TIDAK_SAH.
- Keputusan alias **tidak memindahkan** WO aktif dan **tidak menjalankan** APKUK apply. Penerapan ke kandidat tetap lewat proses APKUK terpisah yang tidak dijalankan di WP-07.

### 3.4 Kebutuhan APKUK internal (C4)

- Sumber: temuan INSPEKSI tervalidasi (kolam kandidat WP-05), temuan lapangan, dan pembuatan WO manual oleh TL (WP-04). Pencegahan target aktif ganda memakai pemeriksaan yang sudah ada: kolam kandidat menahan target dengan alasan `WO_AKTIF` (`InspectionFullCandidatePool`), dan `ApkukWorkOrderService` mencegah duplikasi lewat penilaian kandidat + unique index. WP-07 tidak menambah generator dan tidak menjalankannya.
- Uji memastikan kandidat tersedia dengan `apkuks` kosong dan tidak ada baris SPS yang dibuat.

### 3.5 Pohon (`vegetation_trees`)

- `origin = SPS_REF` bila ID pohon sudah ada di `vegetasi_source_rows`, selain itu `INTERNAL`. Baris SPS mentah tidak disentuh.
- Koordinat harus berpasangan. Penyulang opsional (FK restrict). Tidak ada atribut jarak, spesies baku, atau risiko yang ditebak.

### 3.6 Relasi aset dan kualitas data

- Halaman **Aset** mencari padanan persis berdasarkan `no_tiang`, `keypoint_id`, atau `id_pohon` di WO, temuan, observasi vegetasi, gangguan internal, dan riwayat SPS. Tidak ada tautan spekulatif (fuzzy/jarak).
- Tab **Kualitas** menampilkan status scheduler SPS (MATI/AKTIF), jumlah riwayat legacy, dan daftar data tak lengkap/tak bertaut (temuan tanpa keypoint maupun koordinat, POSKO aktif tanpa tim, penyulang aktif tanpa POSKO, dsb.). Semua dibaca dari DB lokal; tidak memanggil SPS.

### 3.7 Ekspor

- `/admin/data-internal/ekspor/{dataset}`: `work-orders`, `inspection-findings`, `incidents` (dialihkan ke ekspor WP-06), `assets`, `vegetation`, `team-history`.
- CSV UTF-8 + BOM, mengikuti filter (`from`, `to`, `field_team_id`, dll.) dan otorisasi Web Admin. Kolom kredensial/token tidak pernah diekspor (diuji).

## 4. Web Admin

Menu baru **Data Internal** (setelah Master Data; juga di workspace Jaringan): tab POSKO, Penyulang, Pohon, Alias Section, Kualitas, Ekspor, plus halaman Aset. Hak akses mengikuti modul admin yang ada; akun lapangan mendapat 403.

## 5. Migrasi

`2026_12_18_000001_add_data_independence_wp07` — **aditif saja**:

- `ALTER TABLE poskos / penyulangs ADD COLUMN managed_internally boolean NOT NULL DEFAULT false` (metadata-only di PostgreSQL ≥ 11; tidak menulis ulang tabel).
- `CREATE TABLE section_alias_decisions` (uuid PK, FK `decided_by_user_id` → users ON DELETE SET NULL, indeks `(penyulang, alias, created_at)`).
- `CREATE TABLE vegetation_trees` (uuid PK, unique `id_pohon`, FK `penyulang_id` → penyulangs RESTRICT, FK `created_by_user_id` → users SET NULL, indeks `(penyulang_id, is_active)`).

Bukti:

- PostgreSQL pretend (`--path` khusus WP-07, target `ulp_sribhawono_dev` lokal): 12 statement aditif, tidak ada perubahan pada data atau kolom lama. WP-06 dan WP-07 tetap **Pending** setelah pretend.
- SQLite in-memory up → down → up lulus; tabel WP-06 dan tabel inti tetap utuh saat rollback.

Rollback: `migrate:rollback --step=1` menghapus kedua tabel baru dan kedua kolom. Risiko: keputusan alias dan identitas pohon yang sudah dibuat ikut hilang. Penanda `managed_internally` hilang sehingga sinkronisasi transisi kembali boleh menimpa penyulang. Ekspor data sebelum rollback.

Perilaku tanpa skema: halaman Data Internal menampilkan peringatan skema belum tersedia; penulisan ditolak (`DATA_INDEPENDENCE_SCHEMA_UNAVAILABLE`, 503 untuk JSON / `errors.workflow` untuk web). Tidak ada respons sukses yang membuang data. Keputusan alias tidak dibaca sehingga status alias tetap dari konfigurasi.

## 6. Default development (bukan keputusan PLN)

- TL (akun admin Web Admin) adalah pemilik data internal. Belum ada pemisahan peran pemilik per POSKO.
- Referensi keputusan alias cukup teks bebas ≥ 3 karakter. Format nota dinas resmi belum ditentukan.
- Penghapusan hanya untuk data tanpa riwayat; selain itu nonaktif.

## 7. Menunggu keputusan

- **Rafi:** persetujuan penerapan migrasi WP-06 dan WP-07 ke DB dev utama; kapan scheduler SPS dimatikan permanen.
- **PLN/TL:** keputusan atas 4 alias usulan dan 134 kandidat APKUK yang ditahan; sumber sah tiang/gardu/keypoint untuk dikelola internal; standar kondisi vegetasi (jarak aman, DT8, kategori tindakan); kebutuhan format Excel/PDF.

## 8. Catatan penerapan migrasi (DB development lokal)

- Diterapkan setelah WP-06, terpisah, dengan pretend dievaluasi lebih dulu (12 statement aditif).
- Hash semantik `poskos` (6) dan `penyulangs` (16) tanpa kolom baru **identik** sebelum/sesudah; semua baris `managed_internally=false`. Tidak ada backfill.
- Diverifikasi: `section_alias_decisions` 1 FK + index, `vegetation_trees` 2 FK + unique `id_pohon` + index; keduanya kosong; batch 17; tidak ada migrasi pending.
- Smoke read-only: semua tab Data Internal, halaman Aset, ekspor aset dan WO HTTP 200; banner skema hilang; empat alias tetap tanpa keputusan (USULAN).

## 9. Penutupan gap (lanjutan, 14 Desember 2026)

Migration baru `2026_12_19_000001_add_internal_assets_and_apkuk_needs` (aditif): `network_assets`, `apkuk_internal_needs`, kolom `work_order_apkuk_targets.apkuk_internal_need_id`. Diterapkan di DB dev lokal `ulp_sribhawono_dev` pada 15 Desember 2026 (batch 18, izin Rafi, lihat catatan penerapan di bawah). SQLite up/down/up lulus, dan PG pretend berisi 16 statement aditif (2 tabel baru + 1 kolom nullable + FK/index). Tanpa skema, tab terkait menampilkan banner `data-internal-asset-schema-missing`, penulisan ditolak (`INTERNAL_ASSET_SCHEMA_UNAVAILABLE`), dan pool kebutuhan kosong. Alur lama tidak berubah.

**Penerapan 15 Desember 2026 (lokal saja).** Target diverifikasi: `APP_ENV=local`, `pgsql`, `ulp_sribhawono_dev` di 127.0.0.1. Snapshot read-only sebelum dan sesudah. Pretend `--path` khusus identik dengan evaluasi sebelumnya (16 statement aditif; tidak ada DROP/UPDATE/backfill). Diterapkan dengan `--path` spesifik sebagai batch 18. Verifikasi: `network_assets` dan `apkuk_internal_needs` ada dan kosong; unique `(asset_type, asset_code)`, unique `follow_up_work_order_id`, FK restrict ke `penyulangs`/`network_assets`/`work_orders`; kolom `work_order_apkuk_targets.apkuk_internal_need_id` nullable dengan FK restrict (2 baris lama bernilai NULL). Snapshot semantik (tanpa kolom baru) identik; selisih hanya tabel `migrations` (46 → 47) dan dua tabel baru. Tidak ada migration pending lain. Smoke read-only PostgreSQL: 40 halaman Admin HTTP 200 termasuk Data Internal (aset, kebutuhan APKUK) tanpa banner skema hilang.

### 9.1 Aset jaringan internal (tab **Aset Jaringan**)
- Jenis: TIANG_TM, GARDU, RECLOSER, LBSM, FCO. Identitas (jenis, kode) unik, kode dinormalisasi huruf besar.
- Provenance tercatat, bukan ditebak:
  - kode yang ada di `keypoints` (RECLOSER/LBSM/FCO) atau `asset_source_rows` (TIANG_TM/GARDU) dicatat `SPS_REF` + id baris sumber;
  - kode yang muncul lebih dari sekali di sumber ditolak (identitas ambigu);
  - penyulang yang berbeda dari sumber ditolak (konflik identitas).
- Data sinkronisasi tidak pernah diubah. `keypoints` tetap milik `keypoint:sync`, sehingga registri internal sengaja berada di tabel terpisah.
- Aset yang sudah dipakai WO atau kebutuhan APKUK: jenis, kode dan penyulang terkunci, tidak dapat dihapus, hanya dinonaktifkan.
- Tidak ada atribut teknis yang dikarang (hanya kode, nama opsional, koordinat opsional dalam wilayah operasi, referensi, catatan).
- Dipakai alur penugasan: form WO HARSUS punya sumber **Aset internal** (`target_type = ASET_INTERNAL`). Aset yang merujuk keypoint memakai kunci `KEYPOINT:{id}` yang sama, sehingga tidak ada dua WO aktif untuk aset yang sama lintas sumber.

### 9.2 Kebutuhan APKUK internal (tab **Kebutuhan APKUK**)
- TL mencatat: penyulang, tiang (atau aset TIANG_TM), jumlah 1–50, alasan/dasar, referensi, Section, koordinat. **Tidak ada baris `apkuks` yang dibuat.**
- Pencegahan hitung ganda (kunci = penyulang + tiang ternormalisasi):
  - satu kebutuhan terbuka per tiang;
  - ditolak bila tiang punya WO APKUK aktif atau temuan INSPEKSI POSKO tervalidasi yang belum menjadi WO;
  - laporan SPS lama BELUM EKSEKUSI di tiang yang sama hanya dapat digantikan dengan konfirmasi eksplisit (`supersede_legacy`). Jejaknya disimpan, laporan lama tidak diubah, dan generator tidak merencanakan WO SPS untuk tiang itu.
- Integrasi:
  - `ApkukNeedPool` masuk ke generator APKUK (sumber `TL`, alasan `KEBUTUHAN_DICATAT_TL`) setelah temuan INSPEKSI dan sebelum ranking SPS;
  - pemetaan POSKO memakai `SectionPoskoMap`; ditahan bila Section tidak terpetakan, WO aktif, atau tiang ganda;
  - WO manual dari halaman kebutuhan menghormati kuota shift dan validasi tim/POSKO.
- WO dari kebutuhan: `work_order_apkuk_targets.apkuk_id = null`, `apkuk_internal_need_id` terisi, `source_status = KEBUTUHAN_TL`; kebutuhan menjadi DITUGASKAN. Target ini tidak dapat diganti lewat "ganti target".
- Catatan: pilot generator INSPEKSI-penuh menganggap WO kebutuhan sebagai WO sistem lama, sehingga gerbangnya tetap tertutup (fail-closed).

### 9.3 Alias Section
Tidak berubah. 4 alias usulan tetap tanpa keputusan, 134 kandidat tetap ditahan, dan keputusan tetap memerlukan referensi, pratinjau dampak dan audit, tanpa memindahkan WO aktif.

### 9.4 Ekspor
- Setiap dataset kini tersedia sebagai **CSV**, **Excel (.xlsx)** dan **Cetak/PDF**:
  - Excel ditulis dengan `ZipArchive` bawaan PHP (`App\Support\Export\XlsxWriter`), tanpa dependensi baru;
  - Cetak/PDF adalah halaman HTML siap cetak (simpan sebagai PDF dari browser), dibatasi 2000 baris.
- Dataset baru: kebutuhan APKUK internal; dataset aset mencakup aset jaringan internal.
- Rekomendasi bila PDF berkas langsung diwajibkan: `barryvdh/laravel-dompdf`. Ini perubahan dependensi, sehingga menunggu persetujuan Rafi.

### 9.5 Dampak mobile
API tidak berubah. Feed WO HARSUS dapat memuat `target_type = ASET_INTERNAL` (label "Aset internal"). Target APKUK dari kebutuhan TL bernilai `apkuk_id = null`, seperti target dari temuan INSPEKSI sejak WP-05. Klien yang sudah menangani target tanpa `apkuk_id` tidak perlu diubah.
