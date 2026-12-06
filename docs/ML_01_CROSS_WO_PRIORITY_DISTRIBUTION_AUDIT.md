# ML-01 — Fondasi Prioritas dan Distribusi Seluruh Work Order

Tanggal audit: 2026-12-05
Fokus: Web Admin Laravel; audit read-only terhadap repository lokal.

## Kesimpulan

Repository memiliki header Work Order generik dan workflow lintas modul, tetapi belum memiliki kontrak prioritas lintas-WO yang sah. Hard constraint dan lifecycle cukup kuat untuk menjadi fondasi; priority, urgency, SLA, duration, effort, personel minimum, kapasitas tim, dan bobot lintas tipe belum tersedia sebagai aturan universal.

Karena itu:

- sistem rekomendasi harus dimulai dengan **hard constraints → lane → baseline explainable → preview → keputusan Admin**;
- tidak dibuat bobot lintas jenis pekerjaan secara sepihak;
- tidak dibuat model, label sintetis, metrik, migration, route write-path, atau optimasi otomatis pada audit ini;
- kesiapan supervised ML: **BLOCKED** sampai histori WO terbit tersedia dalam snapshot lokal nonproduksi yang ber-versi.

Audit memakai kode/migration dan laporan B3 terbaru sebagai sumber utama. docs/OPERATIONAL_SPEC_GAP_AUDIT.md memiliki status lama sebelum B3; pernyataan PASILA/P0 “missing” di sana ditandai stale bila bertentangan dengan kode B3.1–B3.5.

Tidak membaca secret, tidak mengakses Neon/SPS/BMKG/API eksternal, tidak menjalankan migration/seeder/sync, dan tidak menyentuh worktree pilot.

## A. Matriks data dan aturan seluruh tipe WO

| Domain | Temuan/sumber → WO | Tim/jenis | Target dan jadwal | Aturan terbukti | Histori ML |
|---|---|---|---|---|---|
| P0/POSKO | PASILA finding atau INSPEKSI finding tervalidasi → P0Item; usulan SYSTEM MENUNGGU_ACC bukan WO; ACC atau Admin manual menerbitkan WO | POSKO / P0 | Posko, Penyulang, Section diwariskan dari source terverifikasi; jadwal shift | P0 tidak punya kuota; source aktif unik; replacement wajib bila usulan ditolak; P0 tidak dapat dibatalkan; laporan P0 diverifikasi Admin | Ada source snapshot, recommendation, approval/replacement, WO link; histori production belum tersedia lokal |
| APKUK | apkuks aktif/terbaru atau target APKUK INSPEKSI yang disetujui → WO manual/SYSTEM | POSKO / PEMASANGAN_APKUK | work_order_apkuk_targets menyimpan snapshot tiang, source, koordinat, quantity; shift A/B/C; generator quota | ApkukCandidateService menolak pending, laporan lama/ganda, status/kebutuhan invalid, target ganda, WO aktif; baseline b2.1 mengurutkan kurang_bh lalu tanggal | Source dan target snapshot tersedia di schema; histori WO produksi tidak tersedia lokal |
| ROW | Vegetasi staging atau INSPEKSI tervalidasi → WO manual/follow-up; pilot generator hanya isolated | ROW / RABAS, PANGKAS, TEBANG | Target work_order_location_targets; work date/due date; identity bisnis memakai ID POHON bila tersedia | Team creator mewajibkan titik vegetasi; RowPointConflictGuard mencegah target aktif ganda | Ada source field, belum ada histori durasi/effort/kapasitas yang siap |
| HARSUS | Keypoint atau INSPEKSI tervalidasi → WO manual/follow-up; child escalation | HARSUS / PEKERJAAN_KHUSUS | Target Keypoint wajib untuk manual; work date/due date; Section teks | Team creator mewajibkan Keypoint; target aktif ganda dijaga; escalation membuat child setelah ACC | Ada struktur target dan log; belum ada dataset histori lokal |
| PASILA | Session/temuan/laporan nihil adalah konteks patroli; temuan dapat menjadi source P0, bukan WO langsung | Bukan jenis tim WO | Session Posko/shift/Section; finding punya GPS/foto/petugas/waktu | status session, patrol, APKUK dan P0 terpisah; finding tidak otomatis menjadi pekerjaan | Data event tersedia di schema, tetapi belum ada snapshot historis lokal dan label prioritas |
| INSPEKSI | Inspection finding MENUNGGU_VALIDASI bukan WO; setelah ACC dapat menjadi HARSUS/ROW, POSKO APKUK khusus, atau source P0 | INSPEKSI mencatat; downstream mengikuti team type | visited_at, work date/due date; target keypoint/koordinat/asset label | follow-up hanya setelah approval dan belum punya WO; routing POSKO memakai service khusus; reject tidak membuat WO | Event/approval/link tersedia pada schema, tetapi histori production belum ada lokal |

### Rantai provenance yang wajib dipertahankan

source event/finding → proposal/approval → work_orders → target snapshot/location → report/review → status log.

- Temuan PASILA/INSPEKSI yang belum disetujui bukan active WO.
- P0Item MENUNGGU_ACC adalah antrean keputusan; bukan pekerjaan.
- SELESAI_DITERUSKAN berarti WO induk selesai secara workflow karena child diterbitkan; bukan bukti pekerjaan fisik induk selesai.
- P0 ditolak dengan replacement wajib bukan completion.
- work_order.code/UUID tetap identity; recommendation tidak boleh menjadi source-of-truth assignment/status.

## B. Hard constraints yang terbukti dalam kode

### Identity dan lifecycle

- WorkOrder.code unik; UUID menjadi identity internal.
- WorkOrderStatus mengatur transisi eksplisit. Status aktif adalah non-terminal; overdue dihitung dari due_at, bukan status tersimpan.
- Terminal: SELESAI, SELESAI_DITERUSKAN, DIBATALKAN; tidak boleh dialokasikan ulang.
- WorkOrderLifecycleService mengunci baris, memvalidasi transisi, melepas active_target_key saat terminal, dan menulis work_order_status_logs.
- scopeActive() mengecualikan semua status terminal, sehingga WO selesai/dibatalkan tidak masuk antrean aktif.

### Team, authority, ownership, target

- WORK_TYPES_BY_TEAM: POSKO = APKUK/P0; HARSUS = PEKERJAAN_KHUSUS; ROW = RABAS/PANGKAS/TEBANG.
- Field API memakai FieldWorkScope: role tim harus sama dengan team_type; POSKO dibatasi posko_id; tim lain tidak melihat WO.
- POSKO APKUK memvalidasi field team aktif dan milik Posko yang dipilih.
- P0 mewarisi Posko/Penyulang/Section dari source yang diverifikasi melalui SectionPoskoMap.
- HARSUS manual wajib Keypoint; ROW manual wajib target vegetasi.
- APKUK active_target_key unik; location target HARSUS/ROW juga memiliki active key dan guard.
- P0Item.active_source_key unik; replacement P0 unik per usulan.
- FK restrictOnDelete menjaga source, target, report, media, dan log tidak hilang diam-diam.

Gap constraint: creator generik HARSUS/ROW menerima posko_id opsional dan belum memiliki policy universal untuk membuktikan ownership wilayah field team. Optimizer tidak boleh memindahkan HARSUS/ROW lintas wilayah sebelum aturan ini disahkan.

### Jadwal, approval dan eskalasi

- Shift POSKO A 08:00–16:00, B 16:00–00:00, C 00:00–08:00 WIB; Shift C menggunakan operational date sebelumnya.
- Reschedule memiliki reason, catatan, tanggal/shift usulan, status review, reviewer dan timestamp; approval baru mengubah jadwal.
- Escalation memiliki target team/work type; ACC membuat child atomik dan mengubah parent menjadi SELESAI_DITERUSKAN.
- Issue memiliki resolution action tetapi tidak otomatis mengubah status WO.
- Generator APKUK hanya boleh menulis di local/testing dengan database lokal; preview tidak membuat WO.
- ROW preview/dispatch pilot dibatasi isolated testing.

## C. Prioritas bisnis yang masih perlu disepakati

| Keputusan | Yang ada sekarang | Yang belum boleh diasumsikan |
|---|---|---|
| P0 vs tipe lain | P0 adalah pekerjaan khusus dan memiliki approval | P0 selalu paling tinggi, SLA, tie-break antar-P0 |
| Urutan APKUK/ROW/HARSUS | APKUK punya baseline b2.1; lainnya punya due/work date | Bobot lintas jenis, safety severity, material impact |
| Deadline/SLA | due_at, work date, overdue tersedia | Ambang due soon, grace period, target response per tipe |
| Effort | APKUK quantity; report installed/remaining | Satuan effort lintas jenis, standard duration, personel minimum |
| Capacity | Roster, field team, role, shift assignment | Jam efektif, skill/certification, attendance, travel, concurrency |
| Ownership | Posko/Penyulang/Section/target tersimpan sebagian | Ownership canonical HARSUS/ROW dan aturan transfer |
| Dependency | parent-child escalation dan source links | Precedence umum antar pekerjaan |
| Done | status/report/verification tersedia per alur | Definisi completion fisik lintas tipe untuk analytics/label |
| Override Admin | status/audit log tersedia | Format alasan wajib dan retention keputusan vs rekomendasi |

Catatan konflik: PRD lama menyebut minimal satu P0 per shift, sedangkan implementasi B3.3/B3.4 menetapkan P0 tanpa kuota wajib (TARGET_PER_SHIFT=0). Kondisi kode/laporan B3 dipakai sebagai kondisi aktual; pemilik bisnis tetap perlu mengesahkan semantics prioritas P0.

## D. Kesiapan supervised ML

**BLOCKED.** Tidak ditemukan snapshot lintas-WO lokal nonproduksi yang ber-versi dan dapat direproduksi. Tidak ada model atau metrik yang dibuat/valid pada batch ini. Dokumentasi batch sebelumnya juga menyatakan data Work Order production belum menjadi histori training; data test lokal adalah UJI dan tidak boleh menjadi bukti produksi.

Target yang mungkin dipelajari setelah histori tersedia:

| Target kandidat | Label | Fitur yang mungkin | Evaluasi |
|---|---|---|---|
| Risiko terlambat | aktif pada cutoff dan terminal time melewati due_at, atau belum terminal pada horizon | type/team/Posko, due slack, umur, reschedule, issue, target, shift, backlog | time split; PR-AUC, precision/recall pada capacity, calibration |
| Estimasi durasi | menit started_at → selesai fisik/approved sesuai definisi tipe | type, target, quantity, personel, shift, team, workload | MAE/median error, interval coverage per type/team |
| Risiko backlog | active/overdue melebihi kapasitas pada horizon | arrivals, completions, reschedule, capacity hours, current backlog | rolling-origin; MAE/WAPE, service-level breach |
| Kapasitas team | effort terselesaikan per team/shift | roster, attendance, skill, shift, travel, task mix, duration | time split per team, bias dan interval coverage |

Tidak ada target di atas yang sudah diputuskan bisnis. Semua label harus dibentuk dari event yang matang pada planning_cutoff_at; event setelah cutoff, approval, completion, child assignment dan future due update dilarang menjadi fitur.

## E. Baseline prioritas tanpa ML

Baseline aman bukan satu angka lintas tipe:

1. Eligibility gate: keluarkan WO terminal, target/source conflict, proposal belum approved, team/type mismatch, ownership tidak terbukti, target invalid, atau dependency belum terpenuhi.
2. Lane separation: POSKO/P0, POSKO/APKUK, ROW, HARSUS.
3. Existing rule only: APKUK memakai b2.1 (kurang_bh desc, laporan tertua, pole/ID). PASILA Section memakai rotasi existing. ROW/HARSUS tidak diberi ranking baru sebelum policy bisnis tersedia.
4. Explainability: tampilkan source chain, approval, due slack, target, owner, constraint pass/fail, dan alasan lane/rank. Skor probabilistik tetap null.
5. Human decision: preview tidak membuat WO, approve, escalate, reschedule, atau mengubah status.

Untuk lane tanpa baseline, tampilkan UNDECIDED_BUSINESS_PRIORITY, bukan bobot buatan.

## F. Model ML dan optimasi distribusi

### Model

Setelah data matang, gunakan model terpisah per target/family yang semantics-nya sama; logistic/gradient boosting kecil untuk risiko atau quantile regression untuk durasi. Output wajib memuat model_version, dataset_version, computed_at, expires_at, prediction, uncertainty/interval bila terkalibrasi, dan feature summary non-sensitif. Skor stale/missing/out-of-support menghasilkan fallback lane atau no recommendation.

### Optimasi

Rancangan CP-SAT/ILP batch hanya boleh memilih x(work_order, team, shift) setelah hard constraint:

- satu WO aktif satu assignment;
- team/work type/role/skill/authority cocok;
- ownership wilayah, Posko, Penyulang, Section, target dan shift valid;
- kuota resmi, due, dependency, source approval dan active key tidak dilanggar;
- terminal tidak dialokasikan; reschedule pending tidak mengubah jadwal;
- parent/child escalation tetap atomik;
- tidak mengubah identity, status, approval, target snapshot atau menerbitkan WO.

Soft objective setelah keputusan bisnis: minimisasi terlambat/backlog, coverage priority, pemerataan effort, travel, continuity, dan penalti data incomplete/uncertainty. Hasil hanya allocation_preview berversi dengan constraint report dan diff terhadap keputusan Admin.

Saat ini optimasi produksi belum dapat diaktifkan karena duration/effort/capacity dan ownership lintas tim belum cukup.

## G. Rancangan Web Admin

Halaman read-only yang disarankan: /admin/priority-work-orders.

Antrean menampilkan kode/identity, provenance chain, team/type/source, status aktif/terminal/overdue, work date/shift/due, Posko/field team/Penyulang/Section, target dan lokasi, parent/child, finding/P0/session, lane/rank, reason codes, serta model/dataset version dan timestamp bila ada.

Filter: work type, team, Posko, Penyulang, Section, source, status, active/overdue, work date/shift, approval stage, incomplete data, recommendation state.

Panel preview:

- urutan per lane, bukan skor gabungan lintas tipe;
- preview distribusi dan workload before/after;
- capacity/effort known vs unknown;
- constraint failures dan data incomplete;
- perbandingan rekomendasi dengan keputusan Admin (override_reason, actor, timestamp);
- warning pendukung keputusan, stale/uncertainty, dan model version.

Tidak ada tombol penerbitan, approval, eskalasi, reschedule, atau perubahan status dari panel rekomendasi. Semua action tetap memakai service, authorization, transaction, lifecycle, audit, dan guard existing.

Recommendation sebaiknya disimpan append-only pada tabel terpisah (mis. work_order_recommendations) dengan work_order_id, run/version, lane/rank, optional score, basis/constraint JSON, dataset/model version, computed/expiry, uncertainty, Admin decision dan override audit. Tabel itu bukan source-of-truth WO.

## H. Batch implementasi

| Batch | Isi | Gate |
|---|---|---|
| ML-01A | Data dictionary, provenance graph, lifecycle/constraint contract dan decision log | Audit ini; tanpa write produksi |
| ML-01B | Snapshot lokal read-only, schema/hash, canonical key, cutoff, completeness report | Ekspor nonproduksi berizin |
| ML-02 | Baseline lane + constraint preview + fixture tests isolated | ML-01A/B dan policy tie-break |
| ML-03 | Feature/label pipeline untuk risiko terlambat/durasi/backlog | Histori WO, report, due, reschedule, capacity |
| ML-04 | Training, rolling backtest, calibration dan metadata model | Target/metrik disetujui |
| ML-05 | Recommendation storage/API read-only, flag, stale/fallback | ML-04 |
| ML-06 | Dashboard Admin ranking/distribution dan compare Admin decision | ML-05 |
| ML-07 | Pilot, drift/capacity/backlog monitoring dan rollback | Persetujuan pilot |

Batch paling siap: **ML-01A**, karena dapat dikerjakan dari schema/kode tanpa data produksi. ML-01B menunggu snapshot lokal nonproduksi yang sah.

## I. File perlu dibuat/diubah

Pada batch audit ini hanya dibuat file ini. Tidak ada source code, migration, route, controller, view, config, database, atau test yang diubah.

Rencana perubahan berikutnya:

- docs/ML_PRIORITY_DATA_CONTRACT.md, lalu sinkronisasi keputusan pada PRD.md, TECHNICAL_SPEC.md, DATA_MODEL.md, PROJECT_STATUS.md;
- backend read-only contract/DTO, recommendation run/read model, Admin controller/query/view dan feature flag;
- migration append-only recommendation setelah schema disetujui;
- unit/feature/PostgreSQL isolated/browser test untuk no-write, scope, lifecycle, authorization, uniqueness dan concurrency.

File pengguna yang sudah berubah tetap tidak disentuh: backend/resources/views/layouts/admin.blade.php, mobile/android/gradle.properties, backend/.codex-php.ini, dan backend/count()).

## J. Prompt implementasi batch berikutnya

~~~
# ML-01A — Data Dictionary dan Contract Prioritas Lintas Work Order

Repository: D:\PROJECT\ulp-sribhawono
Fokus: Web Admin Laravel, read-only.

Gunakan kode/migration terbaru sebagai sumber kebenaran. Audit seluruh P0/POSKO, APKUK, ROW, HARSUS, PASILA dan INSPEKSI. Bedakan source finding, proposal approval, dan WO terbit.

Tujuan:
1. Buat docs/ML_PRIORITY_DATA_CONTRACT.md berisi identity WO, lifecycle terminal/aktif, provenance chain, target, team, Posko/Penyulang/Section, schedule/due, report, reschedule, escalation, issue, parent-child, approval dan audit log.
2. Catat setiap hard constraint yang terbukti dan setiap gap yang harus diputuskan bisnis.
3. Jika membuat DTO/schema metadata, pastikan read-only dan tidak mengubah workflow.
4. Jangan menambah bobot priority/urgency lintas tipe. Gunakan UNDECIDED atau blocked reason bila tie-break belum disepakati.
5. Jangan membuat model, label palsu, training result, migration production, seeder, sync, atau koneksi Neon/SPS/API eksternal.

Safety:
- Periksa git status terlebih dahulu.
- Jangan menyentuh perubahan lokal pengguna atau worktree pilot.
- Jangan membaca/menampilkan secret.
- Jangan checkout/reset/clean/stash/merge/commit/push.
- Test hanya SQLite :memory: atau PostgreSQL localhost/schema terisolasi.
- Pertahankan lifecycle, authorization, P0 approval, active target uniqueness, escalation atomicity, generator guard dan fail-closed.

Acceptance:
- Matrix lintas-WO dan provenance chain dapat dibaca developer/Admin.
- Temuan belum approved tidak tampil sebagai active WO.
- P0 SELESAI_DITERUSKAN dibedakan dari physical completion.
- WO terminal tidak masuk active scheduling set.
- Team/type/ownership/target conflict punya reason code.
- Tidak ada write path baru dan preview terbukti read-only.
- Laporan menyebut file berubah, gap bisnis dan keputusan sebelum ML-02.
~~~

## Bukti file utama

- backend/app/Models/WorkOrder.php
- backend/app/Enums/WorkOrderStatus.php
- backend/app/Services/WorkOrderLifecycleService.php
- backend/app/Services/Work/TeamWorkOrderCreator.php
- backend/app/Services/Work/WorkOrderReviewService.php
- backend/app/Services/ApkukCandidateService.php
- backend/app/Services/Apkuk/Generation/BaselineCandidateRanking.php
- backend/app/Services/Pasila/P0Service.php
- backend/app/Services/Inspection/ApprovedFindingWorkOrderService.php
- backend/app/Services/Inspection/InspectionApkukWorkOrderService.php
- backend/database/migrations/2026_10_20_000001_create_work_order_foundations.php
- backend/database/migrations/2026_11_01_100001_create_p0_items_table.php
- docs/BATCH_B3_3_IMPLEMENTATION_REPORT.md
- docs/BATCH_B3_4_IMPLEMENTATION_REPORT.md
- docs/WEB_ADMIN_DATA_FIELD_AUDIT.md
- docs/PRD.md
- docs/TECHNICAL_SPEC.md
