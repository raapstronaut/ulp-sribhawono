# ML-02 — Eksperimen Baseline Retrospektif

> **EXPERIMENTAL — NOT APPROVED FOR OPERATIONS.** Riset internal saja. `training_ready=false`, `point_in_time_valid=false`, `operational_approved=false`. Tidak ada model yang dihubungkan ke generator WO, skor prioritas operasional, atau scheduler.

Status: Sprint 05, menunggu review Rafi.

## 1. Pertanyaan

Seberapa baik fitur allowlist ML-01 membedakan Section-minggu yang mengalami gangguan BINATANG dalam 30 hari berikutnya, dibandingkan baseline sederhana?

- Target: label BINATANG per Section, horizon 30 hari (dataset `ml01.section_week.v2`).
- Grain: Section-minggu.
- Lookback: jendela fitur sesuai kontrak dataset (30 dan 90 hari).

## 2. Menjalankan

```
php artisan ml:experiment-run <dataset_version> [--write]
```

- Memvalidasi artefak dataset dengan `DatasetArtifactValidator` (fail-closed).
- Menyusun rencana dengan `RetrospectiveExperimentPlanner` (rolling-origin, purge = horizon).
- Membangun ulang indeks fold dan mencocokkannya dengan hash indeks di rencana.
- Tidak membaca database.
- `--write` menyimpan `results-ml02.json` ke `storage/app/private/ml-experiments/<experiment_id>/` (di-ignore Git).
- Hasil berisi metrik agregat saja: tanpa koordinat, identitas Section/Penyulang, atau data sumber.

## 3. Pembanding

| Nama | Isi |
|---|---|
| `prevalence` | Skor konstan = prevalensi latih fold |
| `frequency_rule` | Laju positif latih per bucket `binatang_90d` (0, 1, 2, 3+), Laplace (pos+1)/(n+2) |
| `logistic_regression` | L2 setara sklearn C=1, Newton, intersep tidak dipenalti |
| `decision_tree` | CART Gini, kedalaman maks 3, minimal 25 baris per daun, probabilitas daun Laplace |

Hiperparameter ditetapkan sebelum melihat data uji. Tidak ada pencarian hiperparameter.

## 4. Aturan kebocoran dan reproduksi

- Split rolling-origin dari rencana ML-01, dengan purge sebesar horizon. Tidak ada split acak.
- Fitur hanya dari allowlist: `month`, `days_since_last_binatang`, `binatang_{30,90}d`, `all_causes_{30,90}d`. Label, `label_event_count`, ID, dan status tidak pernah menjadi fitur.
- Transformasi fitur tetap (tanpa fitting):
  - bulan → sin/cos;
  - `days_since_last_binatang` → `has_prior_binatang` + log1p(min(hari, 365));
  - jumlah kejadian → log1p.
- Standarisasi, model, bucket aturan, dan ambang memakai baris latih fold saja. Ini diuji: mengubah fitur dan label baris uji tidak mengubah apa pun yang dipelajari.
- Tidak ada resampling.
- Deterministik: tidak ada komponen acak (seed dicatat 0). `results_sha256` dan `run_id` sama bila dijalankan ulang.

## 5. Metrik per fold

- Jumlah baris dan prevalensi latih/uji.
- Average precision (PR-AUC).
- ROC-AUC, hanya bila kedua kelas ada; selain itu `null` beserta alasannya.
- Brier score.
- Precision/recall pada ambang yang dipilih dari latih saja (pencocokan laju positif pada skor latih in-sample).
- Precision@5 dan recall@5 per minggu uji. Skor seri di batas K dihitung sebagai nilai harapan, bukan urutan acak.
- Selisih AP dan Brier terhadap baseline prevalensi dan baseline aturan.

Implementasi PHP dicek silang dengan implementasi numpy independen (regresi logistik Newton, AP, ROC-AUC, Brier) pada snapshot privat: hasilnya sama sampai 6 desimal.

## 6. Batas validitas

- Hanya 2 fold dengan blok uji 4 minggu. Tidak ada klaim generalisasi, musiman, atau kesiapan operasional.
- Dataset `RETROSPECTIVE_RESEARCH`: fitur dibangun ulang dari data sumber saat ini, bukan snapshot pada saat itu. Kebocoran historis **tidak dapat dinyatakan hilang**.
- Bulan uji tidak pernah muncul di latih fold 1. Fitur bulan (dan pemisahan pohon pada bulan) adalah ekstrapolasi.
- Ambang dipilih dari skor latih in-sample, sehingga optimistis untuk model yang di-fit ke latih. Pergeseran prevalensi latih→uji dapat membuat recall pada ambang turun tajam.
- Baris tanpa kejadian BINATANG sebelumnya tersensor di awal histori. `has_prior_binatang` ikut mencerminkan panjang histori.
- Hasil hanya dilaporkan dalam laporan sprint dan artefak privat. Tidak dicatat di repo.

## 7. Bukan cakupan

- Tidak ada model operasional.
- Tidak ada perubahan `training_ready`, alias Section, atau mapping.
- Tidak ada integrasi ke generator WO, prioritas, atau scheduler.
