# Sprint 08 — Kualitas Data Operasional, Keamanan Sync SPS, Kesiapan Generator, Gerbang ML

Status: checkpoint Sprint 08 setelah review (Sprint 09 fase B). Semua fitur baru BACA SAJA.
Angka di dokumen ini adalah agregat hasil observasi baca-saja DB lokal `ulp_sribhawono_dev` pada
11 Des 2026 (shift A), bukan data sumber PLN; tidak ada baris PLN di repositori.

## 1. Kualitas Data (Web Admin `GET /admin/kualitas-data`)

Satu halaman, tiga tab, menu **Data → Kualitas Data**. Seluruh pembacaan berjalan di
`ReadOnlySnapshot` (REPEATABLE READ READ ONLY, selalu rollback). Tidak ada form, tidak ada aksi
persetujuan, tidak ada penulisan. Pagination di server (25 baris); browser hanya menerima ringkasan
dan satu halaman drill-down. Ditampilkan: waktu observasi, sinkron APKUK terakhir, impor vegetasi.

| Tab | Service | Isi |
|---|---|---|
| APKUK | `App\Services\DataQuality\ApkukDataQuality` | klasifikasi per laporan aktif memakai `ApkukCandidateService` + `SectionPoskoMap` yang sama dengan generator |
| Mapping Section | `App\Services\DataQuality\SectionMappingSimulation` | alias USULAN, bukti, POSKO usulan, kandidat terlepas, perubahan distribusi WO (simulasi) |
| Vegetasi | `App\Services\DataQuality\VegetationDataQuality` | identitas, tiang, Section via tiang, PIC, kelengkapan jarak, nilai mentah DT-8, riwayat WO ROW, risiko |

Klasifikasi APKUK (urutan prioritas): `TERIKAT_WO` → `TERTAHAN_KONFLIK` (menunggu rekonsiliasi /
laporan ganda ambigu / konflik mapping) → `BUKAN_LAPORAN_TERBARU` → `ANOMALI_KEBUTUHAN` →
`TIDAK_ELIGIBLE` → `ELIGIBLE` / `TERTAHAN_MAPPING`. Anomali kebutuhan = perlu klarifikasi pemilik
data, bukan kesalahan pasti. Status mapping: `TERVERIFIKASI_SECTION_PIC`, `ALIAS_AKTIF`,
`ALIAS_USULAN` (hanya "bila disahkan"), `TIDAK_TERBUKTI`.

### Angka aktual (11 Des 2026)

APKUK: 4731 laporan aktif; ELIGIBLE terpetakan 122 (semua PUGUNG); TERTAHAN_MAPPING 134
(semua SECTION_TIDAK_DIKENAL); TERTAHAN_KONFLIK 15 (LAPORAN_GANDA_AMBIGU); TERIKAT_WO 1;
BUKAN_LAPORAN_TERBARU 13; ANOMALI_KEBUTUHAN 1210; TIDAK_ELIGIBLE 3236. Kandidat sah = 256.

Anomali (laporan terbaru per tiang; dalam kurung termasuk laporan lama):
BELUM EKSEKUSI dengan kurang_bh = 0: 1057 (1065); SELESAI dengan kurang_bh > 0: 100; kurang_bh
kosong: 52; kurang_bh negatif: 1. Seluruh 1065 baris BELUM EKSEKUSI/kurang 0 bersumber
`APPSHEET_LAMA`, 1063 tiang berbeda, tidak ada kurang_bh NULL. **Angka 456 lama: BELUM TERVERIFIKASI.**
Tidak ada bukti query, filter, atau denominatornya di repositori maupun dokumen; satu-satunya "456"
di dokumen adalah `SESAAT 456` (sifat gangguan, WEB_ADMIN_DATA_FIELD_AUDIT) yang tidak terkait APKUK.
Cakupan angka baru: laporan aktif (`sourceActive`), status BELUM EKSEKUSI, `kurang_bh = 0`;
1057 = laporan terbaru per tiang, 1065 = termasuk laporan lama.

Klasifikasi diuji sama dengan generator (dry-run lokal: eligible PUGUNG 122 dan tertahan 134 di
keduanya; uji `test_classification_matches_generator_dry_run`).

Alias USULAN (simulasi; tidak ada yang aktif):

| Penyulang | Alias → canonical | POSKO usulan | Tertahan kini | Terlepas bila disahkan |
|---|---|---|---|---|
| REOG | REC BRAJA DEWA → RECLOSER BRAJA DEWA | WAY JEPARA | 114 | 114 |
| REOG | REC ULP SBW → RECLOSER ULP SBW | SRIBHAWONO | 0 | 0 (123 laporan, tidak ada kebutuhan) |
| KUNINGAN 2 | REC SUKRI BALAK → RECLOSER SUKRI BALAK | PUGUNG | 13 | 13 |
| BEDANA | REC SIMPANG PUGUNG → RECLOSER SIMPANG PUGUNG | PUGUNG | 7 | 7 |

Kandidat tertahan di luar keempat alias: 0. Distribusi shift 11 Des A bila disahkan: WAY JEPARA
eligible 0 → 114, rencana 0 → 6; PUGUNG eligible 122 → 142, rencana tetap 5 (1 slot terisi).
Rencana = min(slot kosong, eligible); kuota adalah batas maksimum.

Vegetasi: 16983 pohon, 16983 ID unik; tiang tidak ditemukan 6; **penyulang pohon berbeda dengan
penyulang tiang 356** (kepemilikan tidak diturunkan); tiang tanpa Section 6455; Section ambigu 0;
Section tidak ada di SECTION_PIC_RAW 4511; Section + POSKO PIC terbukti 5655. ID tiang ASSET_RAW
diperiksa (bukan diasumsikan) unik: 17350 ID, 0 ID di >1 baris, 0 ID di >1 penyulang. Jarak pohon
numerik 16983/16983; jarak_aman/jarak_bahaya/tanggal periksa terisi 16983. Referensi pertumbuhan
dan jarak: 0 (terverifikasi 0). Semantik jarak kabel: UNVERIFIED. WO ROW aktif pada 1 pohon, 0 selesai,
0 dibatalkan (WO dibatalkan tidak dihitung sebagai pekerjaan). Risiko: **UNKNOWN 16983** (ringkasan
dan setiap baris drill-down); risiko tervalidasi tidak ditampilkan sebagai nol (null = belum dihitung).

Performa halaman (DB lokal, transaksi REPEATABLE READ READ ONLY, 11 Des 2026): APKUK ±2,0 s / 20
query; mapping ±3,3 s / 36 query (termasuk dry-run generator); vegetasi ±0,8–0,9 s / 19 query; jumlah
query tetap untuk halaman berapa pun (tanpa N+1), 0 penulisan. Pagination dilakukan di PHP, bukan SQL:
seluruh baris dibaca sekali untuk ringkasan, tetapi hanya baris halaman yang disimpan.

Observasi mentah (tanpa interpretasi, DT-8 belum dijawab): `jarak_aman_raw` hanya bernilai 100 /
3 / 2 / 1 dan jumlahnya sama persis dengan kondisi Baik / Cukup / Kurang / Buruk
(8816 / 5972 / 1472 / 723). Kode pertumbuhan 1–4: 6794 / 5949 / 1080 / 3160. Pertanyaan untuk
pemilik data: apakah `jarak_aman` adalah kode kategori kondisi, bukan jarak dalam meter.

## 2. Keamanan sync SPS

| Risiko | Kondisi sekarang | Sprint 08 |
|---|---|---|
| Baris sumber berubah | gangguan: upsert; APKUK: plan `updates` + batas `max_updated` | gangguan: selisih kolom per ID; APKUK: dampak kebutuhan/kepemilikan |
| Baris hilang dari sumber | gangguan: tidak dihapus, tidak terlihat; APKUK: antrean rekonsiliasi; keypoint: sync dibatalkan | gangguan: daftar "hilang dari sumber (tetap disimpan)" |
| Baris sumber ganda | gangguan & keypoint: sync dibatalkan; APKUK: identitas ditahan | diuji (gangguan) |
| Klasifikasi gangguan berubah | tertimpa diam-diam | ditandai "klasifikasi penyebab berubah" + perlu tinjauan |
| Mapping Section berubah | dibaca ulang tiap evaluasi; WO memegang salinan | tidak berubah |
| Identitas aset berubah | APKUK: `held` (perlu keputusan Admin); keypoint: abort | tidak berubah |
| Kebutuhan APKUK berubah | `updates` | dampak `need_changed` di dry-run |
| Kandidat terikat WO aktif | sync hanya mengubah `apkuks`; `work_order_apkuk_targets` menyimpan salinan sumber | dry-run mencantumkan WO aktif yang terdampak |
| Aset punya histori kerja | tidak terlihat | `with_work_history` di dry-run |
| Sync gagal sebagian | transaksi; APKUK `apkuk_sync_runs` FAILED + stage | tidak berubah |
| Sumber kosong karena koneksi | gangguan < 2 baris → gagal; APKUK < 2800 → gagal; keypoint ketat | diuji (gangguan: kosong, header saja) |
| Header/skema berubah | gangguan, keypoint, APKUK memeriksa header | diuji (gangguan) |

Tambahan kode: `App\Services\Sync\GangguanSyncDiff` (fungsi murni; normalisasi per tipe kolom:
decimal pada skala skema, tanggal per hari, teks apa adanya sehingga kode "07" ≠ "7"; baris sumber
tidak valid dipisah dari baris hilang) dipakai `gangguan:sync` (dry-run dan nyata, sebelum upsert);
`App\Services\Apkuk\ApkukSyncImpact` (updates, missing, returned, held; perubahan kolom kepemilikan
dibedakan dari perubahan POSKO terbukti; WO dibatalkan bukan histori) dipakai `apkuk:sync --dry-run`. Keduanya hanya melaporkan; aturan blokir baru tidak ditambahkan karena belum
ada keputusan bisnisnya. Belum ada: run log untuk gangguan/keypoint, pengaman penurunan jumlah
gangguan bila tabel < 100 baris.

## 3. Kesiapan generator

| Jalur | Kuota | Manual WO | Bukti uji |
|---|---|---|---|
| APKUK SPS (legacy, flag `apkuk_generator=false`) | 6 / POSKO / shift | **ikut menempati slot** bila dibuat sebelum generate; boleh melebihi 6 sesudahnya | `ApkukShiftGeneratorTest` 141, 448, 460, 474 |
| APKUK INSPEKSI (pilot) | 6 SYSTEM / POSKO / shift | tidak mengurangi slot SYSTEM | `InspectionFullGeneratorPilotTest` 81, 263 |
| ROW harian (pilot) | 10 SYSTEM / tim / hari | tidak mengurangi | `RowDailyGeneratorPilotTest` 56, `RowInspectionPlanTest` 106, `RowPlanningReadOnlyPreviewTest` 71 |

Konflik semantik untuk Rafi: jalur legacy menghitung WO manual dalam slot sistem (keputusan H,
29 Okt 2026), jalur INSPEKSI/ROW tidak. Docblock `ApkukShiftQuota` masih menyebut manual diperiksa
`assertSlotAvailable`, padahal kode (`ApkukWorkOrderService`, `WorkOrderEditor`) melewatinya untuk
`ADMIN_MANUAL`. Semantik **tidak diubah** karena belum jelas apakah legacy masih jalur operasional;
perilaku sekarang dipaku oleh uji yang ada. Idempotensi, cegah duplikat (unique
`active_target_key` + `WO_AKTIF`), dan kunci kuota (advisory PostgreSQL) sudah diuji. Tidak ada
generator kedua, tidak ada aktivasi.

## 4. Gerbang validasi ML (`php artisan ml:validation-gate [--json]`)

`App\Services\Ml\Validation\MlValidationGate`, baca saja, tanpa artefak. MET / NOT_MET / UNDEFINED
(UNDEFINED = butuh keputusan ML-0, tidak dikarang). `training_ready=false`,
`point_in_time_valid=false`, `operational_approved=false` selalu. Ambang 2 capture dan 12 bulan matang
adalah USULAN SEMENTARA, bukan kriteria yang disahkan; ketersediaan data dipisah dari kelengkapan
observasi.

Hasil lokal 11 Des 2026: data gangguan 534 kejadian, 2026-01-01 s.d. 2026-11-30, 11 bulan, tanpa
bulan kosong (MET — cakupan pencatatan tetap belum diverifikasi); penyebab kosong 90 (label NOT_MET);
capture PIT 1 (NOT_MET, butuh ≥ 2); perkiraan bulan matang 9 < 12 (NOT_MET); kontrak fitur
point-in-time NOT_MET; kontrak temporal MET; baseline MET (1 run tersimpan); checklist penerimaan
UNDEFINED. Tujuan: prediksi risiko NOT_MET, prioritisasi kandidat UNDEFINED, efektivitas
pemeliharaan NOT_MET (WO selesai: 0). Fold uji ML-02 tidak dipakai untuk tuning ulang.

### Kebutuhan data historis

- **Rentang**: minimal 12 bulan matang berurutan (satu siklus musiman) + horizon label; sekarang 9.
- **Periode tidak lengkap**: konfirmasi pemilik data bahwa setiap bulan Jan–Nov 2026 tercatat penuh;
  impor gangguan sebelum 2026 bila ada.
- **Kolom wajib**: id_gangguan, tanggal + jam lepas/masuk, penyulang, peralatan/keypoint pemutus,
  no_tiang, penyebab + kode + sifat + jenis hewan.
- **Identitas aset/Section**: Section kejadian dari keypoint pemutus (perlu disahkan); id tiang
  stabil antara gangguan, APKUK, ASSET_RAW, dan WO.
- **Stempel waktu**: waktu kejadian, waktu observasi/pencatatan, waktu koreksi penyebab (sekarang
  hanya `created_at` = waktu muat). Capture PIT berkala menutup celah ini ke depan.
- **Riwayat mapping**: versi SECTION_PIC_RAW dan alias per tanggal (sekarang hanya kondisi terkini).
- **Riwayat pekerjaan**: WO selesai dengan target aset, tanggal selesai, dan hasil (untuk
  efektivitas pemeliharaan).

## 5. Pengujian

Baru: `tests/Feature/Admin/DataQualityTest.php` (8), `tests/Feature/Sync/SyncSafetyPreviewTest.php`
(5), `tests/Feature/Operations/ApkukSyncImpactTest.php` (1), `tests/Feature/Ml/MlValidationGateTest.php`
(3). Diubah: `AdminModuleAccessTest` (jumlah menu 21 → 22). SQLite in-memory, data sintetis.
