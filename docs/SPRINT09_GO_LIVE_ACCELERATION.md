# Sprint 09 — Go-Live Acceleration (backend & Web Admin)

> Untuk review Rafi. Checkpoint Sprint 08 + perbaikan stabilitas PIT: `e644e5b`. Dokumen ini
> mencakup implementasi Sprint 09 dan final checkpoint-nya (publikasi artefak bersama, integritas
> preview, keandalan audit, preview APKUK, migration lokal).
> Angka berasal dari PostgreSQL lokal `ulp_sribhawono_dev` (dibaca dalam transaksi READ ONLY) per
> 11 Des 2026. Tidak ada sync, backup, restore, atau perubahan data SPS.

## A. Galat intermiten `PointInTimeCaptureTest` (sudah di checkpoint `e644e5b`)

- **Akar masalah (terbukti):** `rename()` folder `.tmp-*` → `pit-*` kadang gagal dengan
  `Access is denied (code: 5)`. Ini Windows, saat handle pada folder/isinya masih dipegang proses
  lain sesaat setelah ditulis. Verifikasi manifest/SHA-256 tidak pernah gagal. Pesan OS sebelumnya
  hilang karena handler error Laravel menelan warning `@rename`, sehingga `error_get_last()`
  kosong.
- **Belum terbukti:** proses pemegang handle. Antivirus dan indexer **tidak** dinyatakan sebagai
  penyebab.
- **Perbaikan:**
  - Verifikasi dan rename dibedakan.
  - Pesan OS ditangkap dengan handler lokal. Path absolut dibuang dari pesan.
  - Tujuan yang sudah ada tidak pernah ditimpa.
  - Retry terbatas, maksimal 5 percobaan dengan backoff 50·n ms, hanya untuk galat sementara
    Windows (code 5/32), dan hanya bila folder tmp masih utuh serta tujuan belum ada.
  - Galat lain gagal tertutup. Folder tmp tetap dibersihkan.
- **Uji:** sementara (dicoba ulang), tidak pernah pulih, permanen (tidak dicoba ulang), tujuan
  muncul saat publish (tidak ditimpa), manifest tidak sah, dan capture parsial tidak pernah menjadi
  baseline.
- **Hasil:** 8/8 eksekusi berturut-turut lulus (sebelumnya 3/8 pada suite yang sama). Stres 300
  capture nyata: 298 berhasil di percobaan 1, 2 di percobaan 2, 0 gagal.
- **Final checkpoint:** publikasi kini dipakai bersama lewat
  `App\Support\Filesystem\AtomicDirectoryPublisher` oleh capture PIT, `BackupWriter`, dan
  `DatasetSnapshotWriter`.
  - Galat filesystem dilempar sebagai `ArtifactPublicationException` (DESTINATION_EXISTS /
    PERMANENT / TRANSIENT_EXHAUSTED), terpisah dari galat verifikasi.
  - **Backup:** sebelum dipublikasikan diverifikasi `BackupVerifier` dengan ID yang diharapkan.
    Status media yang tercatat jujur (INCOMPLETE_MEDIA) tetap dipublikasikan, sedangkan artefak
    yang tidak utuh tidak. Sebelumnya: satu `@rename` tanpa retry dan tanpa cek tujuan.
  - **Dataset:** sebelum dipublikasikan diverifikasi rantai hash-nya. Sebelumnya: semua galat
    di-retry 5× (termasuk permanen) tanpa pesan OS. Versi sama yang dipublikasikan penulis lain
    dipakai ulang hanya bila rantai hash utuh.
  - Uji sintetis: `AtomicDirectoryPublisherTest` (5), `BackupFoundationTest` (+2),
    `MlDatasetSnapshotTest` (+1). Tidak ada backup fisik atau dataset aktual yang ditulis.

## C. Fondasi sync SPS terkendali (`gangguan:sync`, `keypoint:sync`, `apkuk:sync`)

| Bagian | Isi |
|---|---|
| Run log | Tabel `source_sync_runs` (pola `apkuk_sync_runs`). Migration `2026_12_11_000001` **diterapkan di `ulp_sribhawono_dev` lokal 11 Des 2026** (batch 11). Sebelum dan sesudah: 59 tabel lain identik (jumlah baris + checksum isi); yang bertambah hanya 1 baris `migrations` dan tabel kosong `source_sync_runs` (pkey, index `source,id`, index `status`). |
| Status | `STARTED` → `SUCCESS` / `FAILED` / `DRY_RUN`; mode APPLY / DRY_RUN. |
| Tahap gagal | `CONFIG`, `SOURCE_READ`, `SOURCE_VALIDATION`, `SNAPSHOT_GUARD`, `PREVIEW_BINDING`, `AUDIT`, `DATABASE` |
| Sidik preview | sumber ternormalisasi (termasuk baris ditolak) + selisih (termasuk dampak WO/temuan) + **keadaan tabel tujuan** (semua baris dalam cakupan, termasuk kunci primer, tanpa kolom waktu proses) + **kebijakan** (identitas sumber berupa hash spreadsheet+range, pengaman, aturan normalisasi). Nilai awal A→B dengan daftar kolom berubah sama, atau ID baris "tidak berubah" yang berganti, membatalkan preview. |
| Cek di bawah kunci | Preview dihitung ulang setelah `pg_advisory_xact_lock` per sumber. Kunci hanya dipegang command sync; penulis lain tanpa kunci yang sama tidak dihalangi. Ini **bukan** perlindungan konkurensi menyeluruh. |
| Audit apply terkendali | Dengan `--preview` atau `SPS_SYNC_REQUIRE_PREVIEW=true`: tanpa run log → ditolak (`AUDIT`), tanpa tulis. SUCCESS dicatat **di transaksi bisnis yang sama**; gagal dicatat = seluruh apply dibatalkan. |
| Audit jalur cron | Tanpa preview, kompatibel mundur: tanpa tabel tetap jalan dengan peringatan. SUCCESS dicoba di savepoint. Bila gagal, data tetap di-commit, finalisasi dicoba lagi sesudah commit, dan bila masih gagal: baris tetap STARTED, `SYNC_RESULT status=SUCCESS_AUDIT_INCOMPLETE`, tidak pernah dilaporkan rollback. Galat setelah commit juga tidak dilaporkan rollback. |
| Status akhir tak diketahui | `finish()` hanya mengubah baris STARTED (SUCCESS tidak pernah ditimpa FAILED). STARTED > 30 menit → `ops:sync-status` melaporkan `LAST_RESULT_UNKNOWN`. |
| Dampak keypoint | Dampak perubahan koordinat dipisah: pernah dirujuk temuan / temuan terbuka (inspeksi MENUNGGU_VALIDASI atau DISETUJUI tanpa WO; usulan P0 MENUNGGU_ACC) / WO aktif (target lokasi KEYPOINT, WO tindak lanjut inspeksi, WO P0) / histori pekerjaan (WO SELESAI). Nama lama `active_work_impact` dihapus. |
| APKUK | `apkuk:sync --dry-run` mencetak `PREVIEW_FINGERPRINT` (`ApkukSyncPreview`: source_digest + identity_digest + rencana + dampak WO + keadaan apkuks/antrean OPEN + batas pengaman efektif). `--preview` dicek ulang di dalam transaksi `ApkukSynchronizer` (setelah ApkukSyncLock + LOCK TABLE dan pengaman). Tidak ada jalur sync kedua; antrean rekonsiliasi, pengaman snapshot, perlindungan identitas, dan kunci tetap; tanpa hard delete. Dry-run APKUK tetap tidak dicatat (kontrak lama). |
| Sanitasi | `SyncErrorSanitizer::redact` dipakai pada setiap `error()` dan alasan `SYNC_RESULT` (ReportsSyncResult; ketiga command) dan pada `failure_reason` APKUK. **Sisa risiko:** exception tak terduga tetap diteruskan apa adanya ke handler Laravel (kontrak lama), sehingga isinya dapat muncul di `laravel.log`/stderr handler. |
| Wajib preview | `SPS_SYNC_REQUIRE_PREVIEW` (default `false`): cron tidak berubah. |

Uji:
- `SourceSyncRunTest` (19). Termasuk: A→B dengan kolom sama, identitas berganti di kelompok tidak
  berubah, perubahan kebijakan, apply terkendali tanpa audit, kegagalan finalisasi audit (bukan
  rollback), dan preview APKUK.
- `KeypointSyncImpactTest` (1).

## D. Matriks keputusan kuota generator

**Aturan kerja saat ini (keputusan pengembangan Rafi terakhir, belum disahkan PLN):** POSKO
SYSTEM ≤ 6 WO / POSKO / shift; ROW SYSTEM ≤ 10 WO / tim / hari; **WO manual di luar kuota SYSTEM.**
Ini bertentangan dengan keputusan H (29 Okt) pada generator APKUK legacy.

**Sumber keputusan yang ditemukan:**
- **D (29 Okt 2026):** limpahan sah masuk kuota enam shift penerima.
- **H (29 Okt 2026, "dikonfirmasi pengguna"):** WO manual Admin APKUK ikut menempati kuota enam
  dan **ditolak** bila shift penuh. Sumber: `BATCH_B2_IMPLEMENTATION_REPORT.md` §6/§18, `PRD.md`
  §2, `DATA_MODEL.md`, `TECHNICAL_SPEC.md`.
- **Tanpa keputusan tertulis:** pernyataan "WO manual di luar kuota SYSTEM" untuk INSPEKSI/ROW
  (`SPRINT06_GO_LIVE_READINESS.md` §1.0). Di dokumen hanya ada sebagai deskripsi perilaku pilot,
  tanpa tanggal dan tanpa pemberi keputusan.

| Kasus | Aturan yang disahkan | Perilaku kode sekarang | Konflik | Dampak |
|---|---|---|---|---|
| APKUK legacy (SPS) | 6 WO / POSKO / shift; generator mengisi slot kosong (D) | `ApkukShiftQuota`: semua WO APKUK tidak batal di shift itu menempati slot | — | — |
| INSPEKSI (pilot) | Tidak ditemukan keputusan bertanggal | 6 SYSTEM dari shift asal, **termasuk yang dibatalkan**; WO lain di luar hitungan | Tidak ada rujukan | Aturan pilot belum punya dasar keputusan |
| ROW (pilot) | Tidak ditemukan keputusan bertanggal | 10 SYSTEM / tim / hari | Tidak ada rujukan | idem |
| WO manual Admin (legacy) | **H: ikut kuota, ditolak bila penuh** | Ikut dihitung bila dibuat sebelum generate, tetapi **tidak pernah ditolak**: `ApkukWorkOrderService::create` dan `WorkOrderEditor` (source ADMIN_MANUAL) melewati `assertSlotAvailable` | **Ya.** Diubah di checkpoint `6859d4d` (23 Nov 2026) tanpa catatan keputusan; uji `ApkukShiftGeneratorTest` 460/474 memaku perilaku baru | Total shift bisa > 6 oleh WO manual. Docblock `ApkukShiftQuota` dan PRD/DATA_MODEL/TECHNICAL_SPEC tidak sesuai kode |
| WO manual (INSPEKSI) | — | Tidak diperiksa slot (komentar: "legacy generator quota still needs v5 revision") | Tidak ada rujukan | — |
| Reschedule disetujui (limpahan) | D: masuk kuota penerima; boleh > 6 | Legacy: dihitung, tanpa kunci kuota. INSPEKSI: tidak mengurangi slot SYSTEM (hanya SYSTEM dari shift asal yang dihitung) | **Ya**, untuk jalur INSPEKSI terhadap D | Bila INSPEKSI diaktifkan, limpahan + 6 SYSTEM dapat melebihi 6 |
| Eskalasi | Tidak ditemukan | Tidak ada interaksi dengan kuota di kode | — | — |
| WO selesai | Tidak eksplisit | Legacy: tetap menempati slot shift-nya | — | Konsisten dengan "slot = WO terjadwal" |
| WO dibatalkan | Tidak eksplisit | Legacy: **tidak** menempati slot (manual/editor boleh mengisi). INSPEKSI: **tetap** dihitung (tanpa regenerasi diam-diam) | Beda antar jalur | Admin bisa menambah WO manual setelah pembatalan di legacy, tidak di INSPEKSI |
| Alokasi beku | Keputusan B2: beku per shift + POSKO, tanpa top-up | Sama; top-up TBD | — | Kekurangan tidak diisi ulang otomatis |

**Patch yang dibutuhkan:** dengan aturan kerja saat ini, yang tersisa adalah jalur **generator
legacy**: `ApkukShiftQuota::scheduled` masih memasukkan WO manual yang dibuat sebelum generate ke
dalam slot, sehingga generator mengisi lebih sedikit WO SYSTEM. Penyelarasannya (hanya menghitung
SYSTEM dan limpahan sesuai keputusan) mengubah uji `ApkukShiftGeneratorTest` 141/448 dan
docblock/PRD/DATA_MODEL/TECHNICAL_SPEC. **Tidak diubah** di sprint ini. Keputusan yang masih perlu:
jalur legacy (selaraskan atau pensiunkan), limpahan, pembatalan, reschedule biasa, dan alokasi beku
(paket keputusan butir 9). Generator tetap nonaktif; tidak ada WO yang diterbitkan.

## E. Ketersediaan data ML

Gerbang `ml:validation-gate` mendapat dua kriteria baru yang tidak membutuhkan keputusan ML-0:
- **`field_completeness`:** kolom inti tanggal/penyulang/jam lepas, plus kekosongan per kolom.
- **`first_availability`:** `created_at` gangguan = pertama kali terlihat di DB ini, karena upsert
  tidak mengubahnya.

Uji baru ada di `MlValidationGateTest`. `training_ready`, `point_in_time_valid`, dan
`operational_approved` tetap `false`.

**Hasil lokal, 11 Des 2026 (534 kejadian, 2026-01-01..2026-11-30):**

| Pemeriksaan | Hasil |
|---|---|
| Penyebab kosong | 90 (Okt 89,3 %, Nov 100 % tanpa label) |
| Bulan belum matang (horizon 30 hari) | 2026-10, 2026-11; bulan matang ≈ 9 |
| Kolom kosong | jam lepas 1, jam masuk 2, no_tiang 96; tanggal/penyulang/keypoint_pusat/peralatan 0 |
| Section kejadian | 521 terpetakan lewat keypoint_pusat, 13 UNKNOWN (join belum disahkan) |
| Waktu tersedia | **520 dari 534 kejadian adalah backfill** (pertama terlihat > 7 hari setelah kejadian; rentang pertama-terlihat 1–30 Nov 2026). Hanya 14 yang terlihat ≤ 7 hari. Untuk 520 kejadian itu tidak diketahui kapan penyebab/Section tersedia, sehingga tidak dapat dipakai sebagai fitur point-in-time. |
| Perubahan klasifikasi | 0 teramati; baru 1 capture PIT |
| Riwayat pemeliharaan | 0 WO selesai (1 dibatalkan, tidak dihitung) |
| Grain | dataset Section-minggu (gangguan BINATANG) ≠ pekerjaan APKUK tiang-per-shift. Penurunannya butuh ML-0. |

Fold uji ML-02 yang sudah dilihat tidak dipakai untuk tuning. Tidak ada model baru yang dilatih
dan tidak ada label yang dikarang. ML tetap syarat GO LIVE (D-2).

### Spesifikasi data historis untuk PLN

**Wajib:**

| Kelompok | Kolom |
|---|---|
| Transaksi | No. transaksi APKT (unik, stabil, tidak dipakai ulang) |
| Waktu | tanggal + jam lepas, jam masuk |
| Lokasi | penyulang, peralatan/keypoint pemutus, Section terdampak (atau aturan resmi keypoint → Section) |
| Klasifikasi | penyebab, sifat gangguan, jenis hewan (bila BINATANG) |
| Periode | usulan: 24 bulan berurutan sebelum Jan 2026 (**usulan kebutuhan, belum persyaratan resmi**), ditambah konfirmasi bahwa Jan–Nov 2026 tercatat lengkap per bulan (bukan sampel) |

**Membantu:**
- no_tiang terdekat, kode gangguan, ENS/kWh, beban, arus gangguan, uraian penyebab.
- **Waktu pertama tercatat** di APKT dan **waktu koreksi** penyebab, bila sistem sumber menyimpan
  riwayat perubahan.

**Identitas aset/Section:**
- ID tiang yang sama di ASSET_RAW, APKUK, gangguan, dan WO.
- Versi SECTION_PIC_RAW/alias per tanggal berlaku.

**Riwayat eksekusi:**
- **APKUK:** per tiang — tanggal laporan, kebutuhan, tanggal pasang, jumlah terpasang, status, dan
  petugas/tim, untuk periode yang sama (usulan 24 bulan).
- **ROW:** per pohon/rentang — tanggal inspeksi, jarak, tindakan (rabas/tebang), tanggal selesai.

## Berkas Sprint 09

| Kelompok | Berkas |
|---|---|
| Publikasi artefak | `app/Support/Filesystem/AtomicDirectoryPublisher.php`, `ArtifactPublicationException.php` (baru); `PointInTimeCapture`, `BackupWriter`, `BackupVerifier`, `DatasetSnapshotWriter` |
| Sync terkendali | migration `2026_12_11_000001`; `SourceSyncRun`; `SourceSyncRunRecorder`, `SourceSnapshotFingerprint`, `SourceSyncLock`, `SyncErrorSanitizer`, `KeypointSyncDiff`; `Concerns/ControlledSourceSync`; `config/sps_sync.php`; `SyncGangguanPusat`, `SyncKeypoint`, `Concerns/ReportsSyncResult`; `SyncReadiness` |
| APKUK preview | `ApkukSyncPreview`, `ApkukPreviewMismatch` (baru); `SyncApkuk`, `ApkukSynchronizer`, `ApkukSyncRun` |
| ML | `MlValidationGate` (`field_completeness`, `first_availability`) |
| Uji | `SourceSyncRunTest`, `KeypointSyncImpactTest`, `AtomicDirectoryPublisherTest` (baru); `MlValidationGateTest`, `BackupFoundationTest`, `MlDatasetSnapshotTest` |
| Dokumen | dokumen ini, `SPRINT09_PLN_DECISION_PACK.md`, `SPRINT09_SPS_CONTROLLED_PREVIEW_RUNBOOK.md` |

**Dampak mobile:** tidak ada. Tidak ada perubahan API mobile atau sumber Flutter.
