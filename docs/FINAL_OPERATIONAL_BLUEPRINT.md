# FINAL OPERATIONAL BLUEPRINT — PLN ULP Sribhawono

| Atribut | Nilai |
|---|---|
| Disusun | 12 Desember 2026 |
| Baseline repo | `main` = `origin/main` = `1f5b9d6`; ada hotfix guard gangguan yang belum di-commit (lihat `WORKFLOW_GAP_AUDIT.md` §1) |
| Target internal GO LIVE | 28 Desember 2026. Ini target kerja, **bukan** jaminan bahwa sistem siap. |
| Dokumen pendamping | `docs/WORKFLOW_GAP_AUDIT.md` (bukti dan gap), `docs/INTEGRATED_GO_LIVE_ROADMAP.md` (paket kerja) |
| Status | Draf untuk ditinjau Rafi. Belum ada implementasi yang dimulai berdasarkan dokumen ini. |

---

### Catatan WP-01 (13 Desember 2026)

WP-01 sudah diimplementasikan lokal pada branch `main` dengan HEAD `b8093aa`; `origin/main` tetap `1f5b9d6`. Scheduler SPS default nonaktif melalui `SPS_SYNC_ENABLED=false`; bila diaktifkan, tiga entry point SPS memakai mode `--scheduled` yang memaksa dry-run, fingerprint preview, lalu apply. `railway-sync.sh` juga default no-op dan menolak jalur aktif tanpa `SPS_SYNC_REQUIRE_PREVIEW=true`.

Perbaikan admin: stat-card tidak lagi memformat numeric string dua kali, sidebar detail WO mengikuti `team_type`, dan dashboard menempatkan fokus pekerjaan hari ini, pekerjaan belum selesai, serta antrean keputusan sebelum inventaris. Tidak ada migrasi, sync/apply, perubahan data bisnis, Flutter, atau implementasi WP-02.

## 0. Cara membaca dokumen ini

Setiap aturan diberi salah satu label sumber berikut. Label ini wajib dipertahankan saat dokumen diperbarui.

| Label | Arti |
|---|---|
| **[RAFI]** | Keputusan pengembangan Rafi: hasil diskusi 58 pertanyaan dan walkthrough Web Admin. Mengikat untuk pengembangan, tetapi **bukan** pengesahan resmi PLN. |
| **[PLN-OK]** | Aturan PLN yang sudah terkonfirmasi resmi. *Saat dokumen ini disusun, belum ada aturan yang punya bukti pengesahan tertulis di repo.* Label ini disiapkan untuk dipakai nanti. |
| **[PLN-?]** | Aturan PLN yang masih perlu dikonfirmasi, misalnya semantik jarak vegetasi, batas aman, DT-8, identitas APKT, dan kewajiban lapor gangguan. |
| **[USUL]** | Usulan teknis yang belum disetujui. Boleh diimplementasikan hanya setelah Rafi menyetujui. |
| **[IMPL]** | Perilaku aktual kode pada `1f5b9d6` dan working tree. Rinciannya ada di `WORKFLOW_GAP_AUDIT.md`. |

Prinsip yang dipakai:

- Bila ada konflik, **keputusan terbaru Rafi mengalahkan** dokumen lama, tes lama, dan kode lama.
- Konflik itu tidak diselesaikan diam-diam. Setiap konflik dicatat di §17 (aturan yang digantikan) dan di matriks gap.
- Dokumen historis **tidak dihapus**. Mereka tetap menjadi catatan keputusan pada masanya.

---

## 1. Identitas dan cakupan

1. **[RAFI]** Cakupan sistem hanya ULP Sribhawono: penyulang, POSKO, Section, dan aset di wilayah ULP ini.
2. **[RAFI]** Peran:

| Peran | Kanal | Fungsi |
|---|---|---|
| TL Teknik | Web Admin (satu-satunya pengguna web) | Memantau, mengelola, memvalidasi, mengoreksi, mengevaluasi |
| POSKO | Mobile | WO rutin APKUK, PASILA, P0, Laporan Gangguan |
| ROW | Mobile | WO vegetasi (RABAS / PANGKAS / TEBANG) |
| HARSUS | Mobile | Pekerjaan khusus pada aset jaringan |
| INSPEKSI | Mobile | Patroli dan pelaporan titik bermasalah, termasuk pembaruan vegetasi |

3. **[RAFI]** Semua peran memakai **satu database dan satu alur kerja**. Pemisahan antarperan dilakukan lewat hak akses, bukan dengan salinan data.
4. **[RAFI]** Pembagian kanal:
   - Web untuk *monitor, kelola, validasi, koreksi, evaluasi*.
   - Mobile untuk *eksekusi dan pelaporan lapangan*.
5. **[RAFI]** Peta jaringan hanya untuk visualisasi. Tidak ada pelacakan GPS petugas dan tidak ada dispatch dari peta.

## 2. Dashboard TL Teknik

1. **[RAFI]** Urutan fokus dari atas ke bawah:
   1. **Pekerjaan hari ini**: shift berjalan, WO per tim, status.
   2. **Pekerjaan belum selesai**: terlambat, reschedule, macet.
   3. **Laporan dan temuan yang perlu keputusan**: verifikasi, ACC temuan, limpahan, koreksi.
2. **[RAFI]** Inventaris jaringan dan analitik adalah informasi pendukung. Letaknya di bawah atau di halaman lain.
3. **[RAFI]** Tidak ada redesain total. Yang diubah adalah urutan, istilah yang lebih sederhana, dan kepadatan informasi.

## 3. POSKO — generator WO rutin (APKUK)

### 3.1 Shift dan waktu generator

| Shift | Jam (WIB) | Generator berjalan |
|---|---|---|
| A | 08:00–16:00 | 08:15 |
| B | 16:00–00:00 | 16:15 |
| C | 00:00–08:00 (dini hari D+1) | 00:15 |

- **[RAFI]** Generator mengeluarkan WO harian secara otomatis, **tanpa ACC awal** dari TL Teknik.
- **[RAFI]** Hari operasional D berjalan dari 08:00 hari D sampai 08:00 hari D+1. Shift C tetap milik hari operasional D. Ini sama dengan **[IMPL]** `ShiftService`.

### 3.2 Kuota

1. **[RAFI]** Generator menerbitkan **maksimal 6 WO rutin per POSKO per shift**.
2. **[RAFI]** WO hasil reschedule yang jatuh pada shift itu **mengurangi slot baru**. Contoh: ada 2 WO reschedule, maka WO baru paling banyak 4.
3. **[RAFI]** WO reschedule mendapat **prioritas tertinggi** dalam daftar shift itu.
4. **[RAFI]** **WO manual Admin boleh melebihi 6.** WO manual tidak memblokir dan tidak ditolak oleh kuota generator.
   - **[USUL]** WO manual tetap ditampilkan di monitor kuota sebagai “di luar kuota”.
5. **[RAFI]** **P0 berada di luar kuota.**
6. **[RAFI]** Generator **tidak memaksakan** angka 6 bila kandidat valid kurang.
7. **[RAFI]** **Catch-up** diperbolehkan selama shift masih berjalan, misalnya generator gagal atau server mati pada 08:15 lalu pulih pada 09:30. Catch-up tidak boleh menyebabkan penerbitan ganda.
8. **[RAFI]** Urutan prioritas hanya **rekomendasi**.
   - Petugas boleh memilih urutan pengerjaan.
   - Petugas boleh mengerjakan lebih dari satu WO sekaligus.
9. **[PLN-?] / keputusan terbuka**: perlakuan kuota untuk kasus berikut belum eksplisit. Lihat §16.
   - WO yang dibatalkan
   - Limpahan
   - Reopen
   - Penggantian target
   - Reschedule yang **diajukan tetapi belum diputuskan**

### 3.3 Ketahanan generator

- **[RAFI]** Generator harus tahan terhadap:
  - retry
  - restart server
  - eksekusi bersamaan
  - catch-up
  - pergantian tanggal di tengah malam (shift C)
- **[USUL]** Satu alokasi per (hari operasional, shift, POSKO). Kunci advisory dipakai saat alokasi. Penerbitan ulang hanya untuk **slot yang masih kosong**.
- **[USUL]** Kandidat yang lokasi atau asetnya sedang menjadi target WO aktif lain tidak diterbitkan ulang.

## 4. ROW

1. **[RAFI]** Generator ROW berjalan otomatis setiap pagi pukul **08:15**.
2. **[RAFI]** Generator menerbitkan **maksimal 10 WO SYSTEM per tim per hari**. WO manual Admin terpisah dari kuota ini.
3. **[RAFI]** Jenis pekerjaan: **RABAS, PANGKAS, TEBANG**.
4. **[RAFI]** Sumber kandidat:
   - temuan yang sudah divalidasi
   - data vegetasi yang layak pakai
   - Prioritas memakai mesin intelijen setelah mesin itu tervalidasi. Sebelum itu dipakai ranking baseline yang transparan.
5. **[RAFI]** Hasil ROW memperbarui jarak vegetasi, kondisi pascakerja, dan foto, **tanpa menghapus riwayat sebelumnya** (histori temporal).
6. **[PLN-?]** Hal berikut belum boleh menjadi aturan operasional sebelum dikonfirmasi:
   - jarak aman dan batas aman
   - laju pertumbuhan pohon
   - semantik DT-8
7. **Keputusan terbuka**: apakah jenis pekerjaan dan tim penerima masih harus diklasifikasi Admin, atau cukup direkomendasikan sistem lalu dikonfirmasi Admin.

## 5. HARSUS

1. **[RAFI]** HARSUS tidak punya generator harian. Sumber WO HARSUS hanya:
   - penugasan langsung TL Teknik
   - temuan yang sudah di-ACC
   - limpahan yang sudah di-ACC
2. **[RAFI]** HARSUS **tidak mengerjakan P0**.
3. **[RAFI]** Jenis aset target tidak diperluas tanpa kajian keselamatan dan kompetensi.
   - **[IMPL]** Saat ini WO manual HARSUS wajib menunjuk *keypoint*.
4. **[RAFI]** Rantai **temuan → WO asal → WO tindak lanjut** harus tetap tertelusur.

## 6. INSPEKSI

1. **[RAFI]** Sistem merekomendasikan **area** lewat mesin intelijen. Rute dipilih sendiri oleh tim.
2. **[RAFI]** Tim hanya melaporkan **titik bermasalah**. Setiap temuan memerlukan validasi TL Teknik.
3. **[RAFI]** Temuan APKUK yang di-ACC masuk ke **kolam kandidat generator POSKO**.
   - ACC temuan rutin **tidak** langsung menerbitkan WO.
   - Temuan mendesak boleh dijadikan **WO manual**.
4. **[RAFI]** INSPEKSI boleh mencatat **pembaruan vegetasi**.
5. **[USUL — perlu konfirmasi]** Fitur “kunjungan jujur tanpa temuan” dipakai sebagai pengaman kualitas data.
   - Ketiadaan temuan **bukan** bukti bahwa jaringan sehat.

## 7. PASILA

1. **[RAFI]** PASILA adalah patroli POSKO, **bukan** WO aset.
2. **[RAFI]** PASILA terbuka bila salah satu kondisi ini terpenuhi:
   - Semua WO yang ditugaskan pada shift itu sudah selesai, **atau** sudah punya pengajuan reschedule yang sah. Pengajuan reschedule tidak perlu menunggu ACC.
   - Generator **sudah berjalan** dan tidak menugaskan WO yang valid.
3. **[RAFI]** PASILA **tidak boleh** terbuka hanya karena generator tidak berjalan atau gagal.
4. **[RAFI]** Target operasionalnya adalah pembukaan **otomatis** berdasarkan kondisi di atas.
5. **[RAFI]** Satu sesi PASILA boleh menghasilkan banyak P0 dan banyak temuan. Laporan nihil diperbolehkan.
6. **[RAFI]** Sesi, laporan patroli, WO, dan P0 adalah **konsep yang berbeda**.
7. **[RAFI]** Sistem tidak membuat laporan nihil otomatis dan tidak menutup sesi historis tanpa bukti.

## 8. P0

1. **[RAFI]** P0 adalah pekerjaan tambahan yang dikerjakan POSKO. P0 muncul saat WO harian **atau** saat PASILA.
2. **[RAFI]** P0 **tidak memerlukan ACC sebelum dikerjakan**.
   - Petugas bertindak bila kompetensi, kewenangan, waktu, dan keselamatan memungkinkan.
   - TL Teknik **memverifikasi hasilnya**.
3. **[RAFI]** Jumlah P0 tidak dibatasi, dan P0 tidak mengurangi kuota generator.
4. **[RAFI]** P0 yang tidak tuntas berubah menjadi **temuan**. P0 itu **tidak** otomatis terbawa ke shift berikutnya.
   - TL Teknik memvalidasi tindak lanjutnya ke POSKO, ROW, atau HARSUS.
   - Riwayat tindakan yang sudah dilakukan tetap disimpan.
5. **[RAFI]** Bila usulan P0 ditolak, **tidak ada kewajiban P0 pengganti**.
6. **[RAFI]** Tiga hal ini dibedakan:
   - (a) P0 langsung di lapangan
   - (b) temuan yang perlu tindak lanjut
   - (c) penugasan manual Admin

## 9. Limpahan

1. **[RAFI]** Limpahan memerlukan ACC TL Teknik.
2. **[RAFI]** Bila pekerjaan tambahan ditemukan saat mengerjakan WO asal dan pekerjaan itu **independen**:
   - WO asal **tidak** otomatis berhenti atau ditutup.
   - WO tindak lanjut tertaut ke temuan atau sumbernya.
3. **[RAFI]** Dua hal ini dibedakan:
   - **limpahan pekerjaan utama**: WO asal memang tidak bisa diselesaikan oleh tim ini;
   - **temuan tambahan independen**.
4. **[RAFI]** Status `SELESAI_DITERUSKAN` **tidak dihapus** sebelum penggunaannya untuk limpahan pekerjaan utama selesai diaudit.

## 10. Reschedule

1. **[RAFI]** Petugas mengisi alasan dan memilih tanggal berikutnya.
2. **[RAFI]** Pengajuan reschedule yang sah sudah cukup untuk melanjutkan ke PASILA, **tanpa menunggu ACC**.
3. **[RAFI]** WO yang belum selesai di akhir shift harus di-reschedule. WO reschedule mendapat prioritas tertinggi dan mengurangi slot generator.
4. **[RAFI]** Contoh alasan yang sah: gangguan mendadak, cuaca, dan hambatan nyata di lapangan.
5. **[RAFI]** TL Teknik tetap dapat meninjau reschedule.
6. **Keputusan terbuka**: apakah jadwal baru langsung berlaku saat diajukan, dengan TL Teknik hanya meninjau dan bisa mengoreksi, atau masih perlu persetujuan administratif sebelum jadwal berpindah. Lihat §16.

## 11. Pengelolaan WO oleh TL Teknik

1. **[RAFI]** TL Teknik boleh membuat WO manual di luar kuota.
2. **[RAFI]** TL Teknik boleh **mengganti target** WO **sebelum dimulai**, tidak setelahnya.
   - WO yang diganti pindah ke urutan terakhir.
   - Penggantian **tidak** menambah kuota tersembunyi.
3. **[RAFI]** TL Teknik boleh **mengoreksi laporan** yang sudah selesai.
4. **[RAFI]** TL Teknik boleh **membuka ulang (reopen)** WO yang sudah selesai.
   - TL Teknik menentukan tanggal reopen.
   - Bila tanggalnya “hari ini”, WO boleh langsung diterbitkan.
5. **[USUL]** Rekomendasi teknis:
   - Edit jadwal dipisahkan dari penggantian target.
   - Riwayat sebelum dan sesudah disimpan.
   - Laporan dan foto lama tetap disimpan.
   - Setiap tindakan wajib disertai alasan.
   - Konflik dengan aset yang sedang aktif dicegah.
   - Laporan offline yang datang terlambat ke WO yang sudah di-reopen atau dikoreksi ditangani dengan jelas.
   - Realisasi tidak dihitung dua kali.

## 12. Bukti lapangan

1. **[RAFI]** Setiap laporan memuat minimal satu foto **SEBELUM** dan satu foto **SESUDAH**.
2. **[RAFI]** GPS **tidak** menjadi syarat tombol Mulai.
3. **[RAFI]** Tombol navigasi Google Maps wajib ada.
4. **[RAFI]** Roster mengikuti pola rotasi. Petugas yang terjadwal **bukan** bukti petugas yang benar-benar hadir.
   - Petugas aktual dicatat di laporan.

## 13. Modul baru — Laporan Gangguan (POSKO)

1. **[RAFI]** Dua hal ini dibedakan:
   - **potensi gangguan**: temuan atau P0;
   - **gangguan aktual**: trip atau padam.
2. **[RAFI]** Modul ini menjadi sumber riwayat gangguan baru setelah SPS ditinggalkan.
3. **[RAFI]** Field laporan:
   - penyulang
   - waktu
   - lokasi atau aset, bila diketahui
   - penyebab, bila diketahui
   - waktu normal kembali
   - durasi
   - catatan
   - bukti
   Penyebab dan lokasi yang belum diketahui **tidak dipaksakan**.
4. **[RAFI]** Akses ke modul ini **tidak** bergantung pada WO selesai atau PASILA.
5. **[USUL]** Validasi TL Teknik dipakai sebagai pengaman kualitas data.
6. **[PLN-?]** Belum diputuskan:
   - kewajiban lapor petugas
   - identitas APKT
   - aturan koreksi
   - penanganan laporan duplikat

## 14. Kemandirian data (keluar dari AppSheet / SPS)

1. **[RAFI]** Setelah GO LIVE, aplikasi mengelola sendiri:
   - aset, tiang, dan gardu
   - penyulang
   - Section
   - keypoint
   - POSKO
   - tim dan petugas
   - roster
   - vegetasi
   - APKUK
   - riwayat gangguan
   - temuan
   - riwayat pekerjaan
2. **[RAFI]** TL Teknik dapat menambah dan mengubah master aset. INSPEKSI dan ROW memperbarui data vegetasi.
3. **[RAFI]** Data historis dan integrasi lama **tidak dihapus** sebelum cutover tervalidasi.
   - Sinkronisasi SPS tetap berjalan dalam mode terkendali sampai cutover.

## 15. Mesin intelijen dan ekspor

1. **[RAFI]** Tiga tujuan mesin intelijen:
   - (a) prediksi gangguan per penyulang
   - (b) prioritas pekerjaan harian
   - (c) ukuran efektivitas pemeliharaan
2. **[RAFI]** TL Teknik boleh menimpa (override) prioritas. Rekomendasi asli tetap disimpan untuk evaluasi.
3. **[RAFI]** Analitik historis **bukan** prediksi ML. Tidak boleh ada klaim kausal tanpa desain evaluasi yang layak.
4. **[RAFI]** ML tetap berstatus riset sampai gate lulus. **[IMPL]** Ketiga flag ML bernilai `false`.
5. **[RAFI]** Ekspor tersedia dalam **Excel dan PDF**, untuk semua data maupun hasil filter. Ekspor menjaga:
   - batas akses
   - arti kolom
   - periode
   - sumber data
   **[IMPL]** Saat ini baru tersedia CSV untuk WO.

## 16. Keputusan yang masih terbuka

| # | Pertanyaan | Untuk | Dampak bila tertunda |
|---|---|---|---|
| D-01 | Apakah reschedule yang **diajukan** (belum diputuskan) sudah memindahkan WO dan mengurangi slot di shift tujuan, atau baru setelah ditinjau? | Rafi | Kuota, PASILA, state machine |
| D-02 | Apakah WO dibatalkan, limpahan, reopen, dan WO hasil penggantian target dihitung dalam kuota 6? | Rafi | Kuota generator |
| D-03 | Apakah WO manual Admin di shift yang sama ditampilkan sebagai “di luar kuota” saja, atau tetap mengurangi slot generator ketika belum penuh? | Rafi | Generator |
| D-04 | Batas catch-up: sampai jam berapa dalam shift? Misalnya bila sisa shift kurang dari 2 jam, apakah generator tidak menerbitkan lagi? | Rafi | Generator |
| D-05 | Apakah klasifikasi jenis pekerjaan dan tim ROW cukup berupa rekomendasi sistem plus konfirmasi Admin? | Rafi | Generator ROW |
| D-06 | Semantik jarak vegetasi, batas aman, pertumbuhan, DT-8 | PLN | Prioritas ROW, pembaruan vegetasi |
| D-07 | Jenis aset target HARSUS di luar keypoint | Rafi + kajian K3 | Form HARSUS |
| D-08 | Apakah fitur kunjungan INSPEKSI tanpa temuan diwajibkan? | Rafi | Mobile INSPEKSI |
| D-09 | Apakah P0 yang muncul saat WO harian (di luar sesi PASILA) memakai entitas sesi atau tertaut ke WO asal? | Rafi | Model P0 |
| D-10 | Apakah `SELESAI_DITERUSKAN` dipertahankan khusus untuk limpahan pekerjaan utama? | Rafi | State machine WO |
| D-11 | Laporan Gangguan: kewajiban lapor, identitas APKT, koreksi, duplikat, perlu tidaknya validasi TL | Rafi + PLN | Modul gangguan |
| D-12 | Reopen: apakah realisasi lama dihapus dari statistik atau tetap dihitung sebagai “selesai lalu dibuka ulang”? | Rafi | Analitik |
| D-13 | Ambang `min_valid_ratio` 0,95 untuk guard gangguan, dan flag cron integritas | Rafi | Sinkronisasi SPS |
| D-14 | Persetujuan APKUK apply, rekonsiliasi #200, dan duplikat F.JATILAN.001149 | Rafi | Data APKUK |

## 17. Aturan lama yang digantikan

Aturan lama di bawah ini tetap tercatat di dokumen historisnya. Mulai sekarang yang berlaku adalah blueprint ini, **setelah** paket kerja terkait diimplementasikan. Sampai saat itu, perilaku aktual sistem masih mengikuti aturan lama (lihat `WORKFLOW_GAP_AUDIT.md`).

| Aturan lama | Sumber lama (kode / UI) | Pengganti |
|---|---|---|
| Generator APKUK berjalan pukul 00:05, 08:05, 16:05, sekali per shift | `routes/console.php` (cron `5 0,8,16 * * *`) | 00:15, 08:15, 16:15, plus catch-up selama shift berjalan (§3) |
| WO manual Admin dan pemindahan jadwal Admin memakai slot dan **ditolak** bila shift penuh (“Tidak ada override”) | `ApkukShiftQuota` | WO manual boleh melebihi 6 (§3.2) |
| WO reschedule baru menjadi *carry-over* setelah **disetujui** | `ApkukShiftQuota::scheduled()` (filter `STATUS_DISETUJUI`) | Pengajuan sah sudah cukup (§10); detailnya keputusan terbuka D-01 |
| Generator ditolak di lingkungan non-lokal sampai model ML terlatih dan tervalidasi | `ApkukGeneratorGuard` | Generator memakai ranking baseline transparan. ML tetap riset (§15). |
| P0 SYSTEM menunggu ACC Admin, penolakan mewajibkan P0 pengganti, setiap P0 terikat sesi PASILA | `P0Service`, `P0Item` (`REPLACEMENT_WAJIB`, `MENUNGGU_PENGGANTI`), halaman P0 | P0 lapangan tanpa ACC awal, tanpa pengganti wajib, bisa muncul saat WO harian (§8) |
| PASILA dibuka di awal shift tanpa melihat WO; mode manual Admin; rujukan “enam POSKO” | `PasilaShiftOpener`, halaman PASILA | Dibuka otomatis setelah semua WO selesai atau di-reschedule, atau generator berjalan tanpa WO (§7) |
| ACC limpahan menutup WO asal (`SELESAI_DITERUSKAN`) | `WorkOrderReviewService::approveEscalation` | Temuan independen tidak menutup WO asal (§9) |
| Dashboard: Inventaris dan Infrastruktur di atas Monitoring Harian | `admin/dashboard` | Pekerjaan hari ini di posisi teratas (§2) |
| WO terminal tidak dapat dibuka ulang | `WorkOrderStatus` (status terminal tanpa transisi) | Reopen oleh TL Teknik (§11) |
| Master data hanya mencakup tim, petugas, kode, jadwal; katalog aset baca-saja (staging SPS) | `MasterDataManageController::TYPES`, `AssetCatalogController` | CRUD aset mandiri (§14) |

## 18. Hal yang **tidak** diklaim oleh dokumen ini

- PLN **belum** mengesahkan keputusan [RAFI] secara resmi.
- Blueprint ini **tidak** menyatakan bahwa sistem siap GO LIVE pada 28 Desember 2026.
- Blueprint ini **tidak** memuat kredensial, data personel sensitif, foto, dataset, atau data mentah PLN.

## 19. Addendum implementasi WP-02 (13 Desember 2026)

Untuk paket kerja WP-02, keputusan pengembangan Rafi yang menggantikan status terbuka D-01, D-02, D-03, D-04, dan D-10 adalah:

- reschedule baru yang valid langsung efektif; `MENUNGGU_ACC` dipertahankan hanya untuk kompatibilitas legacy;
- kuota rutin dilacak dengan ledger append-only; generator dan reschedule efektif memakai enam slot, sedangkan manual, P0, reopen, dan penggantian target berada di luar kuota;
- generator normal berjalan 15 menit setelah awal shift dan catch-up berhenti tepat dua jam sebelum akhir shift;
- `SELESAI_DITERUSKAN` dipertahankan untuk limpahan utama, bukan eskalasi independen.

Implementasi lokal dan handover rinci dicatat dalam `docs/WP02_POSKO_OPERATIONAL_CYCLE.md` serta `docs/MOBILE_HANDOVER_WP02.md`. Catatan ini tidak mengubah keputusan PLN yang belum disahkan dan tidak menyatakan lingkungan produksi telah diaktifkan.

## 20. Addendum implementasi WP-03 (14 Desember 2026)

WP-03 diimplementasikan secara lokal di balik flag `P0_FIELD_WORKFLOW_ENABLED`, yang secara bawaan mati. Migrasi aditifnya diterapkan ke DB dev lokal pada 14 Desember 2026 (batch 13) atas persetujuan Rafi; belum ke DB bersama atau produksi.

Keputusan teknis:

- **D-09**: P0 dari WO harian tertaut ke WO asal (`p0_items.source_work_order_id`) tanpa sesi PASILA fiktif. P0 dari PASILA tetap tertaut ke sesi.
- **D-10**: `SELESAI_DITERUSKAN` dipakai untuk limpahan UTAMA dan konversi P0 menjadi temuan. Keduanya bukan penyelesaian fisik. Limpahan INDEPENDEN tidak mengubah WO induk.

Aturan lama §17 tentang "P0 SYSTEM menunggu ACC, pengganti wajib, P0 terikat sesi" dan "ACC limpahan menutup WO asal" tergantikan pada jalur baru. Data lama tetap dibaca apa adanya.

Rincian ada di `docs/WP03_FIELD_P0_AND_ESCALATION.md` dan `docs/MOBILE_HANDOVER_WP03.md`. Catatan ini bukan pengesahan PLN. Kebijakan K3 tentang jenis pekerjaan yang layak bagi POSKO tidak ditetapkan sistem.

## 21. Addendum implementasi WP-04 dan WP-05 (14 Desember 2026)

**WP-04.** Migrasi diterapkan ke DB dev lokal (batch 14). TL Teknik dapat mengganti target sebelum WO dimulai, membuka kembali WO `SELESAI` non-P0, dan mengoreksi laporan secara append-only. Kiriman Android lama untuk WO yang targetnya pernah diganti ditolak (`409 WO_TARGET_REVISION_REQUIRED`). Rincian ada di `docs/WP04_WORK_ORDER_MANAGEMENT.md`.

**WP-05.** Diimplementasikan di `main`. Migrasi aditif `2026_12_16_000001` **belum diterapkan**.

- Temuan INSPEKSI divalidasi TL Teknik dengan pilihan ACC, tolak, atau minta koreksi.
- Kolam kandidat internal menurunkan status setiap temuan: menunggu validasi, perlu koreksi, ditolak, disetujui (terbit manual), kandidat tersedia, sudah ditugaskan, sudah ditangani, atau tertahan beserta alasannya.
- Generator POSKO menyertakan temuan POSKO yang sudah di-ACC tanpa memerlukan SPS. Satu tiang tidak pernah menjadi dua WO.
- Generator ROW harian berjalan pukul 08:15 WIB dengan batas 10 WO SYSTEM per tim. WO manual berada di luar kuota. Generator memakai alokasi unik per tim per hari dan mencatat audit setiap run. Flag `ROW_GENERATOR_ENABLED` mati secara bawaan, dan scheduler tidak terdaftar.
- Observasi vegetasi bersifat append-only per ID POHON, dengan jarak mentah dan satuan eksplisit. Observasi hanya mencatat kondisi aktual, bukan risiko menurut standar PLN.

Aturan lama yang tergantikan: "P0 wajib terkait PASILA" (lihat WP-03). ACC temuan tanpa WO tindak lanjut kini menjadi jalur rutin: temuan masuk kolam kandidat generator. Penerbitan WO manual saat ACC atau sesudahnya tetap tersedia untuk temuan mendesak.

Yang **tidak** ditetapkan sistem dan menunggu PLN:

- ambang jarak aman;
- satuan data SPS lama;
- arti DT8;
- laju pertumbuhan;
- tanggal bahaya;
- tingkat risiko vegetasi;
- aturan limpahan ROW.

Rincian ada di `docs/WP05_INSPECTION_AND_ROW.md`.

## 22. Addendum implementasi WP-06 s.d. WP-08 (14 Desember 2026)

- **[IMPL]** §13 Laporan Gangguan:
  - validasi TL kini menahan kemungkinan duplikat (APKT sama ditolak; kejadian berdekatan perlu konfirmasi "berbeda");
  - analitik gabungan tanpa hitung ganda;
  - layer gangguan internal di Peta Jaringan (default mati).
- **[IMPL]** §14 Kemandirian data:
  - registri aset jaringan internal (provenance SPS_REF/INTERNAL) dan kebutuhan APKUK yang dicatat TL tanpa SPS, keduanya masuk alur penugasan;
  - ekspor CSV, Excel (.xlsx) dan Cetak/PDF;
  - migration `2026_12_19_000001` belum diterapkan.
- **[IMPL]** §15 Mesin intelijen — ketiga tujuan disediakan sebagai **pratinjau baca saja** di Intelligence Engine:
  - risiko gangguan per penyulang: indeks relatif, bukan probabilitas;
  - rekomendasi prioritas: memakai pratinjau generator yang berlaku, TL tetap memutuskan;
  - efektivitas pemeliharaan: deskriptif, saat ini data tidak memadai.
- Prinsip §15.3–§15.4 tetap berlaku: analitik historis bukan prediksi ML, tidak ada klaim kausal, dan ML tetap riset sampai gerbang lulus. Rincian: `docs/WP08_INTELLIGENCE_ENGINE.md`.
