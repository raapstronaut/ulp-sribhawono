# INTEGRATED GO LIVE ROADMAP — PLN ULP Sribhawono

| Atribut | Nilai |
|---|---|
| Disusun | 12 Desember 2026 |
| Acuan | `FINAL_OPERATIONAL_BLUEPRINT.md` (aturan) dan `WORKFLOW_GAP_AUDIT.md` (gap, dengan ID seperti C5 atau H1) |
| Target internal | GO LIVE 28 Desember 2026, sekitar 16 hari kalender dari tanggal penyusunan |
| Status | WP-01 dan WP-02 tersedia di `main`; migration ledger WP-02 sudah diterapkan pada database development lokal. Belum ada aktivasi produksi. |

Checkpoint kerja saat ini: branch `main`; WP-01 dan WP-02 telah diimplementasikan lokal. Hanya migration ledger WP-02 yang disetujui dan diterapkan pada database development lokal; tidak ada migration production/Neon, generator, sync/apply, scheduler, atau perubahan data bisnis yang dijalankan. Target 28 Desember tetap target internal, bukan jaminan GO LIVE.

## 0. Penilaian jujur terhadap target 28 Desember

Ada 16 kebutuhan berstatus MISSING dan 11 berstatus CONFLICTING_LEGACY. Beberapa di antaranya mengubah state machine dan kontrak mobile, yaitu P0, reschedule, dan PASILA.

Karena itu **tidak realistis** menyelesaikan seluruh blueprint sebelum 28 Desember. Usulannya adalah membagi pekerjaan ke dalam dua lingkup:

- **GO LIVE inti (sebelum 28/12)**:
  - WP-01: stabilisasi
  - WP-02: siklus POSKO
  - WP-03: P0 dan limpahan
  - WP-04: pengelolaan WO oleh TL
  - Pada masa ini SPS tetap menjadi sumber data master **dalam mode terkendali**.
- **Pasca GO LIVE (Januari 2027 dan seterusnya)**:
  - WP-05: INSPEKSI, ROW, dan vegetasi
  - WP-06: Laporan Gangguan
  - WP-07: kemandirian data dan cutover SPS
  - WP-08: UI dan ekspor
  - WP-09: intelijen

Bila Rafi menilai Laporan Gangguan wajib ada saat GO LIVE, WP-06 dalam versi minimal (catat dan lihat, tanpa intelijen) bisa ditarik maju. Konsekuensinya, WP-04 digeser.

**Keputusan lingkup ini milik Rafi.**

Setiap paket memerlukan:

- keputusan bisnis yang tercantum sudah dijawab sebelum mulai;
- tes regresi terarah, lalu full regression di akhir paket;
- review sebelum commit.

---

## WP-01 — Stabilisasi baseline dan pengaman scheduler *(direkomendasikan pertama)*

| Aspek | Isi |
|---|---|
| Tujuan | Menutup risiko yang sudah diketahui sebelum fitur baru mana pun dibangun atau scheduler diaktifkan |
| Lingkup | (1) Commit hotfix guard gangguan setelah review. (2) R-01: sync SPS di `routes/console.php` hanya berjalan bila flag eksplisit aktif, dan bila aktif memakai jalur terkendali. (3) Bug U1: format ganda angka di Kualitas Data. (4) Bug U2: sidebar aktif sesuai `team_type` WO. (5) Urutan dashboard (B1) tanpa redesain. |
| Dependensi | Keputusan D-13 (rasio 0,95 dan flag cron integritas) |
| File / modul | `routes/console.php`, `config/sps_sync.php`, `resources/views/admin/data-quality/index.blade.php`, `components/admin/stat-card.blade.php`, `app/Support/AdminNavigation.php`, `resources/views/admin/dashboard*.blade.php` |
| Skema | Tidak ada |
| API / mobile | Tidak ada |
| Kriteria penerimaan | (a) `schedule:list` tidak menampilkan sync SPS saat flag mati. Saat flag aktif, perintah yang terdaftar memakai mode terkendali. (b) Kartu Kualitas Data menampilkan 4.731 (bukan 5) dan nilai ribuan di tab Vegetasi tampil utuh. (c) Detail WO ROW mengaktifkan menu ROW dan detail WO HARSUS mengaktifkan menu HARSUS. (d) Dashboard menampilkan Pekerjaan hari ini, Belum selesai, dan Perlu keputusan di atas Inventaris. (e) Full regression lulus. (f) Tidak ada perubahan data bisnis. |
| Tes regresi | Tes jadwal console, tes render stat-card (nilai ≥ 1000), tes navigasi per `team_type`, tes guard gangguan yang sudah ada |
| Risiko | Mengubah jadwal sync dapat menghentikan pembaruan data yang diharapkan. Mitigasinya: dokumentasikan di runbook. |
| Rollback | Revert commit. Tidak ada migrasi. |

### Status WP-01 dan keputusan D-01 sampai D-14

Implementasi lokal mencakup tiga entry point SPS, guard scheduler default-off, runner Railway dua fase dry-run -> fingerprint -> apply, regression test, perbaikan stat-card, active state navigasi berbasis `team_type`, serta hirarki dashboard. `schedule:list` default tidak mendaftarkan task SPS. Tidak ada sync, apply, migrasi, perubahan data bisnis, atau perubahan Flutter. Penerimaan akhir tetap menunggu review, full regression, dan keputusan aktivasi lingkungan.

| ID | Status saat handoff | Opsi / rekomendasi |
|---|---|---|
| D-01 | OPEN | Pilih reschedule langsung berlaku atau menunggu ACC; rekomendasi: semantik tunggal sebelum WP-02. |
| D-02 | OPEN | Tetapkan ledger kuota untuk batal, limpahan, reopen, dan ganti target. |
| D-03 | OPEN | Rekomendasi: WO manual diterima dan ditandai `outside_quota`. |
| D-04 | OPEN | Tetapkan cutoff catch-up sebagai parameter yang diaudit. |
| D-05 | OPEN | Rekomendasi: klasifikasi ROW tetap memerlukan konfirmasi Admin. |
| D-06 | BLOCKED PLN | Jangan pakai semantik vegetasi untuk prioritas ROW sebelum konfirmasi PLN. |
| D-07 | OPEN | Rekomendasi: HARSUS tetap keypoint-only sampai kajian K3. |
| D-08 | OPEN | Rekomendasi: no-finding dicatat jujur tanpa membuat temuan palsu. |
| D-09 | OPEN | Rekomendasi: relasi P0 eksplisit mendukung sesi dan WO asal tanpa duplikasi. |
| D-10 | OPEN | Rekomendasi: `SELESAI_DITERUSKAN` khusus limpahan utama; eskalasi independen tidak menutup WO asal. |
| D-11 | OPEN / PLN | Putuskan kontrak laporan gangguan sebelum WP-06. |
| D-12 | OPEN | Rekomendasi: histori append-only dan cegah hitung selesai ganda saat reopen. |
| D-13 | OPEN / lokal terkonfigurasi | Local guard memakai 0,95; Rafi perlu menyetujui ambang dan prosedur aktivasi. |
| D-14 | OPEN | Review fingerprint APKUK, rekonsiliasi #200, dan duplikat secara terpisah; tidak ada apply di WP-01. |

Catatan superseding untuk WP-02: D-01, D-02, D-03, D-04, dan D-10 dipakai sebagai keputusan pengembangan lokal. Rinciannya ada di `docs/WP02_POSKO_OPERATIONAL_CYCLE.md`; status produksi tetap menunggu review dan persetujuan aktivasi.

## WP-02 — Siklus POSKO: generator, kuota, reschedule, gate PASILA

| Aspek | Isi |
|---|---|
| Tujuan | Generator otomatis pada :15 dengan catch-up, aturan kuota sesuai blueprint, reschedule tanpa ACC awal, dan PASILA dengan gate |
| Lingkup | C3, C5, C7, C10, C13, C15, G1, G2, G3, J2, J3 |
| Dependensi | D-01, D-02, D-03, D-04. Mapping Section → POSKO memadai untuk POSKO yang akan aktif. APKUK apply (persetujuan terpisah) bila kandidat mutakhir dibutuhkan. |
| File / modul | `routes/console.php`, `ApkukShiftQuota`, `ApkukShiftGenerator`, `ApkukGeneratorGuard`, `WorkOrderExecutionService` (reschedule), `WorkOrderReviewService` (approveReschedule menjadi tinjauan), `PasilaShiftOpener`, `PasilaFindingService`, halaman Kuota Shift dan PASILA |
| Skema | Kemungkinan: catatan run generator per shift dan POSKO (status SUKSES, GAGAL, atau TANPA_KANDIDAT) untuk gate PASILA; penanda `outside_quota` pada WO manual. **Migrasi aditif saja.** |
| API / mobile | `reschedules`: arti status berubah (**berisiko breaking**). `pasila`: ketersediaan dan alasan. Koordinasi dengan Radit wajib. |
| Kriteria penerimaan | (a) Generator berjalan pada 00:15, 08:15, dan 16:15. Saat dijalankan ulang di tengah shift, hanya slot kosong yang diisi. Run bersamaan tidak menghasilkan WO ganda. (b) Dua reschedule di shift tujuan membuat WO baru paling banyak 4. (c) WO manual ke-7 diterima dan ditandai di luar kuota. (d) P0 tidak mengubah hitungan kuota. (e) PASILA tidak tersedia selama masih ada WO DITUGASKAN atau DIKERJAKAN tanpa pengajuan reschedule. PASILA tersedia setelah semua WO selesai atau diajukan reschedule, atau setelah run generator SUKSES tanpa WO. PASILA **tidak** tersedia bila run GAGAL atau tidak ada run. (f) Shift C lintas tengah malam teruji. (g) Guard non-lokal tidak lagi mensyaratkan ML. Ranking baseline dipakai dan tercatat. |
| Tes regresi | Kuota, generator (idempoten, catch-up, lock), reschedule, opener PASILA, mobile feed |
| Risiko | Ras antara generator dan reschedule. Perubahan arti status di mobile. Generator berjalan di data riil. **Aktivasi flag di server produksi adalah langkah terpisah dengan persetujuan Rafi.** |
| Rollback | Matikan flag generator dan opener. Migrasi aditif dapat di-rollback. WO yang sudah terbit dibatalkan dengan alasan, bukan dihapus. |

## WP-03 — P0 lapangan dan limpahan independen

| Aspek | Isi |
|---|---|
| Tujuan | P0 dibuat di lapangan tanpa ACC awal dan diverifikasi TL. P0 yang tidak tuntas menjadi temuan. Temuan independen tidak menutup WO asal. |
| Lingkup | H1, H3–H7, I2–I4, E4 |
| Dependensi | D-09, D-10. WP-02 (gate PASILA) sebaiknya selesai lebih dulu. |
| File / modul | `P0Service`, `P0Item`, `P0Controller` (mobile dan admin), `WorkOrderExecutionService` (eskalasi), `WorkOrderReviewService::approveEscalation`, `ApprovedFindingWorkOrderService`, `SubmissionReconciliation`, halaman P0 |
| Skema | Tautan P0 ke sesi **atau** ke WO asal (nullable). Status P0 lapangan. Relasi P0 → temuan. Jenis eskalasi (UTAMA atau INDEPENDEN). Semuanya aditif. Data P0 lama tetap dibaca dengan tahap lamanya. |
| API / mobile | Baru: `POST p0`, laporan P0, P0 → temuan (dengan `client_request_id`). Tahap ACC awal dan pengganti dihapus untuk P0 baru (**breaking** pada layar P0). |
| Kriteria penerimaan | (a) Petugas POSKO membuat P0 dari sesi PASILA maupun dari WO harian tanpa ACC. (b) Penolakan hasil P0 tidak memunculkan tahap “menunggu P0 pengganti”. (c) P0 yang ditandai tidak tuntas menghasilkan temuan dengan riwayat tindakan. Temuan itu divalidasi TL ke POSKO, ROW, atau HARSUS. (d) ACC eskalasi INDEPENDEN membuat WO tindak lanjut dan WO asal tetap di status sebelumnya. ACC eskalasi UTAMA tetap memakai `SELESAI_DITERUSKAN` (bila D-10 setuju). (e) HARSUS tidak bisa membuat P0. (f) Kiriman ulang dengan `client_request_id` yang sama tidak menggandakan data. |
| Tes regresi | P0, eskalasi, rekonsiliasi, hak akses antarperan |
| Risiko | Migrasi tahap P0 lama. Kompatibilitas mobile lama. |
| Rollback | Fitur di balik flag (`p0.field_creation`). Kolom aditif. |

## WP-04 — Pengelolaan WO oleh TL Teknik: ganti target, koreksi, reopen

| Aspek | Isi |
|---|---|
| Tujuan | K1–K3 dan W6–W7 secara aman, tanpa kuota tersembunyi dan tanpa hitung ganda |
| Lingkup | K1, K2, K3, K5, U7. Tab Tindakan Admin di detail WO. |
| Dependensi | D-02, D-12. WP-02 (aturan kuota). |
| File / modul | `WorkOrderEditor` (tetap untuk jadwal), servis baru untuk penggantian target, koreksi laporan, dan reopen. `WorkOrderStatus` (transisi reopen terbatas, hanya untuk Admin). `LocationTargetResolver`. View detail WO. |
| Skema | Histori target (snapshot target lama), revisi laporan (append-only, laporan dan foto lama tetap), event reopen. Semuanya aditif. |
| API / mobile | `work-orders/{id}`: field target terbaru dan riwayat reopen (aditif). Laporan offline untuk WO yang sudah diganti targetnya atau sudah reopen ditolak dengan kode yang jelas, atau ditautkan ke revisi. Aturannya ditentukan saat desain. |
| Kriteria penerimaan | (a) Ganti target hanya bisa untuk status DITUGASKAN. Target lama tersimpan di riwayat, WO pindah ke urutan terakhir, dan hitungan kuota tidak berubah. (b) Ganti target ke aset yang sedang menjadi target WO aktif lain ditolak. (c) Koreksi laporan wajib alasan. Versi lama tetap terlihat di tab Riwayat. (d) Reopen dengan tanggal hari ini langsung terbit, dan dengan tanggal mendatang terjadwal. Realisasi tidak dihitung dua kali di analitik. (e) Audit trail append-only. |
| Tes regresi | Editor, status, analitik realisasi, mobile `by-client-request-id` |
| Risiko | Statistik historis berubah. Konflik dengan laporan offline yang terlambat. |
| Rollback | Fitur di balik flag. Data revisi tidak menimpa data asli. |

## WP-05 — INSPEKSI → kolam kandidat, generator ROW, pembaruan vegetasi *(pasca GO LIVE)*

| Aspek | Isi |
|---|---|
| Tujuan | Temuan yang di-ACC masuk ke generator APKUK dan ROW. ROW dan INSPEKSI memperbarui vegetasi dengan histori. |
| Lingkup | F3–F6, D1–D3, D5, D6, D8 |
| Dependensi | **D-06 (PLN)**, D-05, D-08. Semantik vegetasi. Gate kualitas data vegetasi. |
| File / modul | `ApkukCandidateService`, `InspectionFullCandidatePool`, `RowDailyGeneratorPilot` (dipromosikan dari pilot), `RowPlanController`, form inspeksi, laporan WO ROW |
| Skema | Tabel pengukuran vegetasi temporal. Field tindak lanjut di temuan. |
| API / mobile | Field vegetasi di laporan ROW dan inspeksi (aditif) |
| Kriteria penerimaan | Temuan APKUK yang di-ACC muncul di kandidat shift berikutnya tanpa terbit langsung. Generator ROW pukul 08:15 menerbitkan paling banyak 10 WO per tim, idempoten. Pembaruan vegetasi menambah baris histori dan tidak menimpa. |
| Risiko | Memakai semantik yang belum dikonfirmasi PLN. **Dilarang sebelum D-06 dijawab.** |
| Rollback | Flag generator ROW |

## WP-06 — Laporan Gangguan

| Aspek | Isi |
|---|---|
| Tujuan | Modul gangguan aktual oleh POSKO sebagai sumber histori baru |
| Lingkup | M1–M4 |
| Dependensi | D-11 |
| Skema | Tabel laporan gangguan baru, **terpisah** dari `gangguans` (hasil SPS) selama masa transisi, dengan aturan deduplikasi dan status validasi |
| API / mobile | Baru: `gangguan-reports` dengan `client_request_id`. Akses tidak tergantung WO atau PASILA. |
| Kriteria penerimaan | Penyebab dan lokasi boleh kosong. Durasi dihitung dari waktu padam sampai normal. Kiriman ganda tidak tercatat dua kali. TL dapat memvalidasi dan mengoreksi dengan riwayat. Special Case memisahkan hambatan kerja dari gangguan. |
| Risiko | Data ganda dengan SPS selama masa transisi |
| Rollback | Flag modul. Tabel terpisah. |

## WP-07 — Kemandirian data dan cutover SPS

| Aspek | Isi |
|---|---|
| Tujuan | CRUD master aset dan rencana cutover AppSheet/SPS |
| Lingkup | N1, N3–N5 |
| Dependensi | WP-05, WP-06. Keputusan kepemilikan per field (SPS vs lokal). Backup dan restore teruji. |
| Skema | Field asal data dan penanda kunci edit lokal. Audit perubahan master. |
| Kriteria penerimaan | Edit lokal tidak tertimpa sync. Cutover hanya terjadi setelah dry-run, PIT capture, snapshot, dan persetujuan. Data historis tidak dihapus. |
| Rollback | Sync tetap tersedia sampai cutover disahkan |

## WP-08 — Penyederhanaan UI dan ekspor Excel/PDF

| Aspek | Isi |
|---|---|
| Lingkup | U8, U9, istilah, format tanggal Indonesia/WIB, P2 |
| Dependensi | Pemilihan pustaka (perlu persetujuan karena menambah dependensi) |
| Kriteria penerimaan | Ekspor menghormati filter dan batas akses, memuat periode dan sumber, dan arti kolom terdokumentasi |

## WP-09 — Intelijen: log override dan efektivitas *(pasca GO LIVE)*

| Aspek | Isi |
|---|---|
| Lingkup | O1–O4 |
| Dependensi | Gate ML. Desain evaluasi. |
| Kriteria penerimaan | Override TL tersimpan bersama rekomendasi asli. Tidak ada klaim kausal. ML tetap di balik gate. |

## WP-10 — Kesiapan GO LIVE (berjalan paralel, ditutup sebelum 28/12)

Lingkup:

1. Uji restore terkendali, setelah versi `pg_dump` disamakan.
2. Keputusan atas 3 WO uji dan 6 sesi PASILA historis.
3. APKUK apply terkendali, **dengan persetujuan terpisah**.
4. Gladi operasional bersama mobile.
5. Bukti Mobile Reliability V2 dari Radit.
6. Checklist aktivasi flag.

---

## Gate penerimaan GO LIVE

| Gate | Syarat | Pemilik |
|---|---|---|
| G1 | WP-01 selesai. Hotfix sudah di-commit. R-01 tertutup. | Rafi + Claude |
| G2 | WP-02 dan WP-03 lulus kriteria penerimaan dan full regression. Kontrak mobile disepakati. | Rafi + Radit |
| G3 | WP-04 lulus | Rafi |
| G4 | WP-10: restore teruji, data APKUK mutakhir, gladi lulus, build mobile final | Rafi + Radit |
| G5 | Keputusan aktivasi flag produksi (generator, opener) | Rafi |

Bila salah satu gate tidak lulus, GO LIVE **ditunda** atau dijalankan dengan lingkup yang dikurangi secara eksplisit. Tanggal 28/12 tidak boleh menjadi alasan untuk melewati gate.

## Koordinasi mobile

1. Perubahan breaking dikumpulkan dalam satu rilis kontrak:
   - arti status reschedule (WP-02)
   - ketersediaan PASILA (WP-02)
   - tahap P0 (WP-03)
2. Endpoint baru wajib memakai `client_request_id` dan masuk ke `SubmissionReconciliation`.
3. Backend mendukung klien lama selama masa transisi.
   - Field baru bersifat aditif.
   - Status lama tetap dibaca.

## Urutan yang direkomendasikan

WP-01 → (D-01 sampai D-04 dijawab) → WP-02 → WP-03 → WP-04, dengan WP-10 berjalan paralel.

Setelah GO LIVE: WP-06 → WP-05 (setelah D-06) → WP-07 → WP-08 → WP-09.

## WP-02 final checkpoint (14 Desember 2026)

WP-02 telah diimplementasikan pada `main` dan migration ledger telah diterapkan secara terkontrol pada `ulp_sribhawono_dev`. D-01, D-02, D-03, D-04, dan D-10 dipakai sebagai keputusan pengembangan pada branch ini: reschedule baru efektif langsung, ledger kuota bersifat append-only, WO manual berada di luar kuota, cutoff generator adalah dua jam sebelum akhir shift, dan `SELESAI_DITERUSKAN` dipertahankan untuk limpahan utama.

Post-check: migration tidak memiliki pending lain, ledger kosong, dan checksum/jumlah tabel bisnis tidak berubah. Smoke/render contract terisolasi lulus 103/103 test dengan 1.381 assertion. Smoke render langsung pada PostgreSQL kemudian dijalankan in-process pada 14 Desember 2026, tanpa port baru, dengan transaksi `READ ONLY` dan tanpa membuat token. Hasilnya: 9 halaman Admin HTTP 200 tanpa SQL error; API mobile dashboard, work-feed, dan PASILA sesuai kontrak; snapshot data tidak berubah. Rincian ada di `docs/WP02_POSKO_OPERATIONAL_CYCLE.md`. Tidak ada klaim concurrency PostgreSQL penuh.

Implementasi dan migration development tidak berarti paket siap produksi. Aktivasi flag, scheduler, snapshot/restore test, keputusan data historis, smoke test environment target, dan joint test Android tetap menjadi prasyarat GO LIVE. Handover: `docs/WP02_POSKO_OPERATIONAL_CYCLE.md` dan `docs/MOBILE_HANDOVER_WP02.md`.

## WP-03 checkpoint lokal (14 Desember 2026)

WP-03 diimplementasikan pada `main` (lokal, belum di-push). Cakupannya:

- P0 lapangan POSKO dari WO harian atau PASILA tanpa ACC awal, di luar kuota;
- verifikasi TL Teknik dengan BEFORE/AFTER;
- penolakan tanpa pengganti wajib;
- konversi P0 tidak tuntas menjadi temuan yang atomik dan idempoten;
- validasi temuan ke POSKO, ROW, atau HARSUS;
- limpahan UTAMA/INDEPENDEN;
- rekonsiliasi `client_request_id`;
- pembaruan Web Admin.

Flag `P0_FIELD_WORKFLOW_ENABLED` mati secara bawaan. Kriteria penerimaan (a)–(f) di atas diuji pada SQLite terisolasi. Konkurensi PostgreSQL penuh belum diuji.

Migration `2026_12_14_000001` diterapkan ke `ulp_sribhawono_dev` pada 14 Desember 2026 (batch 13) atas persetujuan Rafi khusus DB dev lokal. Smoke render read-only sebelum migrasi (mode legacy) dan sesudah migrasi (skema siap, flag mati) menghasilkan HTTP 200 tanpa SQL error. Snapshot data bisnis identik; satu-satunya tambahan adalah tabel `field_findings` kosong. Belum diterapkan pada DB bersama.

Prasyarat aktivasi: persetujuan migrasi, backup, joint test Android, dan aktivasi flag. Handover: `docs/WP03_FIELD_P0_AND_ESCALATION.md` dan `docs/MOBILE_HANDOVER_WP03.md`.

## WP-04 checkpoint lokal (14 Desember 2026)

WP-04 diimplementasikan pada `main` (lokal, belum di-push). Cakupannya:

- ganti target sebelum WO dimulai. Berlaku untuk status `DITUGASKAN` atau `DIJADWALKAN_ULANG` selama `started_at` kosong. Identitas WO tetap, snapshot target lama tersimpan, WO pindah ke urutan terakhir, dan kuota rutin tidak bertambah;
- koreksi laporan append-only. Versi lama dan foto tetap ada;
- buka kembali WO `SELESAI` dengan jadwal pilihan Admin, di luar kuota generator. Realisasi lintas siklus dijumlahkan tepat sekali per kiriman;
- perlindungan kiriman offline lewat `target_revision`/`work_cycle` (`409 WO_TARGET_CHANGED`/`WO_CYCLE_CHANGED`);
- tab "Kelola WO" di detail WO Web Admin.

- WO yang pernah diganti targetnya hanya menerima kiriman yang menyebut `target_revision` (`409 WO_TARGET_REVISION_REQUIRED`). Aturan ini menutup celah build Android lama yang mengantrekan `start` atau laporan offline untuk tiang lama.

`SELESAI_DITERUSKAN`, `DIBATALKAN`, dan WO P0 tidak dapat dibuka kembali. Batasan ini, makna `installed_quantity` per kunjungan, dan koreksi tanpa foto tambahan adalah default development, bukan pengesahan PLN.

Migration `2026_12_15_000001` diterapkan ke `ulp_sribhawono_dev` pada 14 Desember 2026 (batch 14) atas persetujuan Rafi khusus DB dev lokal.

- SQL pretend seluruhnya aditif, dan `up/down/up` lulus pada SQLite `:memory:`.
- Snapshot data bisnis identik secara semantik. Empat WO legacy bernilai revisi 1 dan siklus 1.
- Smoke read-only: 14 halaman Admin HTTP 200 dan tab "Kelola WO" tampil. Field `target_revision`/`work_cycle` ada di `work-feed`.
- Belum diterapkan ke DB bersama. WP-04 tidak memiliki flag, sehingga ganti target perlu build Android yang mengirim revisi sebelum dipakai untuk tim lapangan.

Handover: `docs/WP04_WORK_ORDER_MANAGEMENT.md`, `docs/MOBILE_HANDOVER_WP04.md`, dan `docs/MOBILE_HANDOVER_CONSOLIDATED_WP02_WP04.md`.

## WP-05 checkpoint lokal (14 Desember 2026)

WP-05 diimplementasikan pada `main` (lokal, belum di-push), meskipun roadmap awal menempatkannya pasca GO LIVE. Bagian yang bergantung pada D-06 (semantik vegetasi) **tidak** diimplementasikan: tidak ada klasifikasi otomatis dan tidak ada penilaian risiko.

Yang dibangun:

- validasi temuan dengan **minta koreksi**;
- kolam kandidat internal dengan status turunan;
- temuan POSKO ber-ACC masuk generator APKUK tanpa SPS, tanpa duplikasi tiang;
- generator ROW harian 08:15 dengan kuota 10 WO SYSTEM per tim, idempoten, dan audit run. Flag `ROW_GENERATOR_ENABLED` mati, scheduler tidak terdaftar;
- observasi vegetasi append-only per ID POHON dengan satuan eksplisit;
- halaman Admin dan field API aditif.

Migration `2026_12_16_000001` **diterapkan di DB dev lokal** (batch 15, atas persetujuan Rafi); DB bersama belum.

- Pretend aditif (19 statement), dan `up/down/up` SQLite lulus.
- Pretend pertama menemukan FK ke tabel sendiri yang dibuat sebelum PK; sudah diperbaiki.
- Smoke read-only tanpa skema (15 halaman) dan dengan skema (17 halaman Admin + API mobile per peran): HTTP sesuai, snapshot data bisnis identik; tabel baru kosong.

Finalisasi WP-05: field vegetasi tanpa skema → 503 `VEGETATION_SCHEMA_UNAVAILABLE` (tidak dibuang), kontrak `vegetation_contract=1` + flag fase 2 `ROW_REPORT_VEGETATION_REQUIRED`, `validation_state` observasi, dan `SELESAI_DITERUSKAN` tidak lagi dihitung sebagai penyelesaian fisik.

Prasyarat aktivasi:

- migrasi di DB bersama;
- rencana ROW diisi Admin;
- joint test Android;
- aktivasi flag;
- keputusan aturan limpahan ROW.

Handover: `docs/WP05_INSPECTION_AND_ROW.md` dan `docs/MOBILE_HANDOVER_WP05.md`.

## WP-06 checkpoint lokal (14 Desember 2026)

Laporan gangguan internal POSKO tanpa SPS/AppSheet, di tabel terpisah (`incident_reports` + riwayat + foto) dengan pembaca gabungan tanpa hitung ganda. `gangguans` (534 riwayat SPS), sinkronisasi, analitik lama, dan dataset ML tidak diubah.

- Validasi TL (setujui / minta koreksi / tolak) terpisah dari status pemulihan; riwayat append-only + audit; tidak ada WO otomatis.
- Idempotensi `client_request_id` (laporan, pemulihan, koreksi) dan rekonsiliasi read-only.
- Web Admin **Laporan Gangguan**: ringkasan, tab, filter, detail, duplikat, foto, riwayat, koreksi, tindak lanjut, sebaran koordinat, ekspor CSV.
- Migration `2026_12_17_000001` **diterapkan di DB dev lokal** (batch 16, 14 Desember 2026, izin Rafi; pretend 30 statement aditif; SQLite up/down/up lulus). Flag `INCIDENT_REPORTING_ENABLED` tetap mati.

Handover: `docs/WP06_INCIDENT_REPORTING.md` dan `docs/MOBILE_HANDOVER_WP06.md`.

## WP-07 checkpoint lokal (14 Desember 2026)

Pengelolaan data mandiri: SPS/AppSheet menjadi sumber historis/transisi. Tidak ada data legacy yang dihapus, sinkronisasi tidak dijalankan, alias usulan tidak diterapkan.

- Web Admin **Data Internal**: POSKO, penyulang (+ relasi POSKO), identitas pohon, keputusan alias Section (pratinjau dampak, setujui/tolak/cabut, riwayat append-only), relasi aset (padanan persis), kualitas data dengan scheduler SPS mati, ekspor CSV (WO+realisasi, temuan, gangguan, aset, vegetasi, riwayat per tim).
- Identitas stabil, cegah duplikat, nonaktif bila ada riwayat, audit seluruh perubahan. Sinkronisasi topologi tidak menimpa baris `managed_internally`.
- Tiang/gardu/keypoint/aset jaringan, entri kondisi vegetasi oleh TL, dan Excel/PDF masih **pending**.
- Migration `2026_12_18_000001` **diterapkan di DB dev lokal** (batch 17, 14 Desember 2026, izin Rafi; pretend 12 statement aditif; SQLite up/down/up lulus). API mobile tidak berubah.

Handover: `docs/WP07_INDEPENDENT_DATA_MANAGEMENT.md`.

## Penutupan gap WP-06/WP-07 (14 Desember 2026)

- Registri **aset jaringan internal** (tiang/gardu/keypoint) dengan provenance SPS_REF/INTERNAL; dapat dipakai WO HARSUS.
- **Kebutuhan APKUK internal** tanpa SPS, terintegrasi dengan pool kandidat, generator (pratinjau) dan WO manual, tanpa hitung ganda dengan temuan INSPEKSI maupun APKUK lama.
- Dedup validasi gangguan internal; analitik gabungan per bulan, penyulang dan penyebab; layer gangguan internal di Peta Jaringan.
- Ekspor Excel (.xlsx, tanpa dependensi baru) dan Cetak/PDF browser.
- Migration `2026_12_19_000001` **diterapkan** di DB dev lokal pada 15 Desember 2026 (batch 18, izin Rafi). Tabel baru kosong, data lama tidak berubah secara semantik, tidak ada migration pending.

Rincian: `docs/WP07_INDEPENDENT_DATA_MANAGEMENT.md` §9, `docs/WP06_INCIDENT_REPORTING.md` §12.

## WP-08 checkpoint lokal (14 Desember 2026) — Intelligence Engine

Catatan penomoran: isi WP-08 pada checkpoint ini adalah Intelligence Engine (brief Rafi 14 Desember). Penyederhanaan UI tidak dikerjakan; ekspor Excel/PDF ditutup di gap WP-07.

- Web Admin **Intelligence Engine** (`/admin/intelligence`, Monitoring) berisi:
  - risiko relatif per penyulang (frekuensi, indeks relatif, rata-rata per 30 hari, uji mundur berbasis waktu);
  - histori gangguan gabungan;
  - pratinjau prioritas POSKO/INSPEKSI/ROW (HARSUS manual);
  - evaluasi pemeliharaan deskriptif;
  - kesiapan dan kualitas data;
  - penjelasan metode.
- Status PRATINJAU dan belum operasional. Tidak ada probabilitas, WO, training ML, atau perubahan ranking generator. `MlValidationGate` tidak diubah.
- Kondisi data nyata: evaluasi pemeliharaan **DATA_TIDAK_MEMADAI** (0 WO selesai fisik), 90 gangguan tanpa penyebab, 0 snapshot PIT.
- Tanpa migration baru.

Handover: `docs/WP08_INTELLIGENCE_ENGINE.md`.

## WP-09 checkpoint lokal (15 Desember 2026) — Web Admin & workflow siap UAT

Urutan sisa roadmap: **WP-08 (selesai, pratinjau) → WP-09 (selesai lokal, siap UAT) → WP-10 kesiapan produksi setelah UAT disetujui.** Target 20 Desember 2026 adalah workflow lengkap dan siap UAT, bukan go-live.

- **Gap WP-07/WP-08 ditutup:**
  - realisasi kebutuhan APKUK internal (terpasang/sisa, batal, limpah);
  - pohon internal TL sebagai target ROW dengan kunci `POHON:<id>` yang sama dengan SPS;
  - observasi kondisi vegetasi oleh TL;
  - relasi aset internal ke WO HARSUS;
  - gerbang ML dan IE tidak lagi menghitung `SELESAI_DITERUSKAN` serta WO uji sebagai selesai fisik;
  - uji mundur IE ditandai retrospektif;
  - retry koreksi gangguan dengan isi berbeda ditolak.
- **Web Admin:**
  - navigasi enam grup dengan menu aktif di subhalaman;
  - dashboard punya antrean TL;
  - WO `UJI INTEGRASI` dipisah dari KPI dan analitik;
  - Review menautkan antrean lain tanpa mekanisme persetujuan kedua;
  - peta: `maps/data` di-stream (puncak memori ±214 MB → ±66 MB, ±5 s → ±2 s, isi identik) dan layer aset internal opsional.
- Tanpa migration baru dan tanpa aktivasi flag.
- Rincian: `docs/UAT_WORKFLOW_ACCEPTANCE_MATRIX.md`, `docs/UAT_LOCAL_ACTIVATION_RUNBOOK.md`.
