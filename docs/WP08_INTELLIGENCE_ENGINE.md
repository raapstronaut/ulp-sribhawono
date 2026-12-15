# WP-08 — Intelligence Engine

> Status: checkpoint lokal di `main`, 14 Desember 2026. Belum di-push. Belum operasional.
> Web Admin: **Monitoring → Intelligence Engine** (`/admin/intelligence`). Seluruh halaman hanya membaca data: tidak menerbitkan WO, tidak mengubah urutan generator, tidak melatih model. Tanpa migration baru.

## 1. Ringkasan

| Bagian | Isi | Status |
|---|---|---|
| D1 Kesiapan data | `DataReadinessSummary`: membungkus `MlValidationGate` (tidak diubah) plus fakta dari DB | Selesai |
| D2 Prediksi | `FeederRiskBaseline`: frekuensi historis, indeks relatif, rata-rata per horizon, uji mundur dengan pembagian waktu | Selesai (PRATINJAU) |
| D3 Prioritas | `PriorityRecommendation`: pratinjau generator POSKO/ROW dalam transaksi READ ONLY, saran area INSPEKSI, HARSUS manual | Selesai (PRATINJAU) |
| D4 Efektivitas | `MaintenanceEffectiveness`: perbandingan deskriptif sebelum/sesudah dengan ambang minimum | Selesai, saat ini **DATA_TIDAK_MEMADAI** |
| D5 Web Admin | 6 tab: Risiko, Histori, Prioritas, Evaluasi Pemeliharaan, Kesiapan & Kualitas, Penjelasan; filter periode dan penyulang | Selesai |
| D6 Pengaman | Probabilitas tidak tersedia, gerbang ML tidak dilemahkan, tanpa WO, tanpa klasifikasi vegetasi | Diuji |

Fondasi yang dipakai ulang, bukan mesin kedua: `IncidentReader` (label tervalidasi), `MlValidationGate`, `DatasetParameters` (horizon 30 hari), `ApkukShiftGenerator::dryRun`, `RowDailyGenerator::dryRun`, `ReadOnlySnapshot`, dan artefak shadow (dihitung saja, tidak dijalankan).

## 2. Sumber data dan ketersediaan (DB dev lokal, 14 Desember 2026)

- Riwayat gangguan SPS: 534 kejadian, 1 Januari–30 November 2026, 16 penyulang.
- Penyebab: 444 tercatat dan 90 kosong. Penyebab kosong tidak ditebak.
- Koordinat kejadian SPS tidak ada; lokasi hanya sampai penyulang/keypoint.
- Laporan gangguan internal (WP-06): 0. Flag pelaporan masih mati.
- Snapshot point-in-time: 0. Model shadow tersimpan: 1 (riset saja).
- WO selesai fisik: 0. Tiga WO non-batal bertanda "UJI INTEGRASI" dan dikeluarkan.
- Vegetasi SPS sebagian besar UNKNOWN; referensi kondisi dan jarak aman belum disahkan PLN.
- Data SPS terakhir 30 November dan sinkronisasi mati, sehingga jendela "90 hari terakhir" per 14 Desember berisi dua minggu tanpa data. Ini adalah kesenjangan data, bukan penurunan gangguan.

**Label:** `IncidentReader::validatedEvents()` = riwayat SPS + laporan internal **DISETUJUI** yang tidak tumpang tindih dengan SPS (APKT sama atau tertaut). Laporan MENUNGGU, PERLU_KOREKSI dan DITOLAK tidak pernah menjadi label. Dataset ML lama (`DatasetSourceReader`) tidak diubah.

## 3. Metode baseline risiko penyulang (D2)

Empat besaran ditampilkan terpisah:

1. **Frekuensi historis.** Jumlah kejadian tervalidasi per penyulang aktif dalam 365 hari sampai `as_of`. Kejadian sesudah `as_of` tidak dibaca.
2. **Indeks risiko relatif** = (n + 1) / (rata-rata n antar-penyulang + 1).
   - 1,0 berarti setara rata-rata ULP.
   - Kategori: ≥ 1,25 di atas rata-rata, ≤ 0,8 di bawah rata-rata (ambang development).
   - Ini peringkat, **tidak pernah ditampilkan sebagai %**.
3. **Rata-rata per horizon 30 hari** = laju bulanan pada jendela efektif × 30/30,44. Jendela efektif dihitung mulai kejadian pertama, sehingga bulan sebelum ada data tidak dianggap nol. Angka ini ekspektasi bila pola lalu berlanjut.
4. **Probabilitas terkalibrasi: TIDAK TERSEDIA.** Belum ada kriteria lulus ML-0, riwayat PIT, maupun kalibrasi.

Model eksperimen hanya ditampilkan sebagai keberadaan artefak shadow (SHADOW_RESEARCH_ONLY). Model ini tidak dijalankan dan tidak memengaruhi ranking.

**Uji mundur (tanpa kebocoran):**
- cutoff C = `as_of` − 89 hari;
- peringkat dihitung dari kejadian [C − 365, C − 1], lalu dibandingkan dengan kejadian [C, `as_of`];
- dilaporkan korelasi Spearman dan irisan 5 teratas;
- bila kejadian evaluasi kurang dari 30, statusnya DATA_TIDAK_MEMADAI;
- satu periode, deskriptif, dan tidak dipakai untuk menyetel parameter.

Hasil di data lokal per 14 Desember: Spearman 0,63; irisan top-5 3/5 (422 kejadian latih, 112 evaluasi); kebocoran tidak ada.

**Faktor penjelas per penyulang:** jumlah kejadian vs rata-rata, kejadian 90 hari terakhir, tiga penyebab terbanyak, jumlah kejadian tanpa penyebab, dan kontribusi laporan internal tervalidasi.

**Batas prediksi:**
- Belum ada fitur cuaca, beban, aset atau vegetasi.
- Grain penyulang, bukan Section/tiang; join Section kejadian belum tervalidasi.
- Kelengkapan pencatatan SPS belum dikonfirmasi PLN.
- Satu periode uji mundur tidak cukup untuk klaim kinerja.

## 4. Rekomendasi prioritas (D3)

Satu-satunya keluaran adalah **peringkat kandidat sebelum penugasan**. Prioritas WO yang sudah terbit tetap di halaman Prioritas & Distribusi WO (bila flag aktif). TL tetap dapat menentukan prioritas manual.

| Jalur | Sumber | Aturan |
|---|---|---|
| POSKO (APKUK) | `ApkukShiftGenerator::dryRun` untuk shift berjalan, dalam `ReadOnlySnapshot` | Urutan = urutan generator yang berlaku: kebutuhan TL / temuan INSPEKSI lalu ranking baseline SPS. Kuota, limpahan, reschedule, konflik target, pemetaan Section dan kewenangan POSKO identik dengan generator. Alasan tertahan dihitung per kode. Indeks penyulang hanya kolom konteks. |
| INSPEKSI | Indeks relatif + jumlah kunjungan INSPEKSI 90 hari | Saran area per penyulang: indeks tinggi dan jarang dikunjungi lebih dulu. Bukan penugasan. |
| ROW | `RowDailyGenerator::dryRun` | Hanya temuan INSPEKSI ROW tervalidasi. Vegetasi SPS **TIDAK_DIPAKAI**: UNKNOWN tidak dianggap berisiko tinggi dan tidak ada klasifikasi otomatis. |
| HARSUS | — | Manual oleh TL. |

Pratinjau tidak menulis apa pun. Tes memastikan tabel WO, target, run, alokasi, shift dan audit tidak berubah.

## 5. Evaluasi efektivitas pemeliharaan (D4)

- Hanya WO **SELESAI** (selesai fisik) dengan `completed_at` dalam periode, masing-masing dihitung sekali per id. Riwayat status atau reopen tidak menggandakan hitungan.
- Dilaporkan terpisah dan **tidak dihitung**: SELESAI_DITERUSKAN, DIBATALKAN, dan WO uji (catatan memuat "UJI INTEGRASI" atau diawali "[DEMO]").
- Rekap per jenis tim/kerja, lalu per penyulang (Section yang tercantum ditampilkan):
  - acuan = penyelesaian pertama pada periode;
  - dibandingkan kejadian tervalidasi 90 hari sebelum vs 90 hari sesudah;
  - angka "sesudah" hanya ditampilkan bila jendelanya sudah lewat (matang).
- Status DESKRIPTIF hanya bila ada ≥ 10 WO selesai fisik **dan** ≥ 3 penyulang matang. Kedua ambang adalah usulan development. Di bawah ambang statusnya **DATA_TIDAK_MEMADAI** dan alasannya ditulis.
- Tidak ada grafik dan tidak ada klaim sebab-akibat; peringatan pengaruh cuaca, musim dan beban selalu tampil.
- Kondisi saat ini: 0 WO selesai fisik, sehingga DATA_TIDAK_MEMADAI.

## 6. Kesiapan data (D1) dan gerbang operasional

Tab Kesiapan menampilkan:
- cakupan riwayat, jumlah penyulang, penyebab diketahui/tidak, dan catatan koordinat;
- laporan internal per status validasi dan jumlah yang punya koordinat sah;
- kondisi vegetasi mentah (UNKNOWN/kosong) dan jumlah observasi internal;
- status gerbang ML (training_ready, point_in_time_valid dan operational_approved, ketiganya **false**);
- penghambat training (setiap kriteria gerbang yang belum MET, dalam bahasa sederhana) dan penghambat operasional.

Detail teknis kriteria ada di bagian lipat.

**Gerbang operasional.** Ranking operasional tidak berubah sampai ketiga syarat ini terpenuhi:
- `MlValidationGate` menyatakan `operational_approved`;
- kriteria lulus ML-0 disahkan;
- aturan prioritas bisnis disahkan TL/PLN.

Halaman ini tidak punya tombol "terapkan" atau "terbitkan".

## 7. Pengaman (D6) — dibuktikan tes `IntelligenceWp08Test`

- Tidak ada keluaran persen. `probability.status = TIDAK_TERSEDIA`.
- Kejadian sesudah `as_of` tidak dibaca; uji mundur memakai kejadian bertanggal sebelum cutoff saja (`date_split_violation = false`). Ini uji mundur **retrospektif**: data dibaca dari kondisi database saat ini (termasuk koreksi/backfill sesudah cutoff), sehingga `point_in_time = false` dan hasilnya tidak diklaim bebas kebocoran.
- Laporan internal MENUNGGU tidak menjadi label.
- Pratinjau prioritas tidak menulis; vegetasi UNKNOWN tidak menjadi kandidat.
- Efektivitas: satu WO sekali, dengan UJI INTEGRASI, [DEMO], DIBATALKAN dan SELESAI_DITERUSKAN dikeluarkan; status DATA_TIDAK_MEMADAI di bawah ambang.
- Akses: hanya Admin/TL; akun lapangan mendapat 403.

## 8. Kesenjangan data PLN

- Konfirmasi kelengkapan pencatatan gangguan per bulan.
- Penyebab untuk 90 kejadian kosong (bila tersedia di APKT).
- Koordinat atau lokasi Section kejadian yang sah.
- Referensi kondisi vegetasi dan jarak aman.
- Kriteria lulus model (ML-0): target, grain, horizon, metrik dan ambang.
- Histori WO selesai fisik yang cukup setelah operasional berjalan.

## 9. Kriteria penerimaan UAT

1. TL membuka **Intelligence Engine** dan melihat 6 tab dengan label PRATINJAU / "Belum operasional".
2. Tab Risiko menampilkan 16 penyulang aktif dengan frekuensi, 90 hari, rata-rata per 30 hari, indeks relatif (×) dan faktor. Tidak ada angka persen. Kotak "Bukan probabilitas" tampil.
3. Filter penyulang menyaring setiap tab; filter periode mengubah Histori dan Evaluasi.
4. Tab Histori: SPS, internal tervalidasi, internal = SPS, belum tervalidasi dan gabungan cocok dengan halaman Laporan Gangguan untuk periode yang sama.
5. Tab Prioritas menampilkan kandidat POSKO sesuai pratinjau generator (Monitoring APKUK) untuk shift berjalan. Jumlah WO tidak berubah setelah halaman dibuka.
6. Tab Evaluasi menampilkan "Data tidak memadai" selama realisasi di bawah ambang, termasuk alasannya.
7. Tab Kesiapan menampilkan 534 kejadian, 90 tanpa penyebab dan gerbang "disetujui operasional: Tidak".
8. Akun POSKO/ROW/HARSUS/INSPEKSI tidak dapat membuka halaman (403).
