# WORKFLOW GAP AUDIT — PLN ULP Sribhawono

| Atribut | Nilai |
|---|---|
| Tanggal audit | 11–12 Desember 2026 |
| Metode | Read-only. Kode, rute, dan Blade dibaca langsung. Halaman Admin dirender lewat GET di dalam transaksi DB `READ ONLY`. Snapshot hitungan dan md5 seluruh tabel diambil sebelum dan sesudah audit. |
| Acuan | `docs/FINAL_OPERATIONAL_BLUEPRINT.md` |
| Tidak dilakukan pada audit baseline | sync, apply, migrasi, backup/restore, scheduler/generator, perubahan source backend atau Flutter |
| Pembaruan WP-01 | Implementasi lokal setelah audit: checkpoint `b8093aa`; tidak ada sync/apply/migrasi/data bisnis |

Klasifikasi yang dipakai:

| Kode | Arti |
|---|---|
| **IV** | IMPLEMENTED_VERIFIED: kode sudah memenuhi blueprint, dengan bukti di file atau metode |
| **IP** | IMPLEMENTED_PARTIAL |
| **CL** | CONFLICTING_LEGACY: kode mengikuti aturan lama yang bertentangan dengan blueprint |
| **MS** | MISSING |
| **BD** | BLOCKED_DATA |
| **NBD** | NEEDS_BUSINESS_DECISION |
| **NV** | NOT_VERIFIED |

Jumlah tes yang lulus **tidak** dihitung sebagai bukti kepatuhan terhadap blueprint.

---

## 1. Baseline aktual

### 1.1 Repo

| Item | Temuan |
|---|---|
| Branch / HEAD | `main`, HEAD = `b8093aa`; `origin/main` tetap `1f5b9d6` (`feat(ops): add controlled SPS synchronization and validation safeguards`) |
| Checkpoint hotfix | Guard gangguan Phase 01 sudah ter-commit pada `b8093aa`; perubahan WP-01 berikutnya masih lokal sampai review |
| Perubahan lokal yang tidak terkait (dibiarkan apa adanya) | hunk “Peta Jaringan” di `resources/views/layouts/admin.blade.php`, `mobile/android/gradle.properties`, `backend/.codex-php.ini`, `backend/count())`, `docs/DECISION_PACK_GO_LIVE_SPRINT02.md`, `docs/ML_P4_AUDIT_AND_DATASET_SPEC.md` |
| Stash | 4 stash lama, tidak disentuh |
| Mobile (Radit) | Commit mobile terakhir di repo: `356f09d` (1 Des). **Tidak ada bukti lokal bahwa Mobile Reliability V2 sudah ada.** |
| Migrasi | Tidak ada yang pending |
| Rute | 123 rute (`route:list`) |

### 1.2 Konfigurasi dan scheduler (`routes/console.php`, `config/*.php`)

| Item | Nilai |
|---|---|
| `APKUK_GENERATOR_ENABLED` | `false` (default) |
| `PASILA_OPENER_ENABLED` | `false` |
| `PASILA_MANUAL_OPENER_ENABLED` | aktif di `.env` lokal, sehingga mode manual berlaku |
| Flag ML (3 flag) | `false` |
| Sinkronisasi SPS terjadwal | Pola waktunya tetap, tetapi pendaftaran kini default **nonaktif** melalui `SPS_SYNC_ENABLED=false`. Bila diaktifkan, ketiga command memakai `--scheduled`, yang melakukan dry-run lalu apply dengan fingerprint preview. `schedule:list` pada default lokal tidak menampilkan task SPS. **R-01 tertutup di WP-01**, aktivasi lingkungan tetap memerlukan keputusan terpisah. |
| Generator APKUK | `5 0,8,16 * * *` dengan `--current --generate --trigger=SCHEDULER`, hanya bila flag aktif |
| Opener PASILA | menit 0/15/30/45, hanya bila flag aktif |

### 1.3 Data (`ulp_sribhawono_dev`, dibaca lewat READ ONLY)

- **WO**: 3 WO uji integrasi berstatus `DITUGASKAN`, yaitu WO-ROW-, WO-HARSUS-, dan WO-APKUK-20261210-0001. Ada juga 1 WO APKUK lama berstatus `DIBATALKAN`.
- **PASILA**: 6 sesi historis, perubahan terakhir 7 Nov 2026.
- **Perbandingan snapshot**: snapshot awal audit dibandingkan dengan postcheck Phase 01. Satu-satunya selisih adalah `sessions` (sesi login web), turun dari 6 menjadi 3. Itu bukan data bisnis dan bukan akibat audit ini.

---

## 2. Matriks kebutuhan

Kolom **Bukti** menyebut file, kelas, atau metode. Path relatif terhadap `backend/` kecuali disebut lain.

### A. Identitas dan cakupan

| ID | Kebutuhan | Kls | Bukti / catatan |
|---|---|---|---|
| A1 | Web hanya untuk Admin (TL Teknik) | IV | `routes/web.php:49-51`: prefix `admin` dengan middleware `['auth','admin']` |
| A2 | Empat peran lapangan dengan data terpisah per tim | IV | `routes/api.php:23`: `auth:sanctum, field`. `Services/Work/FieldWorkScope::forTeam` memfilter `team_type = role`. |
| A3 | Tidak ada pelacakan GPS petugas | NV | Tidak ditemukan endpoint pelacakan di daftar rute, tetapi perilaku Flutter tidak diaudit |

### B. Dashboard

| ID | Kebutuhan | Kls | Bukti |
|---|---|---|---|
| B1 | Pekerjaan hari ini, belum selesai, dan perlu keputusan berada di atas | CL | Render `admin/dashboard`, urutan h2: “Situasi operasional”, **Inventaris Jaringan**, **Infrastruktur JTM**, lalu “Monitoring Harian”, … , “Pekerjaan Aktif”, “Terlambat”, “Perlu Verifikasi” |

### C. Generator POSKO

| ID | Kebutuhan | Kls | Bukti / catatan |
|---|---|---|---|
| C1 | Penerbitan otomatis tanpa ACC awal | IP | `Services/Apkuk/Generation/ApkukShiftGenerator` sudah ada dan tidak meminta ACC, tetapi flag nonaktif dan guard memblokir (lihat C15) |
| C2 | Identitas shift lintas tengah malam | IV | `ShiftService`: hari operasional 08:00–08:00, interval `[start, end)`, Asia/Jakarta |
| C3 | Generator berjalan pada :15 | CL | `routes/console.php`: cron `5 0,8,16 * * *` |
| C4 | Maksimal 6 per POSKO per shift | IV | `ApkukShiftQuota::TARGET_PER_SHIFT = 6`. `newCount()` = `min(6 − carry − existing, kandidat)` |
| C5 | Reschedule mengurangi slot | CL | `ApkukShiftQuota::scheduled()` hanya membaca reschedule `STATUS_DISETUJUI`. Pengajuan yang belum diputuskan tidak dihitung, dan WO baru pindah shift setelah `approveReschedule`. |
| C6 | WO reschedule berprioritas tertinggi | NV | Carry-over dihitung dalam kuota. Urutan tampil di mobile atau web untuk WO reschedule tidak diverifikasi. |
| C7 | WO manual boleh melebihi 6 | CL | `ApkukShiftQuota` (bagian lock dan penolakan): penempatan manual atau pemindahan Admin ditolak bila `carry + other ≥ 6` dengan pesan “Tidak ada override” |
| C8 | P0 di luar kuota | IV | Kuota memakai `WorkOrder::scopeApkuk` (`team_type = POSKO` dan `work_type = PEMASANGAN_APKUK`). WO P0 memakai work type lain. `P0Service::TARGET_PER_SHIFT` deprecated (0). |
| C9 | Tidak memaksa 6 | IV | `ApkukShiftQuota::newCount()` mengambil minimum terhadap kandidat |
| C10 | Catch-up selama shift berjalan | IP | Generator menolak shift yang sudah berakhir, tetapi bisa berjalan selama shift aktif. Namun cron hanya sekali di :05, dan alokasi **dibekukan sekali per shift** sehingga kekurangan tidak diisi ulang. |
| C11 | Idempoten dan tidak ganda (retry, restart, bersamaan) | IV | Alokasi unik per shift + POSKO. Kunci advisory, dengan `55P03` ditangani di `ApkukShiftQuota`. |
| C12 | Petugas boleh mengerjakan beberapa WO sekaligus | NV | `WorkOrderExecutionService` membuat aksi mulai idempoten per WO. Tidak terlihat larangan memulai WO lain, tetapi belum diuji. |
| C13 | Cegah konflik lokasi atau aset dengan WO aktif | NV | Tidak ditemukan pemeriksaan lintas tim di generator. Perlu diverifikasi. |
| C14 | Penghitungan kuota untuk batal, limpahan, reopen, dan ganti target | NBD | Saat ini semua WO APKUK selain `DIBATALKAN` dihitung, termasuk yang sudah selesai. Keputusan D-02. |
| C15 | Generator boleh berjalan tanpa ML terlatih | CL | `ApkukGeneratorGuard` memblokir lingkungan non-lokal sampai “model ML terlatih dan tervalidasi” |

### D. ROW

| ID | Kebutuhan | Kls | Bukti / catatan |
|---|---|---|---|
| D1 | Generator otomatis pukul 08:15 | MS | `RowDailyGeneratorPilot` ditandai “pilot terisolasi, tanpa route/CLI/scheduler”. `RowDailyPreviewPlanner` hanya preview. |
| D2 | Maksimal 10 WO SYSTEM per tim per hari | IP | `RowDailyGeneratorPilot::DAILY_TARGET_PER_TEAM = 10`, tetapi hanya di pilot |
| D3 | WO manual ROW terpisah dari kuota | IP | `TeamWorkOrderCreator::createManual` untuk ROW wajib `vegetation_id`. Belum ada kuota sistem untuk dibandingkan. |
| D4 | Jenis pekerjaan RABAS, PANGKAS, TEBANG | IV | `WorkOrder::ROW_WORK_TYPES`, `WORK_TYPES_BY_TEAM` |
| D5 | Kandidat dari temuan valid dan vegetasi | IP | `RowPlanController@store` mengklasifikasi per temuan **secara manual oleh Admin**. Form INSPEKSI tidak menyimpan subjenis kerja atau tim penerima. |
| D6 | Hasil ROW memperbarui vegetasi dengan histori | MS | Laporan WO tidak punya field jarak atau kondisi vegetasi. Data vegetasi hanya ada di `vegetasi_source_rows` (staging SPS). |
| D7 | Semantik jarak, batas aman, pertumbuhan, DT-8 | BD | Belum terkonfirmasi PLN. Referensi vegetasi tidak diubah. |
| D8 | Sistem merekomendasikan jenis pekerjaan dan tim | NBD | Keputusan D-05 |

### E. HARSUS

| ID | Kebutuhan | Kls | Bukti |
|---|---|---|---|
| E1 | Tanpa generator; WO dari penugasan manual atau temuan dan limpahan yang di-ACC | IV | `TeamWorkOrderCreator::createManual`, `ApprovedFindingWorkOrderService`. Tidak ada jadwal generator HARSUS. |
| E2 | HARSUS tidak mengerjakan P0 | IV | P0 terikat sesi PASILA milik POSKO (`P0Service`). `WORK_TYPES_BY_TEAM[HARSUS] = [PEKERJAAN_KHUSUS]`. |
| E3 | Jenis aset target | NBD | `TeamWorkOrderCreator.php:48-50`: HARSUS manual **wajib keypoint**. Perluasan menunggu D-07. |
| E4 | Rantai temuan → WO asal → WO tindak lanjut | IP | `InspectionFinding.follow_up_work_order_id` dan relasi eskalasi sudah ada, tetapi ACC limpahan menutup WO asal (lihat I2) |

### F. INSPEKSI

| ID | Kebutuhan | Kls | Bukti / catatan |
|---|---|---|---|
| F1 | Rekomendasi area oleh mesin intelijen | IP | Ada shadow scoring riset dan rekomendasi rute. Mesin belum tervalidasi untuk operasi. |
| F2 | Hanya titik bermasalah, divalidasi TL | IV | Field `validation_*` di `InspectionFinding`. Aksi ACC dan tolak ada di Review & Validasi. |
| F3 | Temuan APKUK yang di-ACC masuk kolam generator | IP | `FullApkukFindingSource` dan `InspectionFullCandidatePool` hanya untuk pilot baca-saja. **`ApkukCandidateService` yang dipakai generator hanya membaca tabel `apkuks`.** |
| F4 | ACC rutin tidak langsung menerbitkan WO; temuan mendesak menjadi WO manual | IP | `ApprovedFindingWorkOrderService` (manual) untuk HARSUS dan ROW. Jalur antrean ke generator APKUK belum ada (lihat F3). |
| F5 | INSPEKSI memperbarui vegetasi | MS | Tidak ada field atau endpoint pembaruan vegetasi |
| F6 | Kunjungan tanpa temuan | NBD | Usulan teknis. Keputusan D-08. |

### G. PASILA

| ID | Kebutuhan | Kls | Bukti / catatan |
|---|---|---|---|
| G1 | Dibuka setelah semua WO selesai atau di-reschedule, atau generator berjalan tanpa WO | CL | `PasilaShiftOpener` membuka satu sesi per POSKO di awal shift **tanpa memeriksa WO**. Halaman PASILA menampilkan “sesi dibuka manual oleh Admin”. |
| G2 | Tidak dibuka bila generator gagal atau tidak berjalan | MS | Opener tidak mengetahui status run generator |
| G3 | Pembukaan otomatis | IP | Opener sudah ada dan idempoten dengan kunci advisory, tetapi flag nonaktif dan tanpa gate |
| G4 | Banyak P0 dan temuan per sesi; laporan nihil | IV | `PasilaFindingService` dan endpoint mobile `pasila/{id}/findings` serta `nil-report` |
| G5 | Tidak ada laporan nihil atau penutupan otomatis tanpa bukti | NV | Tidak ditemukan job penutup otomatis, tetapi belum diuji eksplisit |

### H. P0

| ID | Kebutuhan | Kls | Bukti / catatan |
|---|---|---|---|
| H1 | Tanpa ACC sebelum dikerjakan | CL | `P0Service`: usulan SYSTEM menunggu ACC, dan ACC itulah yang membuat WO P0. Halaman P0 menampilkan “Menunggu ACC Admin”. |
| H2 | TL memverifikasi hasil | IV | Penyelesaian WO P0 lewat `MENUNGGU_VERIFIKASI` lalu ACC (`WorkOrderExecutionService`) |
| H3 | Jumlah tidak dibatasi | IP | Tidak ada target per shift, tetapi berlaku aturan “satu P0 aktif per sumber” |
| H4 | Tanpa P0 pengganti wajib | CL | `P0Item` `REPLACEMENT_WAJIB`, tahap `MENUNGGU_PENGGANTI`. UI: “Ditolak, menunggu P0 pengganti”. |
| H5 | P0 yang tidak tuntas menjadi temuan | MS | Tidak ada transisi P0 → temuan |
| H6 | P0 juga bisa muncul saat WO harian | CL | Setiap `P0Item` wajib terikat sesi PASILA |
| H7 | Petugas membuat P0 dari mobile | MS | API mobile P0 hanya punya GET (`P0Controller`) |

### I. Limpahan

| ID | Kebutuhan | Kls | Bukti |
|---|---|---|---|
| I1 | Wajib ACC TL | IV | `WorkOrderReviewService::approveEscalation` |
| I2 | Temuan independen tidak menutup WO asal | CL | `approveEscalation` memindahkan WO asal ke `SELESAI_DITERUSKAN` |
| I3 | WO tindak lanjut tertaut ke sumber | IP | Tautan eskalasi dan `follow_up_work_order_id` sudah ada. Pembedaan antara limpahan utama dan temuan independen belum ada. |
| I4 | Nasib `SELESAI_DITERUSKAN` | NBD | Keputusan D-10 |

### J. Reschedule

| ID | Kebutuhan | Kls | Bukti / catatan |
|---|---|---|---|
| J1 | Alasan dan tanggal berikutnya | IV | `WorkOrderExecutionService`: dropdown alasan, catatan, tanggal tidak boleh di masa lalu, `client_request_id` |
| J2 | Pengajuan sah cukup tanpa ACC | CL | Status `RESCHEDULE_DIAJUKAN` menunggu `approveReschedule` untuk pindah ke `DIJADWALKAN_ULANG`. Snapshot PASILA mencatat `reschedule_menunggu_acc`. |
| J3 | WO yang tidak selesai di akhir shift wajib di-reschedule | NV | Tidak ditemukan mekanisme akhir shift. Perlu konfirmasi apakah cukup berupa panel “Terlambat”. |
| J4 | Perlu tidaknya persetujuan administratif | NBD | Keputusan D-01 |

### K. Pengelolaan WO oleh TL Teknik

| ID | Kebutuhan | Kls | Bukti / catatan |
|---|---|---|---|
| K1 | Ganti target sebelum mulai | MS | `WorkOrderEditor` hanya mengubah tim, section, catatan, tanggal, shift, dan due date. Tidak ada rute ganti target, dan UI detail WO tidak punya teks “ganti target”. |
| K2 | Koreksi laporan yang sudah selesai | MS | Tidak ada rute atau servis koreksi laporan |
| K3 | Reopen WO selesai | MS | `WorkOrderStatus`: status terminal tidak punya transisi keluar |
| K4 | Edit jadwal dengan alasan dan nilai sebelum/sesudah | IV | `WorkOrderEditor`: alasan wajib, log nilai sebelum/sesudah, hanya untuk status DITUGASKAN, DIKERJAKAN, DIJADWALKAN_ULANG |
| K5 | Laporan offline terlambat dan tidak ada hitung ganda | IP | Idempotensi `client_request_id` dan endpoint `by-client-request-id`. Perilaku terhadap WO yang sudah reopen atau dikoreksi belum ada karena fiturnya belum ada. |

### L. Bukti lapangan

| ID | Kebutuhan | Kls | Bukti |
|---|---|---|---|
| L1 | Foto SEBELUM dan SESUDAH | IV | `WorkOrderExecutionService`: penyelesaian mewajibkan BEFORE, AFTER, dan minimal satu petugas |
| L2 | GPS bukan gate tombol Mulai | IV | Aksi mulai tidak memeriksa jarak |
| L3 | Tombol Google Maps | IV (backend) | `Api/V1/Mobile/WorkOrderController.php:350` `google_maps_url`. Tampilan di Flutter: NV. |
| L4 | Roster rotasi dan petugas aktual | IP | `PoskoCrewRotationService` ada, dan petugas aktual dicatat di laporan. Kesesuaian dengan pola rotasi baru belum diaudit. |

### M. Laporan Gangguan

| ID | Kebutuhan | Kls | Bukti |
|---|---|---|---|
| M1 | Modul laporan gangguan (mobile POSKO dan admin) | MS | Tidak ada rute admin maupun mobile |
| M2 | Menjadi sumber riwayat setelah SPS | MS | Tabel `gangguans` masih hanya diisi `gangguan:sync` |
| M3 | Validasi, APKT, koreksi, duplikat | NBD | Keputusan D-11 |
| M4 | Special Case memisahkan hambatan kerja dari riwayat gangguan | IP | `SpecialCaseController` membaca frekuensi mentah `gangguans`; metodenya “masih TBD” |

### N. Kemandirian data

| ID | Kebutuhan | Kls | Bukti |
|---|---|---|---|
| N1 | CRUD aset, tiang, gardu, penyulang, Section, keypoint, POSKO | MS | `MasterDataManageController::TYPES` hanya mencakup tim, petugas, kode, jadwal. `AssetCatalogController` hanya index dan show. |
| N2 | CRUD tim, petugas, roster | IV | `MasterDataManageController` (tim, petugas, jadwal) |
| N3 | APKUK dikelola mandiri | MS | Sumber APKUK hanya dari `apkuk:sync` |
| N4 | Vegetasi dikelola mandiri | MS | Hanya ada staging `vegetasi_source_rows` |
| N5 | Histori tidak dihapus sebelum cutover | IP | Guard sync, pratinjau terkendali, dan snapshot history (Phase 01) sudah ada. Rencana cutover formal belum ada. |

### O. Mesin intelijen

| ID | Kebutuhan | Kls | Bukti |
|---|---|---|---|
| O1 | Prediksi gangguan per penyulang | BD | Masih riset atau shadow. Gate ML belum lulus. |
| O2 | Prioritas harian | IP | `BaselineCandidateRanking` (transparan, non-ML). Halaman Prioritas & Distribusi hanya mempratinjau WO yang sudah terbit. |
| O3 | Efektivitas pemeliharaan | MS | Belum ada desain evaluasi atau modul |
| O4 | Override TL dengan rekomendasi asli tersimpan | NV | Tidak ditemukan field override prioritas. Perlu verifikasi. |
| O5 | ML tetap riset sampai gate lulus | IV | Tiga flag ML `false`, `ApkukGeneratorGuard` |

### P. Ekspor

| ID | Kebutuhan | Kls | Bukti |
|---|---|---|---|
| P1 | Ekspor yang sudah ada | IP | `AnalyticsController@export`: CSV WO dengan BOM, aman terhadap formula |
| P2 | Excel dan PDF, semua data atau hasil filter | MS | `composer.json` tidak memuat pustaka Excel atau PDF |

### 2.1 Rekap jumlah per klasifikasi

| Klasifikasi | Jumlah |
|---|---|
| IMPLEMENTED_VERIFIED | 21 |
| IMPLEMENTED_PARTIAL | 18 |
| CONFLICTING_LEGACY | 11 |
| MISSING | 16 |
| BLOCKED_DATA | 2 |
| NEEDS_BUSINESS_DECISION | 7 |
| NOT_VERIFIED | 7 |
| **Total** | **82** |

---

## 3. Temuan UI dari walkthrough

| # | Petunjuk walkthrough | Status | Bukti / akar masalah |
|---|---|---|---|
| U1 | Kualitas Data, tab Mapping Section: “Laporan APKUK aktif 5”, padahal baseline 4731 | **Bug terkonfirmasi (tampilan, bukan data)** | `resources/views/admin/data-quality/index.blade.php:9` memformat angka (`number_format`, menghasilkan string `"4.731"`). Komponen `components/admin/stat-card.blade.php` lalu menganggap `"4.731"` numerik dan memformat ulang, sehingga tampil `5`. Pola yang sama terjadi di tab Vegetasi: “Pohon (VEGETASI_RAW) 17”, “ID POHON unik 17”, “Risiko UNKNOWN 17”, padahal nilai aslinya ribuan. Kartu dengan nilai di bawah 1000 (256, 122, 134) tampil benar. **Database tidak rusak.** |
| U2 | Sidebar POSKO aktif di detail WO ROW dan HARSUS | **Bug terkonfirmasi** | `app/Support/AdminNavigation.php:31-33`: item POSKO aktif untuk pola `admin.work-orders.*`. HTML render detail WO ROW dan HARSUS menandai link `admin/work-orders` sebagai aktif. |
| U3 | Monitoring di dashboard terlalu ke bawah | Terkonfirmasi | Lihat B1 |
| U4 | Halaman P0: ACC dan pengganti wajib | Terkonfirmasi (konflik aturan) | H1, H4 |
| U5 | PASILA: pembukaan manual dan rujukan “6 WO” mendominasi | Terkonfirmasi | Teks halaman: “Pembukaan sesi otomatis nonaktif; sesi dibuka manual oleh Admin … enam POSKO” |
| U6 | Detail WO: 5 tab | Terkonfirmasi ada | Tab Penugasan, Lokasi & Sumber, Laporan & Bukti, Riwayat, Tindakan Admin |
| U7 | Detail WO: ganti target tidak terlihat | Terkonfirmasi (fitur belum ada) | K1 |
| U8 | Jadwal pelaksana berulang di beberapa tab; form “catat atas nama petugas” terlalu dominan | Belum diverifikasi | Perlu pengecekan visual di browser. Render HTML tidak cukup untuk menilai dominansi. |
| U9 | Kuota Shift didominasi diagnostik | Belum diverifikasi secara visual | Halaman merender HTTP 200. Penilaian tata letak perlu walkthrough. |
| U10 | Prioritas & Distribusi hanya mempratinjau WO yang sudah terbit | Terkonfirmasi | O2 |
| U11 | ROW: generator mati | Terkonfirmasi | D1 |
| U12 | HARSUS: pembatasan KEYPOINT | Terkonfirmasi | E3 |
| U13 | Katalog Aset berorientasi sumber atau staging | Terkonfirmasi | N1 |

---

## 4. Alur lintas peran

Notasi: ✅ tersedia · ⚠️ sebagian · ❌ belum ada.

| # | Alur | Status per langkah | Gap kritis | Risiko |
|---|---|---|---|---|
| W1 | INSPEKSI → ACC → kandidat APKUK → POSKO → laporan → pembaruan data | Lapor ✅ → ACC ✅ → **masuk kolam generator ❌** (hanya pilot) → WO ⚠️ (manual atau generator dari `apkuks`) → laporan ✅ → pembaruan status APKUK ⚠️ (masih bergantung sync SPS) | F3, N3 | Duplikasi bila temuan yang sama juga muncul dari sync SPS. Kunci identitas tiang harus dipakai untuk deduplikasi. |
| W2 | INSPEKSI → ACC → kandidat ROW → generator → laporan → pembaruan vegetasi | Lapor ✅ → ACC ✅ → klasifikasi Admin ⚠️ → **generator ❌** → laporan ✅ → **pembaruan vegetasi ❌** | D1, D5, D6, F5, D7 | Semantik vegetasi belum ada. Histori temporal belum ada. |
| W3 | POSKO → temuan tambahan → P0 → verifikasi | **Dibuat di lapangan ❌** (mobile hanya GET) → **ACC awal (konflik)** → WO P0 → verifikasi ✅ | H1, H4, H5, H6, H7 | Perubahan state machine P0 berdampak ke mobile. P0 yang tidak tuntas hilang bila belum ada transisi ke temuan. |
| W4 | POSKO → temuan tambahan → limpahan → ACC → ROW/HARSUS | Eskalasi ✅ → ACC ✅ → **WO asal ditutup (konflik)** → WO tindak lanjut ✅ | I2, I3, I4 | WO asal berstatus terminal padahal pekerjaannya belum selesai, sehingga realisasi salah hitung |
| W5 | Reschedule → PASILA → penugasan ulang → generator | Pengajuan ✅ → **menunggu ACC (konflik)** → **PASILA tanpa gate (konflik)** → carry-over hanya setelah disetujui | C5, G1, G2, J2, D-01 | Ras antara ACC reschedule dan generator, padahal kunci sudah ada. Shift tujuan bisa penuh karena WO manual. |
| W6 | Ganti target sebelum mulai | ❌ | K1 | Kuota tersembunyi. Konflik aset aktif. Snapshot target harus dipertahankan. |
| W7 | Koreksi dan reopen | ❌ | K2, K3 | Status terminal. Laporan offline terlambat. Hitung ganda realisasi. Foto lama harus tetap tersimpan. |
| W8 | Laporan gangguan → histori → intelijen | ❌ (hanya sync SPS) | M1, M2, M3 | Tumpang tindih dengan sync SPS selama masa transisi. Duplikat. Identitas APKT. |
| W9 | Pengelolaan aset mandiri | ❌ | N1, N3, N4 | Sync SPS dapat menimpa edit lokal. Aturan kepemilikan per field harus ditetapkan sebelum CRUD aktif. |
| W10 | Rekonsiliasi kiriman mobile bila respons tidak pasti | ✅ untuk inspeksi, laporan WO, dan temuan PASILA (`SubmissionReconciliation`, endpoint `by-client-request-id`) · ❌ untuk P0 lapangan dan laporan gangguan (fiturnya belum ada) | Fitur baru wajib memakai `client_request_id` | Kunci unik berlaku per tabel, bukan lintas tabel |

Risiko lintas alur yang harus diuji di setiap paket kerja:

- duplikasi dan idempotensi
- konflik target
- ras atau eksekusi bersamaan
- status terminal
- kiriman offline yang terlambat
- foto lama
- perubahan kuota
- hak akses antarperan: tim A tidak boleh melihat atau menulis WO tim B
- histori temporal

---

## 5. Kesiapan mobile

Flutter **tidak** diubah. Bagian ini adalah kebutuhan koordinasi dengan Radit.

| Kategori | Endpoint / payload | Catatan |
|---|---|---|
| Dipertahankan | `auth`, `bootstrap`, `dashboard`, `work-feed`, `work-orders/{id}` (show, start, reports, issues, escalations, reschedules, media), `by-client-request-id`, `inspections`, `pasila` (index, show, close, findings, nil-report) | Kontrak saat ini |
| Diperluas | `work-orders/{id}`: info penggantian target dan reopen (tanggal dan alasan), serta field pembaruan vegetasi untuk ROW | Tambah field saja (aditif). Klien lama mengabaikan field baru. |
| Diperluas | `reschedules`: respons langsung memuat status “jadwal baru berlaku” bila D-01 memutuskan tanpa ACC | **Berisiko breaking** bila klien membaca status `RESCHEDULE_DIAJUKAN` |
| Diperluas | `pasila`: ketersediaan sesi berdasarkan gate WO, plus alasan “belum tersedia” | Klien lama mungkin mengasumsikan sesi selalu ada |
| Diperluas | `inspections`: pembaruan vegetasi dan kunjungan tanpa temuan (bila disetujui) | Aditif |
| Baru | `POST p0` (P0 lapangan), `POST p0/{id}/report`, `POST p0/{id}/to-finding` | Wajib `client_request_id` dan masuk ke `SubmissionReconciliation` |
| Baru | `gangguan-reports` (index, store, show, by-client-request-id) | Wajib `client_request_id`. Akses tidak tergantung WO atau PASILA. |
| Perubahan status | Tahap P0 `MENUNGGU_ACC` dan `MENUNGGU_PENGGANTI` dihapus untuk P0 baru. Data lama tetap dibaca. | **Breaking** untuk layar P0 mobile. Perlu versi kontrak. |
| Draf dan foto | Draf lokal yang sudah ada tetap valid. Fitur baru memakai pola unggah media yang sama. | Perlu uji offline: kirim, timeout, rekonsiliasi |

**Status Mobile Reliability V2: tidak ada bukti di repo.** Status ini dianggap **belum selesai** sampai Radit menyerahkan bukti.

---

## 6. Status item tertunda

| Item | Status | Bukti / catatan |
|---|---|---|
| APKUK apply | **Belum dijalankan.** Menunggu persetujuan terpisah dari Rafi. | Fingerprint Phase 01 `8482a92a…`. Wajib dry-run ulang sebelum apply. |
| Snapshot histori APKUK | Ada (privat) | `storage/app/private/sps-phase01-20261211/apkuk-history-snapshot/`. Manifest terverifikasi. |
| Capture PIT APKUK | Ada (privat) | `pit-20261211T114002Z-df94169cf363`, terverifikasi |
| Hotfix guard gangguan | Di working tree, **belum di-commit** | 6 tes baru dan 1 tes yang kontraknya diubah. Full regression Phase 01: 970/970. |
| Checkpoint hotfix | Belum dibuat | Menunggu review Rafi |
| Mapping Section → POSKO | Baru 122 APKUK ELIGIBLE (PUGUNG). 126 TERTAHAN_MAPPING. | Alias Section tidak diubah |
| Semantik vegetasi | BLOCKED (PLN) | D-06 |
| Gate ML | Belum lulus | Flag `false` |
| Backup/restore | Fondasi ada (Sprint 07). Uji restore terkendali belum dijadwalkan dalam audit ini. | `pg_dump` di PATH versi 17.12, config memakai 18.7. Bukan blocker, tetapi perlu disamakan. |
| Kesiapan produksi | Belum | Lihat roadmap, gate G4 |
| 3 WO uji integrasi | Masih `DITUGASKAN` di DB dev | Perlu keputusan: dibatalkan dengan alasan uji, atau dibiarkan. Tidak diubah dalam audit ini. |
| 6 sesi PASILA historis | Masih ada, terakhir berubah 7 Nov | Tidak ditutup otomatis (sesuai §7.7 blueprint) |
| Sync SPS di scheduler tanpa `--preview` | **Risiko R-01** | Harus dikunci sebelum scheduler diaktifkan |

---

## WP-01 update (13 Desember 2026)

Catatan di atas adalah audit baseline 11-12 Desember; bagian ini menjadi koreksi status setelah implementasi lokal WP-01:

- Baseline kerja sekarang branch `main`, HEAD `b8093aa`; `origin/main` tetap `1f5b9d6`. Guard gangguan Phase 01 sudah ter-commit; perubahan WP-01 setelahnya belum dipush.
- R-01 ditutup secara kode: `SPS_SYNC_ENABLED=false` membuat scheduler SPS tidak mendaftarkan task. Bila diaktifkan, `gangguan:sync`, `apkuk:sync`, dan `keypoint:sync` memakai `--scheduled` dengan urutan dry-run -> fingerprint -> apply. Runner Railway default no-op dan fail-closed tanpa `SPS_SYNC_REQUIRE_PREVIEW=true`.
- U1 dan U2 diperbaiki: stat-card memformat angka mentah satu kali, dan active state detail WO mengikuti `team_type`. Dashboard menempatkan fokus pekerjaan, monitoring, bidang, dan tren sebelum inventaris.
- Classifier data aktual menghasilkan 122 APKUK ELIGIBLE dan 134 TERTAHAN_MAPPING. Angka 126 pada snapshot audit awal sudah stale; alias, data bisnis, dan aturan mapping tidak diubah.
- Data bisnis tidak diubah: tidak ada sync, apply, migrasi, generator, atau perubahan Flutter pada WP-01.

## 7. Bukti bahwa audit ini tidak mengubah apa pun

Hasil postcheck dicatat di laporan akhir sesi. Ringkasnya:

- `git status` hanya bertambah tiga file dokumen ini.
- Snapshot hitungan dan md5 tabel bisnis identik dengan snapshot awal audit.

## WP-02 update (13 Desember 2026)

Audit baseline di atas tetap dipertahankan sebagai histori. Implementasi lokal WP-02 sekarang menutup gap C5, C7, G1, G2, J2, dan J3 pada jalur yang disentuh: reschedule baru efektif langsung, ledger kuota aditif, generator memiliki jendela normal/cutoff dan status run yang dapat diaudit, serta opener PASILA memakai gate generator dan pekerjaan aktif per Posko.

Gap berikut **belum** boleh dianggap tertutup untuk GO LIVE: migrasi ledger belum dijalankan pada DB bersama, joint test Android belum dilakukan, backup/restore belum dibuktikan pada run ini, keputusan tiga WO uji dan enam sesi PASILA historis belum diambil, dan flag produksi belum diaktifkan. Tidak ada data bisnis yang diubah untuk WP-02.

Bukti teknis dan kontrak mobile ada di `docs/WP02_POSKO_OPERATIONAL_CYCLE.md` dan `docs/MOBILE_HANDOVER_WP02.md`. Snapshot read-only tetap menunjukkan 3 WO uji `DITUGASKAN` dan 6 sesi PASILA historis `DIBUKA`; keduanya sengaja tidak disentuh.

## WP-03 update (14 Desember 2026)

Implementasi lokal WP-03 menutup gap berikut pada kode, di balik flag mati (migrasi aditif sudah diterapkan di DB dev lokal, batch 13):

- H1: P0 lapangan tanpa ACC awal.
- H3: tanpa batas per shift.
- H4: penolakan tanpa pengganti wajib.
- H5: P0 tidak tuntas menjadi temuan.
- H6: P0 dari WO harian tanpa sesi.
- H7: `POST p0` dari mobile.
- I2–I4: limpahan UTAMA/INDEPENDEN dengan WO tindak lanjut tertaut.
- E4: rantai temuan → WO asal → WO tindak lanjut.
- U4: teks pengganti wajib dihapus.
- W3, W4.
- W10: rekonsiliasi P0 lapangan, temuan, dan limpahan.

Gap ini **belum** tertutup untuk GO LIVE:

- migrasi WP-03 belum diterapkan pada DB bersama atau produksi (DB dev lokal sudah);
- flag belum aktif;
- joint test Android belum dilakukan;
- client lama perlu null-check pada `pasila_session`.

Tidak ada data bisnis yang diubah. Snapshot read-only sebelum dan sesudah identik. Bukti ada di `docs/WP03_FIELD_P0_AND_ESCALATION.md`.
