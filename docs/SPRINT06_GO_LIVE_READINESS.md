# Sprint 06 — Kesiapan Distribusi, Data Point-in-Time, Vegetasi, dan Jalur Kritis GO LIVE

Status: checkpoint Sprint 06. Ini bukan GO LIVE.

Semua angka di bawah berasal dari pembacaan READ ONLY pada database utama lokal, 11 Desember 2026 (shift C, hari operasional 10 Desember). Tidak ada WO, skor prioritas, sesi, atau data SPS yang dibuat atau diubah.

Acuan commit:
- Backend: `main` = `origin/main` = `173c07d` (Sprint 05) sebelum checkpoint Sprint 06.
- `356f09d` adalah commit terakhir yang mengubah folder `mobile/` di main (1 Desember 2026). Commit ini leluhur `173c07d`; sejak itu commit backend tidak menyentuh source mobile. Jadi kedua hash tidak bertentangan: satu menunjuk HEAD backend, satu menunjuk versi source mobile di main.

## 1. Dry-run generator dan distribusi kandidat

Jalur pratinjau yang dipakai sudah ada sebelumnya; tidak ada generator kedua.

| Jalur | Status | Pratinjau |
|---|---|---|
| APKUK dari SPS (`ApkukShiftGenerator`) | **Legacy**. Halaman kuota menyebutnya "monitor kuota lama". | `dryRun`, halaman kuota shift `?pratinjau=baca` |
| APKUK dari temuan INSPEKSI ACC (`InspectionFullGeneratorPilot`) | **Direncanakan untuk operasional**. Masih pilot terisolasi tanpa jalur tulis di DB utama. | `preview` |
| ROW dari temuan INSPEKSI ACC (`RowDailyPreviewPlanner`) | Pilot, generate dikunci | Pratinjau ROW V12 |
| Vegetasi SPS (`RowVegetationRiskPreview`) | Advisory, bukan sumber kandidat | — |
| P0 (`P0Service`) | Hanya manual; strategi SYSTEM belum siap | — |

Prinsip:
- **Kuota adalah batas maksimum, bukan kewajiban.** Batasnya 6 WO SYSTEM per POSKO per shift, dan 10 WO SYSTEM per tim ROW per hari. Kekurangan tidak pernah diisi dengan WO fiktif, sumber lain, atau WO manual.
- **Dry-run dengan kandidat nol adalah hasil sah** bila memang tidak ada kandidat yang memenuhi syarat. Pratinjau menjelaskan alasannya.
- Antarsumber tidak dicampur, karena precedence SPS vs INSPEKSI belum disetujui.

### 1.0 Konsistensi hitungan kuota SYSTEM dan WO manual (temuan, tidak diubah)

| Jalur | Yang dihitung ke batas | WO manual |
|---|---|---|
| SPS legacy (`ApkukShiftQuota`) | Semua WO APKUK tidak batal pada shift itu: limpahan, manual, dan SYSTEM | **Ikut dihitung.** WO manual baru ditolak bila shift penuh. |
| INSPEKSI (pilot) | WO SYSTEM dari shift asal, termasuk yang dibatalkan | Di luar kuota (ditampilkan terpisah) |
| ROW (pilot) | WO SYSTEM pada tanggal itu | Di luar kuota (ditampilkan terpisah) |

Jalur INSPEKSI dan ROW sesuai dengan keputusan bahwa WO manual berada di luar kuota SYSTEM. Jalur SPS legacy tidak. Aturan ini tidak diubah sepihak; perlu keputusan apakah jalur legacy diselaraskan atau dipensiunkan saat jalur INSPEKSI diaktifkan (lihat §4.3).

### 1.1 APKUK dari SPS (legacy), per POSKO

| POSKO | Kandidat sah terpetakan | Sisa kapasitas | Dapat diusulkan | Kekurangan | Alasan |
|---|---|---|---|---|---|
| PUGUNG | 122 | 6 | 6 | 0 | Batas tercapai |
| JABUNG, PASIR SAKTI, SRIBHAWONO, TRIDATU, WAY JEPARA | 0 | 6 | 0 | 6 | Tidak ada kandidat sah yang terpetakan ke POSKO ini |

Corong kandidat:
- 4.731 laporan aktif (78 diarsipkan). Dari jumlah itu, 256 kandidat sah: 122 terpetakan dan 134 ditahan karena `SECTION_TIDAK_DIKENAL`.
- 4.475 laporan tidak sah. Alasan utama:
  - `TIDAK_ADA_KEBUTUHAN` 4.293
  - `STATUS_BERTENTANGAN` 100
  - `KURANG_KOSONG` 52
  - `LAPORAN_GANDA_AMBIGU` 15
  - `ADA_LAPORAN_LEBIH_BARU` 13
  - `WO_AKTIF` 1 (sudah terikat ke WO aktif)
  - `KURANG_NEGATIF` 1
- Ke-134 kandidat yang ditahan hanya berada di 3 Section yang tidak dikenal oleh SECTION_PIC_RAW: REOG (114), KUNINGAN 2 (13), dan BEDANA (7). Ada 4 alias Section berstatus `USULAN`; alias ini tidak disahkan sepihak.

### 1.2 APKUK dari temuan INSPEKSI ACC (jalur operasional yang direncanakan)

Tidak ada sumber (0). Keenam POSKO kurang 6 slot dengan alasan `TIDAK_ADA_SUMBER`, dan ini sah. Tidak ada konflik dengan generator legacy.

### 1.3 ROW dan HARSUS dari temuan INSPEKSI ACC

Tidak ada temuan ACC. ROW_TIM_1 dan ROW_TIM_2 masing-masing: tercatat 0 SYSTEM, 0 manual, 0 dapat diusulkan, kekurangan 10, alasan `TIDAK_ADA_SUMBER`. Temuan ACC yang belum ditautkan ke WO: ROW 0, HARSUS 0, POSKO 0.

### 1.4 ROW dari vegetasi SPS

Ada 16.983 pohon. Semuanya `UNKNOWN` dengan alasan `MENUNGGU_KONFIRMASI_SEMANTIK_JARAK_DT8`, sehingga tidak ada yang dapat diranking. Advisory vegetasi nonaktif dan tidak pernah menjadi kandidat WO. Satu pohon tertahan oleh WO ROW uji yang aktif.

### 1.5 P0

- Strategi P0 SYSTEM belum siap. Klasifikasi kode temuan wajib P0 dan bobot prioritas resmi belum ada.
- Ada 6 sesi PASILA historis berstatus DIBUKA. Temuan PASILA dan item P0 masing-masing 0.
- P0 hanya bisa dibuat manual oleh Admin.

### 1.6 Perbaikan

Pratinjau ROW dan INSPEKSI kini menyertakan `shortfall_reason` per tim atau POSKO. Nilainya diambil dari `QuotaShortfallReason`, sebuah fungsi murni, dan ditampilkan di halaman. Halaman kuota shift SPS sudah punya alasan sendiri, sehingga tidak ada halaman baru.

## 2. Capture point-in-time

Perintah `php artisan ml:capture-pit [--dry-run]` dijalankan manual dan tidak dijadwalkan. Rinciannya:
- Bacaan memakai satu `ReadOnlySnapshot`, dan perintah dibatasi oleh `MlDatasetEnvironment`.
- Tidak ada tabel baru.
- Penulisan bersifat atomik: berkas ditulis ke folder sementara, diverifikasi, lalu di-rename.
- Hasil disimpan di `storage/app/private/ml-captures/`, di luar Git, dengan manifest SHA-256.
- Waktu yang dicatat: `event_date`/`event_lepas_raw` (waktu kejadian), `observed_at` (`transaction_timestamp()` nyata), `source_last_synced_at`/`source_updated_at`, dan `extracted_at`.
- Perubahan klasifikasi penyebab, Section, dan APKUK hanya terlihat dengan membandingkan antar-capture. Capture sebelumnya yang rusak atau setengah jadi tidak dipakai sebagai pembanding.

Capture pertama adalah `pit-20261210T195931Z-df94169cf363`. Isinya: 534 gangguan, 4.809 laporan APKUK, dan 65 referensi Section.

**Capture baru tidak membuktikan ketersediaan data historis.** Ketersediaan hanya terbukti sejak `observed_at`. Data sebelum capture pertama tetap berstatus retrospektif (`point_in_time_valid=false`).

Seluruh sumber terakhir tersinkron pada 30 November 2026. Jadwal sinkronisasi sudah ada di `routes/console.php`, tetapi belum terverifikasi ada runner scheduler yang berjalan.

## 3. Kesiapan vegetasi

| Aspek | Kondisi |
|---|---|
| Identitas pohon | 16.983 `ID_POHON` unik, tanpa ID kosong atau ganda. Stabilitas ID antar-impor belum terbukti karena baru ada satu impor. |
| Referensi pertumbuhan dan jarak | 0 baris; belum ada yang disetujui. |
| DT-8 | Belum dikonfirmasi, sehingga semua pohon berstatus UNKNOWN. |
| Penyulang | 16 dari 16 cocok dengan master. |
| Relasi pohon–Section | `section_raw` kosong di semua baris. Usulan jalur lewat `ID_TIANG` ke Section aset: 16.977 pohon cocok tiang, 10.166 punya Section aset tunggal, dan hanya 5.655 Section-nya dikenal SECTION_PIC_RAW. **Belum disetujui, tidak diterapkan.** |
| Kondisi mentah SPS | Baik 8.816, Cukup 5.972, Kurang 1.472, Buruk 723. Semantiknya belum diverifikasi dan tidak dipakai untuk kategori, review, atau ranking. |
| Kandidat ROW yang sah diranking | 0; semua harus ditahan. |

## 4. Jalur kritis GO LIVE

Kesiapan tidak dinyatakan dalam persen karena belum ada metode ukur yang disepakati. Yang dipakai adalah gerbang dengan bukti.

**ML adalah persyaratan GO LIVE (keputusan D-2).** Shadow research Sprint 06 (`ML_03_SHADOW_SCORING.md`) belum memenuhi persyaratan itu dan **tidak boleh dipakai untuk penugasan operasional pada kondisi sekarang**. Overlap top-K bukan bukti efektivitas menurunkan gangguan.

Hal yang masih diperlukan untuk memenuhi D-2:
- data point-in-time yang terakumulasi;
- target yang relevan dengan penugasan;
- evaluasi yang disetujui;
- persetujuan operasional.

```
Keputusan PLN (mapping Section, alias, precedence sumber, aturan kuota legacy, DT-8, P0, aktivasi generator, jalur ML D-2)
   ├─► Data: referensi/alias disetujui → impor ulang → dry-run ulang
   ├─► ML (D-2): capture point-in-time terjadwal (perlu persetujuan) → akumulasi → evaluasi prospektif → persetujuan
   ├─► Integrasi mobile (Radit): APK fisik dibangun dari source yang disepakati → uji di perangkat
   ├─► Infrastruktur produksi: host, DB, backup/restore teruji, HTTPS, runner scheduler
   └─► UAT dengan kriteria penerimaan tertulis → keputusan GO LIVE
```

### 4.1 Pekerjaan teknis Rafi

1. Fondasi kesiapan produksi: preflight, backup/recovery, keamanan, dan monitoring sinkronisasi (Sprint 07).
2. Skrip impor referensi vegetasi dan alias saat nilai resmi tersedia. Impor tetap menunggu persetujuan.

### 4.2 Integrasi dengan Radit (setelah review Rafi)

Kesiapan **source mobile** berbeda dari kesiapan **APK fisik**:
- **Source di main** adalah `356f09d`. Source ini belum memanggil endpoint rekonsiliasi. Lulusnya API backend tidak membuktikan fitur mobile berjalan.
- **APK demo** dibangun dari `e6c9b3d` (cabang `origin/feat/mobile-p0`, versi 1.0.0+1). Commit ini tidak ada di main dan berbeda dari main di 7 berkas.
- Kesiapan APK fisik baru terbukti bila APK dibangun dari source yang disepakati, lalu lulus checklist di perangkat Android nyata.

Sprint 06 tidak mengubah kontrak API mobile.

### 4.3 Keputusan PLN

1. Mapping Section–POSKO untuk 3 Section yang menahan 134 kandidat, dan status 4 alias `USULAN`.
2. Precedence sumber APKUK antara SPS legacy dan INSPEKSI, serta kapan jalur legacy dipensiunkan.
3. Aturan kuota jalur SPS legacy, yang saat ini menghitung WO manual ke batas 6 (§1.0).
4. DT-8 dan referensi resmi pertumbuhan/jarak.
5. Apakah Section pohon boleh diturunkan dari Section aset tiang.
6. P0: kode temuan wajib P0 dan bobot prioritas.
7. Aktivasi generator SYSTEM APKUK INSPEKSI dan ROW. Flag saat ini false.
8. Jalur pemenuhan ML D-2: target, metode evaluasi, dan persetujuan capture point-in-time terjadwal (frekuensi dan retensi).
9. Kriteria penerimaan UAT dan penandatangannya.

### 4.4 Kebutuhan data tambahan

- Referensi vegetasi resmi.
- Klarifikasi 3 Section.
- Sinkronisasi sumber terbaru.
- Temuan INSPEKSI nyata (saat ini 0).

### 4.5 Infrastruktur produksi

Komponen yang belum disetujui:
- host dan database;
- backup dan restore yang teruji;
- HTTPS;
- akses jaringan perangkat lapangan;
- runner scheduler;
- monitoring;
- rotasi kredensial.

### 4.6 UAT dan kriteria penerimaan (usulan untuk disepakati)

1. Dry-run ulang setelah data diperbarui menunjukkan alasan kekurangan yang benar di setiap POSKO dan tim ROW. Hasil kandidat nol tetap sah bila memang tidak ada kandidat.
2. Satu siklus WO penuh per jenis tim (POSKO, HARSUS, ROW) dari APK fisik di perangkat nyata, ditandai UJI INTEGRASI, tercatat dan terekonsiliasi.
3. Satu sesi PASILA dari dibuka sampai ditutup, dengan P0 manual.
4. Restore backup terbukti di lingkungan terisolasi.
5. Persyaratan ML D-2 terpenuhi melalui jalur yang disetujui. Shadow research dan dataset retrospektif bukan pemenuhannya.
