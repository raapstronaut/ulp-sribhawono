# ML-02A — Fondasi Kontrak Prioritas dan Distribusi Seluruh WO

Status: **IMPLEMENTED READ-ONLY FOUNDATION / BLOCKED FOR OPERATIONAL ALLOCATION**
Scope: Web Admin Laravel, WO resmi POSKO/P0, APKUK, ROW, HARSUS.
Snapshot: `ML-01B-WEB-01-SNAPSHOT-V1`.
Tanggal: 2026-12-06.

Dokumen ini melanjutkan audit ML-01 dan ML-01B. Ia tidak mengubah lifecycle,
approval, generator guard, authorization, atau data operasional.

## 1. Temuan implementasi aktual

| Area | Terbukti di repository | Belum tersedia / BLOCKED |
|---|---|---|
| Identitas WO | `work_orders.id` UUID dan `code` unik; child memakai `parent_work_order_id` | Tidak boleh dibuat identitas alternatif untuk rekomendasi |
| Lifecycle | `WorkOrderStatus::active()`; `SELESAI`, `SELESAI_DITERUSKAN`, `DIBATALKAN` terminal | Tidak boleh menganggap `SELESAI_DITERUSKAN` sebagai completion fisik |
| Team/work type | `WorkOrder::WORK_TYPES_BY_TEAM`: POSKO={APKUK,P0}, HARSUS={PEKERJAAN_KHUSUS}, ROW={RABAS,PANGKAS,TEBANG} | Bobot prioritas relatif antar team belum disahkan |
| POSKO ownership | `posko_id`, `FieldTeam.role`, `FieldTeam.posko_id`, POSKO aktif | — |
| Section/Penyulang | WO menyimpan `section_name`, `penyulang_id`; `SectionPoskoMap` menjadi sumber resmi untuk mapping section–POSKO | Mapping territory universal ROW/HARSUS belum ada |
| ROW/HARSUS ownership | Target dan penyulang divalidasi oleh creator; role team divalidasi | Tidak boleh menebak ownership dari nama wilayah, jarak, atau label target; hasil `OWNERSHIP_UNVERIFIED` |
| APKUK quota | `ApkukShiftQuota::TARGET_PER_SHIFT = 6` per POSKO/shift; carry-over yang sah diperlakukan khusus | Quota APKUK tidak boleh digeneralisasi ke ROW/HARSUS/P0 |
| ROW pilot | `RowDailyPreviewPlanner::DAILY_TARGET_PER_TEAM = 10` untuk pilot generator | Bukan kapasitas universal ML; ditampilkan sebagai policy/pilot source saja |
| Shift | `ShiftService` A/B/C dan `FieldTeamShiftAssignment` | Capacity per team/shift untuk seluruh lane belum tersedia |
| Roster POSKO | `PoskoCrewRotationService`: rotasi 4 crew; roster resmi mensyaratkan 8 personel aktif, 2 per crew | Roster/skill HARSUS/ROW dan effort per personel belum menjadi input universal |
| Approval | `InspectionFinding::DISETUJUI`, P0 approval, dan provenance child/source tersedia | Temuan PASILA/INSPEKSI tanpa WO resmi tidak masuk snapshot |
| Target conflict | `active_target_key` unik dan guard target; engine juga mendeteksi konflik antar snapshot | Konflik lintas sumber harus tetap BLOCKED |
| Workload | Dapat dihitung dari snapshot WO aktif yang memiliki `field_team_id` | Durasi/effort berbobot belum tersedia; workload unit = jumlah WO saja |

## 2. Canonical ownership contract

Implementasi: `CanonicalOwnershipContract`.

Identitas canonical adalah:

```text
WO UUID/code → team_type → field_team_id → (POSKO bila POSKO)
             → penyulang_id → section_name → target.active_target_key
```

Aturan:

1. `team.role` harus sama dengan `WO.team_type`.
2. POSKO hanya `VERIFIED` bila POSKO aktif, `WO.posko_id` dan `team.posko_id` ada serta sama.
3. ROW/HARSUS harus membawa bukti eksplisit `canonical_mapping_verified`,
   `team_scope_verified`, dan `territory_id` dari sumber resmi. Adapter saat ini
   tidak mengisi bukti tersebut sehingga hasilnya `UNVERIFIED`.
4. Section dan penyulang adalah evidence, bukan dasar untuk menebak ownership
   tim ROW/HARSUS.
5. Target harus mempunyai key yang valid. Target kosong/invalid atau key aktif
   konflik menghasilkan BLOCKED.

Reason code ownership:

| Code | Makna |
|---|---|
| `OWNERSHIP_UNVERIFIED` | Bukti mapping wilayah/team belum tersedia atau tidak lengkap |
| `OWNERSHIP_MISMATCH` | Bukti yang ada saling bertentangan |
| `TEAM_TYPE_MISMATCH` | Role team tidak cocok dengan jenis WO |

## 3. Data dictionary kontrak preview

| Field | Sumber | Tipe | Wajib | Makna/validasi | Tersedia sebelum scheduling | Leakage ML |
|---|---|---:|:---:|---|:---:|---|
| `id` | `work_orders.id` | UUID/string | Ya | Identitas immutable | Ya | Tidak |
| `code` | `work_orders.code` | string | Ya | Kode unik; tidak boleh diganti | Ya | Tidak |
| `team_type` | `work_orders.team_type` | enum string | Ya | Harus ada di `WORK_TYPES_BY_TEAM` | Ya | Tidak |
| `work_type` | `work_orders.work_type` | enum string | Ya | Harus legal untuk team | Ya | Tidak |
| `status` | `work_orders.status` | enum string | Ya | Hanya active status masuk antrean | Ya | Label masa depan jika memakai histori sesudah cutoff |
| `source` | `work_orders.source` | enum string | Ya | Provenance WO resmi | Ya | Hanya jika timestamp-safe |
| `source_provenance` | target/P0/inspection/parent | object | Ya | Finding bukan WO; parent-child tetap | Ya | Status approval masa depan leakage |
| `approval` | `InspectionFinding`, `P0Item` | object | Kondisional | INSPEKSI/P0 wajib sesuai workflow | Ya | Hasil review sesudah keputusan leakage |
| `posko_id` | `work_orders.posko_id` | UUID/null | Kondisional | Wajib untuk ownership POSKO | Ya | Tidak |
| `field_team_id` | `work_orders.field_team_id` | UUID/null | Kondisional | Team assignment existing; tidak diisi engine | Ya | Assignment masa depan leakage |
| `section_name` | `work_orders.section_name`/source | string/null | Opsional | Teks source; tidak cukup untuk ownership | Ya | Normalisasi harus timestamp-safe |
| `penyulang_id` | `work_orders.penyulang_id` | UUID/null | Kondisional | Penyulang aktif dan cocok target | Ya | Tidak |
| `target` | target tables | object | Ya | key/label/coordinate bila ada | Ya | Coordinate dari penyelesaian masa depan leakage |
| `active_target_key` | target tables | string/null | Ya untuk pekerjaan bertarget | Unique untuk target aktif | Ya | Tidak |
| `work_date` | `work_orders.work_date` | date | Ya | Tanggal kerja valid | Ya | Tidak |
| `shift_code` | `work_orders.shift_code` | A/B/C/null | Kondisional | Harus kode shift resmi bila ada | Ya | Tidak |
| `scheduled_start_at` | `work_orders` | datetime/null | Opsional | Jadwal existing | Ya | Jadwal aktual masa depan leakage |
| `due_at` | `work_orders.due_at` | datetime/null | Kondisional | Wajib bila workflow team mensyaratkan | Ya | Outcome setelah cutoff leakage |
| `parent_work_order_id` | `work_orders` | UUID/null | Opsional | Menjaga escalation chain | Ya | Child outcome masa depan leakage |
| `reschedule_pending` | `work_order_reschedules` | boolean | Ya | Pending approval tidak boleh dijadwalkan ulang | Ya | Jangan memakai review masa depan |
| `completion_report` | `work_order_reports` | object | Opsional | Report, GPS, occurred/received time | Hanya saat keputusan | Report setelah cutoff leakage |
| `physical_completion_proven` | status/report | boolean | Ya | `SELESAI_DITERUSKAN` selalu false | Ya | Target leakage jika dihitung dari hasil akhir |
| `active_workload` | snapshot WO aktif | integer/null | Derived | Jumlah WO aktif per team; bukan effort | Ya bila team ID lengkap | Jangan memakai WO masa depan |
| `capacity` | belum ada canonical universal source | object | Opsional | `KNOWN` hanya dengan sumber resmi | Belum umum | Kapasitas setelah periode label leakage |
| `audit` | status logs/audit logs | object | Opsional | Actor, timestamp, version | Ya bila dimuat | Review/decision sesudah cutoff leakage |

## 4. Constraint contract dan reason code

Engine yang ada tetap menjadi sumber eligibility. Preview menambahkan constraint
distribusi tanpa menyalin workflow controller:

- WO terminal tidak eligible scheduling aktif (`WO_TERMINAL`).
- Temuan tanpa WO resmi tidak diproses (`SOURCE_FINDING_NOT_WO`).
- Approval yang diwajibkan harus lulus (`SOURCE_NOT_APPROVED`, `APPROVAL_REQUIRED`).
- Team/work type, team active, dan scope harus cocok.
- Ownership harus terbukti (`OWNERSHIP_UNVERIFIED`/`OWNERSHIP_MISMATCH`).
- Target valid dan tidak konflik (`TARGET_REQUIRED`, `TARGET_INVALID`, `ACTIVE_TARGET_CONFLICT`).
- Parent/child, escalation, dan reschedule pending tidak boleh rusak.
- Shift, tanggal, due, dan dependency yang wajib harus tersedia.
- Tidak ada assignment final tanpa policy dan capacity yang disahkan.

Reason tambahan preview:

| Code | Kondisi |
|---|---|
| `CAPACITY_UNAVAILABLE` | Capacity tidak ada atau tidak match team/date/shift |
| `WORKLOAD_UNKNOWN` | Team ownership/assignment tidak cukup untuk menghitung workload |
| `SKILL_UNVERIFIED` | Skill required/team skill belum dibuktikan |
| `POLICY_UNDECIDED` | Kebijakan lane/distribusi belum disahkan |
| `PREVIEW_ONLY` | Operasi dibatasi ke read-only preview |

## 5. Priority lane

| Lane | Informasi yang boleh digunakan | Hasil saat ini |
|---|---|---|
| POSKO/P0 | Status, approval P0, POSKO/penyulang/section yang terbukti, due/shift/dependency | Eligibility saja; urutan relatif lintas lane `UNDECIDED_BUSINESS_PRIORITY` |
| POSKO/APKUK | Eligibility dan baseline existing b2.1: kebutuhan tersisa, tanggal laporan source, nomor tiang, UUID tie-break | Rank hanya di dalam lane APKUK |
| ROW | Eligibility, target, approval/provenance, due/shift bila ada | Tidak ada skor/bobot lintas tipe |
| HARSUS | Eligibility, target aset, approval/provenance, due/shift bila ada | Tidak ada skor/bobot lintas tipe |

Tidak ada global order atau bobot yang dibuat oleh ML-02A.

## 6. Capacity/priority input contract

Input preview menerima `team_id`, `team_type`, `work_date`, `shift_code`,
`due_at`, `existing_workload`, `capacity_units`, `effort_units`, `skill_codes`,
`travel_time`, `dependencies`, `sla`, dan `urgency` bila sumber resmi tersedia.

`capacity_status=KNOWN` hanya sah bila ada sumber, timestamp, unit, dan aturan
perhitungan. Tanpa itu statusnya `UNKNOWN` dan reason `CAPACITY_UNAVAILABLE`;
kode tidak menetapkan angka default.

`ApkukShiftQuota::TARGET_PER_SHIFT=6` boleh dipakai hanya oleh aturan APKUK
existing. `RowDailyPreviewPlanner::DAILY_TARGET_PER_TEAM=10` tetap berlabel
pilot, bukan kapasitas universal. P0 tidak memakai kuota APKUK.

## 7. Pure allocation preview

Implementasi: `WorkOrderAllocationPreview`.

Input minimal:

```text
mode=PREVIEW_ONLY, write_intent=false
snapshot_version, planning_cutoff_at
work_orders[], eligibility{}
teams[], capacities[], policies{}
```

Output:

```text
status: COMPLETE|PARTIAL|BLOCKED
items[]: lane, eligibility, allocation_status, reason_codes,
         workload, capacity, proposed_team_id=null, proposed_shift_code=null
global_order: null
preview_fingerprint, computed_at, write_effects=[], read_only=true
```

Preview menghitung workload yang dapat dibuktikan sebagai jumlah WO aktif per
`field_team_id`. Ia tidak menghitung effort tanpa label effort, tidak memilih
team baru, tidak memindahkan assignment, dan tidak menulis database.

## 8. Web Admin performance

`PriorityWorkOrderDashboardService` sekarang:

1. tetap mengevaluasi seluruh dataset hasil filter sehingga summary tidak berasal
   dari satu halaman;
2. melakukan eager-load per chunk (`SNAPSHOT_CHUNK_SIZE=200`);
3. menyimpan snapshot array, bukan seluruh graph Eloquent, untuk evaluasi global;
4. hanya memuat ulang model Eloquent untuk item di halaman aktif;
5. mempertahankan filter, ordering lane, rank APKUK, dan pagination.

Ini adalah optimasi memory/query shape yang tidak mengubah semantik eligibility.

## 9. Decision blockers sebelum allocation/ML-02B

Belum sah untuk eksekusi:

- prioritas P0 relatif terhadap lane lain;
- SLA, urgency, safety threshold dan toleransi overdue;
- kapasitas per team/shift, effort/durasi dan skill;
- canonical territory ROW/HARSUS dan aturan perpindahan wilayah;
- dependency graph yang wajib;
- kebijakan pemerataan beban;
- kewenangan override Admin dan audit approval;
- dataset historis lokal non-production yang versioned untuk supervised ML.

Rekomendasi awal **USULAN**, bukan aturan resmi: tetapkan hard constraints dan
lane policy lebih dulu, kemudian lakukan shadow preview pada data non-production
selama minimal satu periode operasional sebelum model ML atau optimizer diberi
hak rekomendasi yang lebih luas.

## 10. Rencana batch berikutnya

WEB-02: sumber capacity/roster read-only, mapping territory resmi ROW/HARSUS,
filter tanggal/shift, panel workload dan decision log tanpa mutation.

ML-02B: setelah keputusan bisnis 1–8 disahkan, bentuk snapshot historis cutoff,
label candidate, leakage audit, split waktu, baseline per lane, dan evaluasi
offline. Jika data historis versioned tidak tersedia, status tetap BLOCKED.
