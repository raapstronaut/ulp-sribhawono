# ML-03 — Shadow Scoring Foundation (APKUK)

> **EXPERIMENTAL — SHADOW_RESEARCH_ONLY.** Ini bukan persetujuan penggunaan ML dalam penugasan WO. `training_ready=false`, `point_in_time_valid=false`, `operational_approved=false` selalu. Tidak ada yang ditulis ke `work_orders`, skor prioritas operasional, atau jadwal.

Status: Sprint 06, menunggu review Rafi.

## 1. Tujuan

Membandingkan ranking kandidat WO APKUK yang ada (strategi generator `BASELINE_KEBUTUHAN_TERTUA` b2.1) dengan ranking eksperimental dari skor risiko Section. Keduanya memakai cohort kandidat yang sama, tanpa generator kedua.

## 2. Komponen

| Komponen | Peran |
|---|---|
| `FeatureTransform` (`ml02.features.v1`) | Transformasi fitur yang sama untuk eksperimen ML-02 dan model shadow. |
| `ShadowModelArtifact` | Melatih model riset dari dataset tervalidasi dengan training cutoff eksplisit, lalu menulis dan membaca artefak secara fail-closed. |
| `SectionRiskReplay` | Menghitung skor Section-minggu retrospektif pada snapshot yang sama dengan data latih. |
| `ApkukShadowComparison` | Menghubungkan kandidat ke Section lewat `SectionPoskoMap`, lalu membandingkan top-K per POSKO. |
| `ml:shadow-train` / `ml:shadow-compare` | Perintah manual. Tidak dijadwalkan. |

## 3. Aturan cutoff C

- Baris latih harus memenuhi semua syarat berikut:
  - label `MATURE`;
  - `feature_window_complete = 1`;
  - `as_of + horizon <= C`.
- Fitur baris tersebut hanya memakai kejadian sebelum `as_of`. Data setelah C tidak dipakai, baik untuk fitur maupun label. Uji regresi memastikan bahwa mengubah baris setelah C tidak mengubah model.
- C tidak boleh melewati `data_through` dataset.
- Model fold evaluasi ML-02 tidak dipakai. Artefak shadow dilatih ulang terpisah dan punya `model_id` sendiri (`ml-shadow-<16 hex>`).
- Artefak disimpan di `storage/app/private/ml-models/<model_id>/`, di luar Git. Isinya `model.json` dan `model.sha256`, ditambah `artifact_sha256` di dalam isi. Artefak ditolak jika salah satu kondisi berikut terjadi:
  - hash tidak cocok;
  - `purpose` berbeda;
  - salah satu flag tidak bernilai false.

## 4. Replay skor

- Minggu skor adalah `as_of` terakhir yang memenuhi `as_of <= C` dan jendela fiturnya lengkap.
- Replay ditolak jika salah satu dari hal berikut berbeda dari data latih:
  - isi dataset;
  - schema;
  - parameter;
  - versi transformasi fitur;
  - kolom fitur;
  - jenis dataset.
- Skor adalah risiko relatif Section untuk gangguan BINATANG dalam horizon dataset.
  - Skor bukan probabilitas per tiang: semua tiang dalam satu Section berbagi skor yang sama.
  - Skor bukan skor prioritas operasional.

## 5. Perbandingan

1. Kandidat diambil dari `ApkukCandidateService::evaluate()`. Pemetaan POSKO memakai `SectionPoskoMap::resolveCandidate()`, sama seperti generator, termasuk alias berstatus AKTIF saja.
2. Kandidat tanpa skor dilaporkan dengan salah satu alasan berikut:
   - `KANDIDAT_TIDAK_SAH`, disertai issue kandidatnya;
   - `MAPPING_DITAHAN`, disertai alasan dari SectionPoskoMap;
   - `SECTION_TIDAK_ADA_DI_SNAPSHOT`.
3. Ranking dibandingkan hanya jika selisih antara minggu skor dan tanggal observasi kandidat (keduanya tanggal WIB) berada antara 0 dan `--max-gap-days` (default 14). Batas 14 hari adalah parameter riset, bukan aturan bisnis. Di luar rentang itu statusnya `INCOMPATIBLE_OBSERVATION_TIME` dan tidak ada ranking shadow.
4. Untuk setiap POSKO dan setiap model (regresi logistik dan aturan frekuensi), Section diurutkan berdasarkan skor. Tiang di dalam Section yang sama tetap memakai urutan baseline. Laporan berisi top-K (K = 6, sama dengan batas kuota SYSTEM), overlap, serta kandidat yang masuk dan keluar.
5. Seluruh operasi database berjalan di `ReadOnlySnapshot` (REPEATABLE READ READ ONLY, selalu rollback). Opsi `--write` hanya menulis hasil ke `storage/app/private/ml-shadow/`.

## 6. Batasan

- Dataset berjenis `RETROSPECTIVE_RESEARCH`, sehingga skor ini adalah replay dan bukan fitur point-in-time. Fondasi capture point-in-time (Sprint 06 Fase D) baru membuktikan ketersediaan data sejak tanggal capture pertama.
- Target model adalah gangguan BINATANG, bukan kebutuhan APKUK. Perbedaan ranking tidak membuktikan ranking mana yang lebih baik, karena belum ada label hasil yang menilai urutan kandidat.
- Overlap atau perbedaan top-K bukan bukti efektivitas menurunkan gangguan. Efektivitas hanya dapat diuji lewat evaluasi prospektif yang disetujui.
- ML adalah persyaratan GO LIVE (keputusan D-2). Shadow research ini belum memenuhinya dan tidak boleh dipakai untuk penugasan WO operasional pada kondisi sekarang.
- Grain Section-minggu tidak dapat membedakan tiang di dalam satu Section.
- Temuan pada run lokal: kandidat sah yang berhasil dipetakan ke POSKO dan Section ber-snapshot terkonsentrasi pada sangat sedikit Section. Dengan K = 6, ranking shadow belum bisa berbeda dari baseline. Agar perbandingan bermakna, cakupan mapping Section–POSKO dan kandidat lintas Section harus lebih luas terlebih dahulu. Angka run disimpan privat dan tidak dimasukkan ke Git.

## 7. Menjalankan

```
php artisan ml:shadow-train <dataset_version> --cutoff=YYYY-MM-DD
php artisan ml:shadow-compare <dataset_version> <model_id> [--max-gap-days=14] [--write]
```
