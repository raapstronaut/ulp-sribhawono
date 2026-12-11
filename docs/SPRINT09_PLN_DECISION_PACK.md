# Paket Keputusan PLN — Menuju GO LIVE ULP Sribhawono

Disusun 11 Des 2026 dari data lokal (salinan data SPS) dan kode aplikasi. Dokumen ini **tidak
mengambil keputusan**. Setiap butir memuat bukti, dampak, pilihan, dan pekerjaan yang dapat langsung
berjalan setelah PLN memutuskan. Angka adalah jumlah baris/laporan, bukan perkiraan.

| # | Topik | Pemutus yang diusulkan | Menghambat |
|---|---|---|---|
| 1 | 4 alias Section | Pemilik data SPS / Section PIC | WO APKUK POSKO WAY JEPARA |
| 2 | 1065 laporan "belum eksekusi" berkebutuhan 0 | Pemilik data APKUK | Kebersihan kandidat |
| 3 | 100 laporan "selesai" masih berkebutuhan | Pemilik data APKUK | Kebersihan kandidat |
| 4 | Arti `jarak_aman` (DT-8) | Pemilik data vegetasi | Risiko ROW |
| 5 | Arti kode pertumbuhan 1–4 | Pemilik data vegetasi | Risiko ROW |
| 6 | Referensi resmi jarak & pertumbuhan | Bidang teknik / K3 | Risiko ROW |
| 7 | Riwayat gangguan tambahan | APKT / UP3 | ML (D-2) |
| 8 | Kriteria penerimaan ML (ML-0) | Manajemen ULP | ML (D-2), GO LIVE |
| 9 | Aturan kuota (jalur legacy, limpahan, pembatalan, alokasi beku) | Manajemen ULP | Generator APKUK |
| 10 | Koreksi WO yang sudah selesai | Manajemen ULP | Operasi harian |
| 11 | Pengesahan kode referensi | Manajemen ULP | Aplikasi mobile/Admin |
| 12 | Infrastruktur produksi | Manajemen ULP / TI | GO LIVE |

---

### 1. Empat alias Section

- **Bukti:** 134 laporan APKUK sah tertahan karena nama Section di laporan tidak ada di daftar
  Section PIC. Seluruhnya cocok dengan empat alias berikut:

  | Penyulang | Alias | Nama resmi | POSKO |
  |---|---|---|---|
  | REOG | REC BRAJA DEWA | RECLOSER BRAJA DEWA | WAY JEPARA |
  | REOG | REC ULP SBW | RECLOSER ULP SBW | SRIBHAWONO |
  | KUNINGAN 2 | REC SUKRI BALAK | RECLOSER SUKRI BALAK | PUGUNG |
  | BEDANA | REC SIMPANG PUGUNG | RECLOSER SIMPANG PUGUNG | PUGUNG |

  Jumlah laporan per alias: 114, 0, 13, dan 7.
- **Dampak:**
  - Tanpa alias, POSKO WAY JEPARA tidak punya kandidat (0).
  - Dengan alias, WAY JEPARA punya 114 kandidat (rencana 6 WO/shift) dan PUGUNG naik dari 122 menjadi
    142.
- **Pilihan:**
  - (a) sahkan keempatnya;
  - (b) sahkan sebagian;
  - (c) perbaiki nama Section di sumber SPS.
- **Setelah diputuskan:** alias diaktifkan di konfigurasi dan simulasi diulang. Tidak ada WO yang
  terbit sebelum generator diizinkan.

### 2. 1065 laporan "BELUM EKSEKUSI" dengan kebutuhan 0

- **Bukti:**
  - 1065 laporan aktif berstatus BELUM EKSEKUSI dengan `kurang_bh = 0` (1057 bila hanya laporan
    terbaru per tiang), di 1063 tiang.
  - Semuanya dari AppSheet lama.
  - Angka lama "456" tidak dapat dibuktikan dari data maupun dokumen.
- **Dampak:** laporan ini tidak pernah menjadi kandidat WO, tetapi tampil sebagai pekerjaan
  terbuka.
- **Pilihan:**
  - (a) anggap selesai/tidak perlu;
  - (b) survei ulang;
  - (c) biarkan sebagai anomali yang ditampilkan.
- **Setelah diputuskan:** aturan klasifikasi ditetapkan dan halaman Kualitas Data menampilkannya
  sesuai keputusan.

### 3. 100 laporan "SELESAI" yang masih berkebutuhan

- **Bukti:** 100 laporan terbaru berstatus SELESAI dengan `kurang_bh > 0`. Selain itu ada 52 laporan
  dengan kebutuhan kosong dan 1 negatif.
- **Dampak:** tidak jelas apakah tiang tersebut masih kekurangan APKUK.
- **Pilihan:**
  - (a) status yang benar, kebutuhan sisa diabaikan;
  - (b) kebutuhan yang benar, buka kembali;
  - (c) verifikasi lapangan.
- **Setelah diputuskan:** aturan klasifikasi dan antrean verifikasi.

### 4. Arti `jarak_aman` (DT-8)

- **Bukti:**
  - Dari 16983 pohon, `jarak_aman` hanya bernilai 100 / 3 / 2 / 1.
  - Jumlahnya sama persis dengan kondisi Baik / Cukup / Kurang / Buruk (8816 / 5972 / 1472 / 723).
- **Dampak:** bila nilai ini dibaca sebagai meter, risiko pohon salah dihitung. Saat ini semua
  risiko ditampilkan "BELUM DIKETAHUI".
- **Pilihan:**
  - (a) kode kategori kondisi;
  - (b) jarak meter;
  - (c) lainnya, mohon dijelaskan.
- **Setelah diputuskan:** perhitungan risiko vegetasi dapat disusun.

### 5. Kode pertumbuhan 1–4

- **Bukti:** sebaran kode 1 / 2 / 3 / 4 = 6794 / 5949 / 1080 / 3160 pohon. Belum ada keterangan
  arti kode.
- **Dampak:** laju pertumbuhan tidak dapat dipakai untuk menjadwalkan ROW.
- **Pilihan:** PLN memberi tabel arti kode, misalnya kecepatan tumbuh per jenis.
- **Setelah diputuskan:** kode dipetakan ke perhitungan risiko.

### 6. Referensi resmi jarak bebas & pertumbuhan

- **Bukti:** 0 referensi jarak/pertumbuhan yang terverifikasi di sistem. Semantik jarak kabel
  belum terverifikasi.
- **Dampak:** ambang "berbahaya" tidak dapat ditetapkan tanpa referensi resmi.
- **Pilihan:**
  - (a) PLN menyerahkan dokumen standar (SPLN / SOP UP3);
  - (b) menetapkan ambang sementara secara tertulis.
- **Setelah diputuskan:** referensi diimpor sebagai data terverifikasi dan risiko dihitung.

### 7. Riwayat gangguan tambahan

- **Bukti:**
  - Data saat ini 534 gangguan, Jan–Nov 2026 (± 9 bulan yang labelnya sudah matang). 90 penyebab
    kosong; Nov 100 % kosong, Okt 89 %.
  - 520 kejadian baru dimuat setelah lebih dari 7 hari, sehingga waktu tersedianya informasi tidak
    diketahui.
- **Dampak:** data belum cukup untuk melatih dan menguji model prediksi.
- **Permintaan (usulan kebutuhan data dari tim pengembang, belum persyaratan resmi yang disahkan):**
  - ekspor APKT sebanyak mungkin sebelum Jan 2026 (usulan: 24 bulan), berisi:
    - no. transaksi;
    - tanggal dan jam lepas/masuk;
    - penyulang;
    - keypoint pemutus;
    - Section;
    - penyebab, sifat, dan jenis hewan;
  - bila tersedia: waktu pertama dicatat dan waktu koreksi penyebab;
  - konfirmasi bahwa Jan–Nov 2026 tercatat lengkap;
  - riwayat pemasangan APKUK dan pekerjaan ROW per tiang/pohon.
- **Setelah diterima:** dataset diperluas dan diuji pada periode yang belum pernah dipakai. Panjang
  riwayat yang benar-benar dibutuhkan ditetapkan bersama kriteria ML-0 (butir 8).

### 8. Kriteria penerimaan ML (ML-0)

- **Bukti:**
  - Gerbang validasi ML: dari 16 syarat, 3 terpenuhi, 11 belum terpenuhi, dan 2 belum
    terdefinisi.
  - Model gangguan dihitung per Section per minggu, sedangkan WO APKUK dipilih per tiang per shift.
    Penghubungnya belum ditetapkan.
- **Dampak:** tanpa kriteria resmi, model tidak dapat dinyatakan siap dan ML tetap menghambat GO
  LIVE (D-2).
- **Ambang sementara:** gerbang memakai minimal 2 capture point-in-time dan 12 bulan label matang.
  Keduanya **usulan tim pengembang**, belum disahkan.
- **Yang perlu ditetapkan:**
  - sasaran (jenis gangguan);
  - satuan prediksi;
  - horizon;
  - metrik utama dan ambang lulus;
  - cara menurunkan prioritas tiang dari risiko Section.
- **Setelah diputuskan:** gerbang diisi dengan ambang resmi, lalu evaluasi pada periode baru.

### 9. Aturan kuota

- **Aturan kerja yang dipakai pengembangan saat ini** (keputusan pengembangan Rafi terakhir; belum
  ada bukti pengesahan PLN):
  - WO SYSTEM POSKO maksimal 6 per POSKO per shift;
  - WO SYSTEM ROW maksimal 10 per tim per hari;
  - WO manual berada **di luar** kuota SYSTEM.
- **Konflik yang tercatat:**
  - Keputusan H (29 Okt 2026): WO manual APKUK ikut kuota 6 dan ditolak bila shift penuh.
  - Generator APKUK legacy (SPS) masih menghitung WO manual yang dibuat sebelum generate ke dalam
    slot 6, sehingga generator membuat lebih sedikit WO SYSTEM. WO manual sendiri tidak pernah
    ditolak (sejak 23 Nov 2026).
  - Jalur INSPEKSI/ROW hanya menghitung WO SYSTEM, sesuai aturan kerja di atas.
- **Dampak:** dalam satu shift, jumlah WO SYSTEM yang dibuat generator legacy berbeda dari jalur
  INSPEKSI untuk keadaan yang sama, dan total WO bisa melebihi 6.
- **Keputusan yang masih dibutuhkan:**
  - **Jalur legacy:** diselaraskan (manual di luar kuota SYSTEM) atau dipensiunkan saat jalur
    INSPEKSI aktif; keputusan H dicabut atau diganti secara tertulis.
  - **Limpahan (reschedule disetujui):** keputusan 29 Okt menyatakan masuk kuota 6 shift penerima.
    Jalur INSPEKSI belum menghitungnya. Tetap berlaku atau tidak?
  - **Pembatalan:** apakah WO SYSTEM yang dibatalkan membebaskan slot? Legacy: ya, untuk WO manual.
    INSPEKSI: tidak, slot tetap terpakai dan tanpa regenerasi.
  - **Reschedule biasa** (bukan limpahan sah): dihitung di shift asal atau tujuan?
  - **Alokasi beku:** tetap beku per shift tanpa isi ulang, isi ulang eksplisit Admin, atau isi
    ulang otomatis?
- **Setelah diputuskan:** perubahan kecil beserta uji per jalur. Generator tetap nonaktif sampai
  diizinkan.

### 10. Koreksi WO yang sudah selesai

- **Bukti:** WO berstatus SELESAI tidak dapat diubah dari Admin. Saat ini hanya WO Ditugaskan,
  Dikerjakan, atau Dijadwalkan Ulang yang dapat diedit.
- **Dampak:** salah input (jumlah terpasang, petugas, foto) tidak dapat dibetulkan tanpa intervensi
  teknis.
- **Pilihan:**
  - (a) tetap terkunci;
  - (b) koreksi oleh Admin dengan alasan wajib + jejak audit, nilai lama disimpan;
  - (c) koreksi hanya oleh supervisor.
- **Setelah diputuskan:** fitur koreksi beraudit dapat dibuat tanpa mengubah aplikasi mobile.

### 11. Pengesahan kode referensi

- **Bukti:** 24 kode alasan/kategori di aplikasi: 22 berstatus USULAN, 2 berasal dari contoh
  dokumen, 0 resmi PLN. Contoh: AKSES_TERHALANG, IZIN_WARGA_BELUM_ADA, MATERIAL_BELUM_TERSEDIA,
  MENUNGGU_PEMADAMAN.
- **Dampak:** laporan petugas memakai kode yang belum disahkan, sehingga rekap berisiko diubah
  kemudian.
- **Pilihan:**
  - (a) sahkan daftar apa adanya;
  - (b) sahkan dengan perubahan;
  - (c) PLN memberi daftar resmi.
- **Setelah diputuskan:** status kode diubah menjadi resmi. Kode yang sudah dipakai tetap terbaca.

### 12. Infrastruktur produksi

- **Bukti:**
  - Pengembangan dan integrasi memakai sistem utama pengembangan. Tidak dibuat lingkungan gladi
    tambahan.
  - Alat backup `pg_dump` 18.7 sudah sesuai dengan server PostgreSQL 18.7.
  - Pemeriksaan kesiapan produksi lokal terakhir: 17 lulus, 0 gagal, 5 belum dapat diverifikasi,
    6 tidak berlaku.
  - Backup fisik dan latihan pemulihan **belum diuji**. Belum ada lokasi backup di luar server.
- **Dampak:** GO LIVE tidak dapat dilakukan tanpa server produksi, domain/HTTPS, backup off-host,
  dan uji pemulihan yang terbukti.
- **Yang perlu ditetapkan:**
  - penyedia server dan database (versi PostgreSQL);
  - domain dan sertifikat;
  - lokasi dan pemegang backup off-host;
  - jadwal backup pertama dan latihan pemulihan;
  - siapa yang mengoperasikan.
- **Setelah diputuskan:** preflight dijalankan di server produksi, lalu backup pertama dan latihan
  pemulihan.
