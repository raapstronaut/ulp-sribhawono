# ML-01A — Kontrak Data Prioritas dan Distribusi Seluruh Work Order

Tanggal: 2026-12-05
Status: KONTRAK TEKNIS READ-ONLY / BELUM MENJADI KEBIJAKAN PRIORITAS LINTAS JENIS
Ruang lingkup: Web Admin Laravel, P0/POSKO, APKUK, ROW, HARSUS, tindak lanjut PASILA, dan tindak lanjut INSPEKSI.

## 1. Tujuan dan status

Dokumen ini menerjemahkan audit pada docs/ML_01_CROSS_WO_PRIORITY_DISTRIBUTION_AUDIT.md menjadi kontrak data yang dapat dipakai ML-02. Kontrak ini:

- mempertahankan WorkOrder sebagai source of truth untuk identity, status, assignment, approval, dan lifecycle;
- membedakan temuan/proposal dari WO yang benar-benar diterbitkan;
- mengunci hard constraint yang sudah terbukti di kode;
- memisahkan lane pekerjaan sebelum ranking;
- tidak membuat bobot urgency atau prioritas lintas jenis secara sepihak;
- tidak memberi kewenangan kepada mesin preview untuk membuat, mengubah, mengesahkan, mengeskalasi, atau menjadwalkan ulang WO.

Label normatif:

- TERBUKTI: ditemukan di model, migration, service, guard, atau workflow yang diaudit.
- KONTRAK: bentuk data/validasi wajib bagi mesin preview, meskipun implementasinya belum ada.
- GAP: belum ada bukti universal di kode; harus ditutup dengan keputusan bisnis atau implementasi terpisah.
- BLOCKED: mesin tidak boleh mengeluarkan rekomendasi eksekusi karena aturan/data wajib belum tersedia.
- UNDECIDED_BUSINESS_PRIORITY: lane dapat ditampilkan, tetapi urutannya belum sah ditentukan.

## 2. Prinsip domain lintas-WO

### 2.1 Definisi objek

| Objek | Arti | Boleh masuk antrean aktif? |
|---|---|---|
| Temuan PASILA | Event/temuan patroli yang belum tentu menjadi pekerjaan | Tidak |
| Temuan INSPEKSI | Temuan dengan status MENUNGGU_VALIDASI, DISETUJUI, atau DITOLAK | Tidak, sampai dibuat menjadi WO yang sah |
| P0Item | Usulan/keputusan P0 yang menghubungkan source dan WO | Hanya WO P0 yang sudah diterbitkan dan aktif |
| WorkOrder | Instruksi kerja resmi dengan code, tim, jenis, status, target, dan workflow | Ya jika status non-terminal dan hard constraint lulus |
| Target WO | Snapshot target yang melekat pada WO | Bukan WO tersendiri; dipakai untuk conflict guard |
| Report | Bukti pelaksanaan dan proses verifikasi | Tidak mengubah status tanpa workflow review |
| Recommendation preview | Saran read-only berversi | Tidak menjadi source of truth dan tidak menjalankan action |

### 2.2 Rantai provenance wajib

source event/finding → proposal/approval → WorkOrder → target snapshot/location → report/review → status log/audit.

Temuan PASILA/INSPEKSI yang belum approved, P0Item MENUNGGU_ACC, dan proposal sistem tidak boleh diperlakukan sebagai active WO. Setiap record preview harus dapat menampilkan rantai ini atau menyatakan data belum lengkap.

### 2.3 Identitas tidak berubah

- Internal identity: work_orders.id UUID.
- Business identity: work_orders.code unik.
- P0Item, finding, target, report, escalation, issue, dan log mempertahankan foreign key asli.
- Lane, rank, score, assignment option, dan model recommendation tidak boleh menggantikan code/UUID, status, approval, atau target snapshot.
- Child escalation memiliki identity sendiri dan tidak mengubah identity parent.

## 3. Data dictionary

Wajib berarti wajib untuk canonical snapshot, bukan selalu wajib pada setiap tabel sumber. Pra-jadwal berarti tersedia dan dapat divalidasi sebelum keputusan penjadwalan. Leakage berarti risiko fitur menggunakan informasi setelah planning cutoff atau setelah outcome.

### 3.1 WorkOrder core dan identity

| Field kontrak | Sumber tabel/model | Tipe | Wajib | Makna bisnis dan validasi | Pra-jadwal | Leakage ML |
|---|---|---|---|---|---|---|
| wo_id | work_orders.id / WorkOrder | UUID | Ya | Identity internal immutable; FK turunan konsisten | Ya | Jangan gunakan sebagai sinyal ordinal |
| wo_code | work_orders.code | string <= 64, unique | Ya | Nomor WO yang tampil; unik dan tidak berubah | Ya | Dapat memuat pola waktu; treat as identifier |
| team_type | work_orders.team_type / WorkOrder constants | enum POSKO, HARSUS, ROW | Ya | Tim pemilik workflow; harus sesuai work_type dan scope | Ya | Kategori yang boleh dipakai |
| work_type | work_orders.work_type | enum APKUK, P0, PEKERJAAN_KHUSUS, RABAS, PANGKAS, TEBANG | Ya | Jenis pekerjaan resmi; mapping team wajib lulus | Ya | Kategori, bukan bobot lintas jenis |
| source | work_orders.source | enum ADMIN_MANUAL, SYSTEM, ESCALATION | Ya | Cara WO diterbitkan; bukan finding source lengkap | Ya | Proxy proses, bukan urgency |
| status | work_orders.status / WorkOrderStatus | enum | Ya | Lifecycle resmi; hanya transition map yang sah | Ya | Hanya nilai pada cutoff |
| generation_run_id | work_orders.generation_run_id / ApkukGenerationRun | UUID nullable | Opsional | Referensi proses generator; generator dibatasi local/testing | Ya bila ada | Jangan gunakan hasil run masa depan |
| created_by_user_id | work_orders.created_by_user_id / User | integer nullable | Opsional | Actor penerbitan; tetap audit | Ya bila ada | Risiko proxy actor; audit-only kecuali policy |
| created_at, updated_at | timestamps | datetime | Ya untuk snapshot | Waktu record dan freshness | Ya | updated_at setelah cutoff leakage |
| notes | work_orders.notes | text nullable | Opsional | Catatan instruksi; perlu redaksi sebelum ML | Ya bila ada | Catatan pasca-pelaksanaan leakage |

### 3.2 Scope, owner, dan lokasi

| Field kontrak | Sumber tabel/model | Tipe | Wajib | Makna bisnis dan validasi | Pra-jadwal | Leakage ML |
|---|---|---|---|---|---|---|
| posko_id | work_orders.posko_id / Posko | UUID nullable | Bersyarat | Wajib untuk scope POSKO dan P0; APKUK sama dengan Posko aktif | Ya | Kategori wilayah |
| field_team_id | work_orders.field_team_id / FieldTeam | UUID nullable | Bersyarat | Tim lapangan; aktif, role cocok, dan scope terlihat | Ya | Status aktif pada cutoff |
| penyulang_id | work_orders.penyulang_id / Penyulang | UUID nullable | Bersyarat | Feeder; P0 mewarisi source terverifikasi; FK valid | Ya | Kategori wilayah |
| section_name | work_orders.section_name | string nullable | Bersyarat | Section snapshot; P0 berasal dari mapping source | Ya | Nilai pada cutoff |
| location target | work_order_location_targets | relation one-to-one | Wajib HARSUS/ROW dan target non-APKUK | Snapshot lokasi/asset; tidak berubah karena source sync | Ya | Aman jika cutoff |
| target_type | location_targets.target_type | enum KEYPOINT, VEGETASI, WORK_ORDER, INSPEKSI, PASILA | Bersyarat | Menentukan validasi target | Ya | Kategori |
| target_key | location_targets.target_key | string <= 191 | Bersyarat | Kunci conflict; vegetasi gunakan ID POHON bila ada | Ya | Boleh sebagai key, bukan outcome |
| source_ref | location_targets.source_ref | string <= 64 | Bersyarat | Referensi source snapshot | Ya | Bukan sinyal prioritas |
| active_target_key | APKUK/location target | string nullable, unique while active | Bersyarat | Mencegah duplikasi; null setelah terminal | Ya | Nilai cutoff |
| label, asset_type | target table | string | Bersyarat | Label dan tipe aset; tidak kosong bila diwajibkan | Ya | Teks perlu review |
| penyulang_source, section_source | location target | string nullable | Opsional | Lokasi source sebelum snapshot WO | Ya bila ada | Pisahkan dari master kini |
| latitude, longitude | target/source finding | decimal(10,7) nullable | Bersyarat | Range dan pasangan koordinat valid | Ya | Route/coverage, jangan lokasi report masa depan |
| target_snapshot | APKUK/location target.snapshot | JSON nullable | Bersyarat | Nilai saat WO dibuat; immutable secara semantik | Ya | Aman jika cutoff |

### 3.3 Jadwal, shift, dan due

| Field kontrak | Sumber tabel/model | Tipe | Wajib | Makna bisnis dan validasi | Pra-jadwal | Leakage ML |
|---|---|---|---|---|---|---|
| work_date | work_orders.work_date | date | Ya untuk scheduled WO | Tanggal operasional; preview tidak mengubah | Ya | Nilai cutoff |
| shift_code | work_orders.shift_code / WorkSchedule | enum A, B, C nullable | Bersyarat | A 08:00–16:00, B 16:00–00:00, C 00:00–08:00 WIB; C memakai operational date sebelumnya | Ya | Fitur kategori |
| scheduled_start_at | work_orders.scheduled_start_at | datetime nullable | Opsional | Start yang diputuskan workflow | Ya bila ada | Perubahan setelah cutoff leakage |
| due_at | work_orders.due_at | datetime nullable | Opsional | Deadline yang ditetapkan; overdue dari due_at | Ya bila ada | Slack cutoff boleh; actual completion dilarang |
| planning_cutoff_at | kontrak snapshot | datetime | Ya | Batas observasi fitur | Ya | Wajib pencegah leakage |
| reschedule status | work_order_reschedules | enum MENUNGGU_ACC, DISETUJUI, DITOLAK | Opsional | Pending tidak mengubah jadwal resmi | Ya | Review setelah cutoff leakage |
| reschedule reason_code/note | reschedules | string/text | Wajib bila ada | Alasan resmi dan catatan; ReferenceCode valid sesuai role | Ya bila pending | Review decision leakage |
| proposed date/shift | reschedules | date/enum nullable | Wajib bila pending | Usulan, bukan schedule aktif | Ya | Jangan mengganti schedule sebelum ACC |

### 3.4 Provenance source dan approval

| Field kontrak | Sumber tabel/model | Tipe | Wajib | Makna bisnis dan validasi | Pra-jadwal | Leakage ML |
|---|---|---|---|---|---|---|
| pasila_session_id | pasila_sessions / PasilaSession | UUID nullable | Bersyarat P0/PASILA | Konteks patroli, Posko, shift, Section | Ya bila source PASILA | Metadata cutoff |
| pasila_finding_id | pasila_findings / PasilaFinding | UUID nullable | Bersyarat | Temuan PASILA; belum otomatis WO | Ya bila ada | Review sesudah cutoff leakage |
| inspection_id | inspections / Inspection | UUID nullable | Bersyarat INSPEKSI | Kunjungan dan visited_at | Ya bila ada | Hasil pasca-cutoff leakage |
| inspection_finding_id | inspection_findings / InspectionFinding | UUID nullable | Bersyarat | Finding setelah validasi untuk routing | Ya bila ada | Status final masa depan leakage |
| source_type | P0Item.source_type | enum PASILA_FINDING, INSPECTION_FINDING | Bersyarat P0 | Asal P0; cocok dengan FK | Ya | Kategori |
| source_snapshot | P0Item.source_snapshot | JSON | Bersyarat P0 | Snapshot source terverifikasi | Ya | Aman jika versioned cutoff |
| validation_status | InspectionFinding.validation_status | enum MENUNGGU_VALIDASI, DISETUJUI, DITOLAK | Bersyarat finding | Hanya DISETUJUI boleh dirouting | Ya | Final status setelah cutoff leakage |
| approval_stage | P0Item.approval_status / stage | enum | Bersyarat P0 | MENUNGGU_ACC bukan WO; DISETUJUI membuka penerbitan | Ya | Approval masa depan leakage |
| replacement_state | P0Item.replacement_status/stage | enum | Bersyarat P0 | Rejection dengan replacement bukan completion | Ya | Future replacement leakage |
| follow_up_work_order_id | InspectionFinding.follow_up_work_order_id | UUID nullable unique | Opsional | Satu finding maksimal satu follow-up WO | Ya | Link setelah cutoff leakage |
| work_order_id pada P0Item | P0Item.work_order_id | UUID nullable | Opsional | Link P0Item ke WO yang sudah diterbitkan | Ya | Link setelah cutoff leakage |

### 3.5 Target APKUK dan kebutuhan

| Field kontrak | Sumber tabel/model | Tipe | Wajib | Makna bisnis dan validasi | Pra-jadwal | Leakage ML |
|---|---|---|---|---|---|---|
| apkuk_id | work_order_apkuk_targets.apkuk_id | integer nullable | Bersyarat | Referensi APKUK; nullable untuk INSPEKSI khusus | Ya | Source reference |
| no_tiang | target/source APKUK | string/int nullable | Ya untuk APKUK | Target tiang valid dan konsisten penyulang | Ya | Identifier, bukan ordinal |
| source_report_date | APKUK target snapshot | date nullable | Bersyarat | Tanggal laporan source untuk baseline | Ya | Hanya laporan cutoff |
| source_report_status | APKUK target snapshot | enum/string nullable | Bersyarat | Status dan freshness source | Ya | Future status leakage |
| kebutuhan quantity | target snapshot | numeric nullable | Ya untuk candidate | Kurang BH/remaining positif dan valid | Ya | Fitur baseline |
| installed/remaining quantity | target/report | numeric nullable | Opsional pra-jadwal; wajib sesuai report | Progress fisik; setelah cutoff bukan feature | Kadang | Outcome leakage |
| candidate reason | ApkukCandidateService | enum/string | Ya untuk preview APKUK | Alasan eligible/rejected candidate | Ya | Bukan label outcome |

### 3.6 Execution, completion, verification

| Field kontrak | Sumber tabel/model | Tipe | Wajib | Makna bisnis dan validasi | Pra-jadwal | Leakage ML |
|---|---|---|---|---|---|---|
| report_id | work_order_reports.id | UUID | Opsional | Bukti laporan pekerjaan | Tidak selalu | ID bukan fitur |
| report_type | reports.report_type | enum/string | Bersyarat report | Jenis laporan yang dikenal workflow | Tidak | Post-outcome |
| verification_status | reports.verification_status | enum | Bersyarat report | Pending/approved/rejected sesuai review service | Tidak | Outcome leakage |
| occurred_at, received_at | reports | datetime nullable | Opsional | Pelaksanaan dan penerimaan | Tidak | Durasi/outcome |
| report location/GPS | reports | decimal | Opsional | Bukti lokasi report | Tidak | Post-cutoff leakage |
| report installed/remaining | reports | numeric | Bersyarat APKUK | Progress fisik terverifikasi | Tidak | Label/outcome |
| verified_by/time/note | reports | user/datetime/text | Opsional | Approval Admin | Tidak | Leakage |
| started_at | work_orders.started_at | datetime nullable | Opsional | Actual execution start | Tidak bila belum terjadi | Outcome |
| completed_at | work_orders.completed_at | datetime nullable | Opsional | Completion workflow; bukan selalu physical completion | Tidak | Label only |
| cancelled_at/by/reason | work_orders | datetime/user/text | Opsional | Pembatalan sah; P0 cancellation diblokir | Tidak untuk active snapshot | Future outcome |

### 3.7 Parent-child, escalation, issue, audit

| Field kontrak | Sumber tabel/model | Tipe | Wajib | Makna bisnis dan validasi | Pra-jadwal | Leakage ML |
|---|---|---|---|---|---|---|
| parent_work_order_id | work_orders.parent_work_order_id | UUID nullable | Opsional | Induk child escalation; FK restrict | Ya | Dependency, bukan child outcome |
| escalation_id | work_escalations.id | UUID | Opsional | Permintaan limpahan terkait parent | Ya bila ada | Status final leakage |
| target team/work type escalation | work_escalations | enum | Wajib bila ada | Harus cocok WORK_TYPES_BY_TEAM | Ya | Policy/approval only |
| escalation status/reason/note | work_escalations | enum/string/text | Wajib bila ada | MENUNGGU_ACC belum membuat child; ACC membuat child atomik | Ya | Final review leakage |
| child_work_order_id | work_escalations.child_work_order_id | UUID nullable unique | Opsional | Diisi ketika ACC berhasil | Ya bila sudah ada | Child creation after cutoff leakage |
| issue_id | work_order_issues.id | UUID | Opsional | Kendala pelaksanaan | Ya bila sudah dilaporkan | Post-start leakage |
| issue type/status/action | work_order_issues | enum/string | Wajib bila issue | Issue tidak otomatis mengubah status; action memakai workflow | Kadang | Future resolution leakage |
| status log | work_order_status_logs | row/event JSON | Ya untuk audit | Transition actor, from/to, reason, payload | Ya sampai cutoff | Event setelah cutoff leakage |
| audit log | audit_logs | row/event JSON | Opsional | Keputusan Admin/master data, before/after/reason | Ya sampai cutoff | Event setelah cutoff leakage |
| client_request_id | report/reschedule/escalation/issue | string unique nullable | Opsional | Idempotency, bukan identity WO | Ya | Bukan signal |
| data_availability | kontrak | enum COMPLETE, PARTIAL, MISSING, STALE, CONFLICT | Ya | Kesiapan field/snapshot | Ya | Metadata quality |

## 4. Matriks provenance per domain

| Domain | Source event/finding | Gate menjadi WO | WO resmi | Target snapshot | Aktif untuk preview | Catatan |
|---|---|---|---|---|---|---|
| POSKO/P0 | PASILA finding atau INSPEKSI tervalidasi | ACC P0 atau create manual Admin | POSKO/P0 | Posko, Penyulang, Section, lokasi source | Non-terminal P0 | P0 tidak dibatalkan; diteruskan bukan physical completion |
| POSKO/APKUK | APKUK aktif/terbaru atau INSPEKSI DISETUJUI | Candidate guard + penerbitan | POSKO/PEMASANGAN_APKUK | work_order_apkuk_targets | Non-terminal APKUK | Baseline b2.1 hanya APKUK |
| ROW | Vegetasi source/staging atau INSPEKSI DISETUJUI | Target vegetasi + creator | ROW/RABAS, PANGKAS, TEBANG | location target VEGETASI | Non-terminal ROW | ID POHON bila tersedia |
| HARSUS | Keypoint atau INSPEKSI DISETUJUI | Keypoint + creator | HARSUS/PEKERJAAN_KHUSUS | location target KEYPOINT | Non-terminal HARSUS | Territory ownership universal masih GAP |
| PASILA | Session, finding, nil report, personnel/media | Tidak langsung; finding dapat source P0 | Bukan jenis WO | Hanya downstream WO | Tidak ada PASILA active WO | Temuan belum approved bukan pekerjaan |
| INSPEKSI | Inspection dan inspection_finding | validation DISETUJUI + routing | Downstream sesuai team type | INSPEKSI/PASILA/KEYPOINT/VEGETASI | Tidak ada INSPEKSI active WO | MENUNGGU_VALIDASI/DITOLAK bukan active WO |

## 5. Lifecycle dan semantics completion

### 5.1 Status resmi

Status WorkOrderStatus:

- DITUGASKAN
- DIKERJAKAN
- MENUNGGU_VERIFIKASI
- RESCHEDULE_DIAJUKAN
- DIJADWALKAN_ULANG
- SELESAI
- SELESAI_DITERUSKAN
- DIBATALKAN

Status terminal adalah SELESAI, SELESAI_DITERUSKAN, dan DIBATALKAN. Status aktif adalah semua status non-terminal. Preview wajib memakai equivalent scopeActive, bukan daftar status buatan.

### 5.2 Completion

- SELESAI adalah completion workflow setelah report/review sesuai alur.
- SELESAI_DITERUSKAN berarti parent selesai secara workflow karena child diterbitkan; bukan bukti pekerjaan fisik parent selesai.
- Untuk P0, replacement ditolak atau limpahan bukan physical completion.
- Report approved, installed/remaining, dan bukti lapangan adalah evidence terpisah dari lifecycle status.
- Tidak ada inferensi completion lintas tipe sebelum definisi bisnis per jenis disahkan.

### 5.3 Reschedule, issue, escalation

- Reschedule pending adalah proposal; schedule resmi tetap schedule sebelum ACC.
- Hanya approval workflow yang mengubah work_date/shift/scheduled_start_at/due_at.
- Issue resolution tidak otomatis mengubah status.
- Escalation ACC membuat child secara atomik dan menandai parent SELESAI_DITERUSKAN; preview hanya menampilkan hubungan/potensi.
- Terminal WO tidak eligible untuk reschedule atau assignment baru.

## 6. Constraint contract dan reason code

Reason code berikut adalah namespace kontrak ML-02. PROVEN mengikuti kode/aturan yang terlihat. GAP/POLICY menandai aturan yang harus ditutup sebelum rekomendasi tertentu aktif.

| Reason code | Kategori | Status | Kondisi |
|---|---|---|---|
| WO_TERMINAL | eligibility | PROVEN | status SELESAI, SELESAI_DITERUSKAN, atau DIBATALKAN |
| WO_STATUS_UNKNOWN | eligibility | PROVEN | status tidak dikenali enum |
| WO_NOT_ACTIVE_SCOPE | eligibility | PROVEN | tidak masuk scopeActive pada cutoff |
| APPROVAL_REQUIRED | provenance | PROVEN | approval wajib belum diberikan |
| SOURCE_FINDING_NOT_WO | provenance | PROVEN | source PASILA/INSPEKSI belum menghasilkan WO |
| SOURCE_NOT_APPROVED | provenance | PROVEN | validation atau P0 approval belum DISETUJUI |
| SOURCE_CONFLICT | provenance | PROVEN | source link dan snapshot tidak konsisten |
| TEAM_TYPE_MISMATCH | authority | PROVEN | team_type tidak mengizinkan work_type |
| TEAM_INACTIVE | authority | PROVEN | field team tidak aktif pada cutoff |
| TEAM_SCOPE_MISMATCH | authority | PROVEN | role/team scope tidak cocok |
| POSKO_SCOPE_MISMATCH | authority | PROVEN | team/WO Posko berbeda atau mapping gagal |
| OWNERSHIP_UNVERIFIED | authority | GAP | ownership HARSUS/ROW belum canonical |
| OWNERSHIP_MISMATCH | authority | CONTRACT | target/Posko/Penyulang/Section bukan scope team |
| TARGET_REQUIRED | target | PROVEN | target wajib tidak ada |
| TARGET_INVALID | target | PROVEN | target/keypoint/vegetasi/no_tiang/koordinat invalid |
| ACTIVE_TARGET_CONFLICT | target | PROVEN | active_target_key sudah dipakai WO aktif |
| ACTIVE_SOURCE_CONFLICT | provenance | PROVEN | source aktif unik sudah dipakai |
| DUPLICATE_FOLLOW_UP | provenance | PROVEN | finding sudah punya follow_up_work_order_id |
| PARENT_INVALID | dependency | CONTRACT | parent tidak active/valid untuk child |
| DEPENDENCY_UNSATISFIED | dependency | GAP | predecessor/dependency belum selesai |
| ESCALATION_PENDING_APPROVAL | dependency | PROVEN | escalation masih MENUNGGU_ACC |
| RESCHEDULE_PENDING_APPROVAL | schedule | PROVEN | reschedule belum disetujui |
| SHIFT_INVALID | schedule | PROVEN | shift bukan A/B/C atau operational date salah |
| DATE_INVALID | schedule | CONTRACT | work_date/start tidak konsisten |
| DUE_MISSING | schedule | GAP | due_at diwajibkan policy tetapi belum ada |
| DUE_INVALID | schedule | CONTRACT | due_at sebelum schedule atau timezone salah |
| CAPACITY_UNAVAILABLE | distribution | GAP | kapasitas team/shift tidak ada/tidak cukup |
| SKILL_UNVERIFIED | distribution | GAP | skill/personel minimum belum terbukti |
| POLICY_UNDECIDED | policy | GAP | aturan lintas tipe belum disahkan |
| UNDECIDED_BUSINESS_PRIORITY | policy | GAP | lane eligible tetapi belum punya ranking sah |
| DATA_INCOMPLETE | data quality | CONTRACT | field wajib lane/assignment hilang |
| DATA_STALE | data quality | CONTRACT | snapshot melewati freshness policy |
| DATA_CONFLICT | data quality | CONTRACT | source canonical memberi nilai berbeda |
| WORKFLOW_LOCKED | safety | PROVEN | operasi harus lewat service/approval |
| PREVIEW_ONLY | safety | PROVEN | request/output read-only |

### 6.1 Urutan evaluasi eligibility

1. Validasi snapshot version, planning_cutoff_at, timezone, dan data availability.
2. Ambil WorkOrder resmi; exclude source finding/proposal tanpa WO.
3. Exclude terminal dan status tidak dikenal.
4. Validasi source approval/provenance.
5. Validasi team_type, work_type, active team, role, dan Posko scope.
6. Validasi ownership target/territory.
7. Validasi target required, active target conflict, dan active source conflict.
8. Validasi parent-child, escalation, dependency, dan pending reschedule.
9. Validasi schedule/due/shift.
10. Tandai data incomplete/stale/conflict.
11. Setelah hard gate lulus, masukkan ke lane.
12. Ranking memakai aturan lane yang sah; jika belum ada, keluarkan UNDECIDED_BUSINESS_PRIORITY.

Satu item dapat memiliki beberapa reason code. eligible=false berarti tidak boleh diberi assignment recommendation. eligible=true berarti lolos hard gate, bukan persetujuan Admin.

## 7. Priority lane contract

Lane adalah partition, bukan bobot gabungan. Tidak ada global score dalam ML-01A.

| Lane | Eligibility minimum | Informasi yang boleh dipakai sekarang | Aturan saat ini | Fallback |
|---|---|---|---|---|
| POSKO / P0 | P0 resmi, approval/source valid, Posko/Penyulang/Section valid, non-terminal | due_at/work_date/shift dan umur sebagai context; source approval dan replacement sebagai gate | Belum ada aturan relatif P0 terhadap lane lain; P0 tidak punya quota per shift saat ini | UNDECIDED_BUSINESS_PRIORITY |
| POSKO / APKUK | Candidate valid, target valid, active target tidak conflict, team Posko aktif, non-terminal | kurang_bh desc, source report date asc, no_tiang, ID | Baseline b2.1 KEBUTUHAN_TERTUA; bukan ML | DATA_INCOMPLETE bila tie/data invalid |
| ROW | Mapping valid, vegetation target valid, active target tidak conflict, non-terminal | target, work_date, due_at, source, ownership yang terbukti | Belum ada baseline priority universal | UNDECIDED_BUSINESS_PRIORITY |
| HARSUS | Mapping valid, Keypoint target valid, active target tidak conflict, non-terminal | target, work_date, due_at, source, ownership yang terbukti | Belum ada baseline priority universal | UNDECIDED_BUSINESS_PRIORITY |

Catatan:

- APKUK b2.1 hanya berlaku pada candidate APKUK yang eligible; tidak memberi urutan ROW/HARSUS/P0.
- due_at/overdue tidak boleh menjadi bobot lintas tipe tanpa keputusan SLA.
- P0 tidak otomatis paling tinggi dari lane lain sampai DEC-ML01A-001 disahkan.
- POSKO/P0 dan POSKO/APKUK tetap lane terpisah.
- Urutan gabungan lintas lane harus BLOCKED atau tetap ditampilkan per lane.

## 8. Decision register sebelum ML-02

Semua baris adalah keputusan bisnis, bukan aturan resmi. USULAN hanya rekomendasi awal untuk disahkan atau ditolak.

| ID | Keputusan | Opsi | Konsekuensi | USULAN awal | Pihak pengesah |
|---|---|---|---|---|---|
| DEC-ML01A-001 | P0 relatif terhadap lane lain | A selalu pertama; B tier keselamatan/SLA; C Admin tiap kasus | A dapat mengabaikan SLA lain; B perlu tier; C tidak reproducible | USULAN: B, definisikan tier resmi tanpa global score tersembunyi | Manajer ULP/Operasi dan pemilik keselamatan |
| DEC-ML01A-002 | Urgency dan keselamatan | A severity code; B due-only; C catatan bebas | A auditabel; B tidak menangkap risiko; C sulit dievaluasi | USULAN: A, kode referensi wajib per source/work type | Pemilik Operasi/K3 |
| DEC-ML01A-003 | SLA dan toleransi | A due per WO; B SLA per lane; C tanpa SLA | A fleksibel; B konsisten; C late-risk tidak terdefinisi | USULAN: B dengan due, grace period, timezone WIB | Pemilik layanan/Operasi |
| DEC-ML01A-004 | Kapasitas team per shift | A jam/personel; B quota task; C tidak dipakai | A mendukung effort; B kasar; C tidak aman | USULAN: A, ledger kapasitas team/shift/skill | Operasi, supervisor, Admin |
| DEC-ML01A-005 | Effort dan durasi | A standard band; B histori; C input bebas | A cepat; B perlu histori; C tidak konsisten | USULAN: A lebih dulu, lalu histori; ML setelah label matang | Pemilik proses tiap type |
| DEC-ML01A-006 | Perpindahan wilayah | A dilarang; B ACC eksplisit; C otomatis capacity | A aman; B auditabel; C risiko kewenangan | USULAN: B dengan ownership override dan reason | Manajer ULP/Operasi |
| DEC-ML01A-007 | Dependency | A parent-child saja; B predecessor umum; C tidak dimodelkan | A terbatas; B perlu catalog; C risiko urutan | USULAN: A sekarang, perluas setelah catalog disahkan | Pemilik proses/supervisor |
| DEC-ML01A-008 | Pemerataan beban | A hard equalization; B soft objective; C tidak dipakai | A bisa melanggar urgency; B fleksibel; C timpang | USULAN: B setelah hard constraint dan priority | Operasi/supervisor |
| DEC-ML01A-009 | Admin override | A tidak boleh; B wajib alasan; C bebas | A kaku; B auditabel; C hilang explainability | USULAN: B dengan reason, actor, timestamp, diff | Manajer ULP/Administrator |
| DEC-ML01A-010 | Physical completion | A status SELESAI; B report verified per type; C evidence + close rule | A terlalu umum; B auditabel; C kuat namun berat | USULAN: B sebelum label ML | Pemilik proses tiap type |
| DEC-ML01A-011 | Freshness snapshot | A same-day; B TTL per source; C tanpa TTL | A mudah; B sesuai source; C stale risk | USULAN: B dengan TTL dan fail-closed | Data owner/Admin |
| DEC-ML01A-012 | Data kurang lengkap | A exclude; B warning; C inferensi | A aman; B transparan; C risiko palsu | USULAN: B untuk display, exclude assignment | Data owner/Operasi |

Sebelum ML-02 mengeluarkan urutan cross-lane atau distribusi team/shift, minimal DEC-ML01A-001 sampai DEC-ML01A-009 harus DISETUJUI. Usulan tidak menjadi aturan hanya karena tertulis.

## 9. Kontrak input ML-02 preview

### 9.1 Request envelope

| Field | Tipe | Wajib | Aturan |
|---|---|---|---|
| preview_request_id | UUID/string unique | Ya | Idempotent untuk preview; bukan WO identity |
| mode | enum PREVIEW_ONLY | Ya | Nilai lain ditolak |
| planning_cutoff_at | datetime | Ya | Semua fitur tersedia pada cutoff |
| snapshot_version | string | Ya | Hash/version input immutable selama run |
| policy_version | string | Ya | Policy harus DISETUJUI; jika absent BLOCKED |
| baseline_version | string | Ya per lane | APKUK b2.1; null + BLOCKED jika lane belum punya rule |
| model_version | string nullable | Opsional | Hanya model yang telah disahkan |
| scope | JSON | Ya | Filter team/type/Posko/Penyulang/Section/shift |
| request_actor | user/team context | Ya | Authorization/read scope |
| write_intent | boolean false | Ya | Selain false ditolak PREVIEW_ONLY |

### 9.2 Snapshot input

Input harus read-only dan berversi:

1. work_orders: identity, team/type/source/status, scope, target, parent, schedule, due, reschedule, provenance, data availability.
2. provenance: PASILA session/finding, P0Item, INSPEKSI/finding, approval/validation, follow-up, source snapshot.
3. targets: APKUK/location target, target key, active key, source ref, coordinates, snapshot.
4. teams: field team, role, active, Posko/territory scope, personel/skill jika sudah resmi.
5. territories: canonical ownership Posko/Penyulang/Section/target dan version; jika belum ada OWNERSHIP_UNVERIFIED.
6. schedules: date, shift A/B/C, operational date, assignment, pending reschedule.
7. capacities: team/shift capacity, unit, availability, skill, concurrency, source timestamp.
8. policies: approved priority/SLA/urgency/effort/transfer/dependency/balancing/override.
9. audit_context: status logs, approvals, review decisions, existing Admin decision.
10. data_quality: missing, stale, conflict, source version, freshness.

Finding/proposal tanpa WorkOrder boleh menjadi provenance context, tetapi wajib menghasilkan SOURCE_FINDING_NOT_WO dan tidak masuk active queue.

## 10. Kontrak output ML-02 preview

### 10.1 Output envelope

| Field | Tipe | Wajib | Makna |
|---|---|---|---|
| preview_run_id | UUID/string | Ya | Identity run preview, bukan WO |
| status | COMPLETE, PARTIAL, BLOCKED | Ya | BLOCKED jika policy/constraint wajib belum sah |
| mode | PREVIEW_ONLY | Ya | Bukti run tidak write |
| snapshot_version | string | Ya | Echo input |
| policy_version | string | Ya | Echo policy |
| baseline_version | string/null | Ya | Echo lane baseline |
| model_version | string/null | Ya | Null jika non-ML |
| computed_at | datetime | Ya | Timestamp run |
| expires_at | datetime/null | Opsional | TTL recommendation |
| scope | JSON | Ya | Scope hasil |
| write_effects | array | Ya | Harus kosong |
| blockers | array | Ya | Code + detail + field/source |

### 10.2 Item output

| Field | Tipe | Aturan |
|---|---|---|
| wo_id, wo_code | UUID/string | Echo identity source |
| lane | enum POSKO_P0, POSKO_APKUK, ROW, HARSUS, null | Null jika identity/provenance invalid |
| eligible | boolean | True hanya setelah hard constraints lulus |
| reason_codes | array | Stable code dengan urutan deterministik |
| data_availability | object | missing/stale/conflict dan source |
| existing_rank | integer/null | Rank existing rule bila ada |
| recommendation_rank | integer/null | Null bila undecided/blocked |
| recommendation_score | number/null | Null untuk baseline non-ML/cross-lane undecided |
| proposed_team | team id/null | Option only; tidak ditulis ke WO |
| proposed_shift/date | value/null | Option only; tidak mengubah schedule |
| explanation | object | Rule, source chain, pass/fail, baseline |
| admin_decision_comparison | object/null | Existing Admin decision vs preview tanpa mutation |
| as_of/cutoff | datetime | Echo cutoff |

### 10.3 Assignment/distribution preview

Jika DEC-ML01A-004 sampai DEC-ML01A-008 belum disahkan:

- tampilkan opsi yang memenuhi hard constraint yang sudah terbukti;
- jangan memilih team/shift final;
- beri CAPACITY_UNAVAILABLE, OWNERSHIP_UNVERIFIED, atau POLICY_UNDECIDED;
- status BLOCKED untuk keputusan yang membutuhkan capacity/territory/dependency policy;
- jangan membuat assignment record.

Jika seluruh policy tersedia, output tetap hanya allocation_preview dengan:

- satu active WO paling banyak satu option terpilih;
- team/work type/role/authority match;
- ownership/Posko/Penyulang/Section/target/shift valid;
- due/dependency/reschedule/approval hard constraints lulus;
- hard constraints terpisah dari soft objective;
- reason, objective breakdown, uncertainty, dan diff terhadap keputusan Admin.

## 11. Blocked semantics dan no-write invariant

Run harus BLOCKED paling tidak bila:

- snapshot version atau planning cutoff tidak ada;
- policy version belum menunjuk keputusan yang disahkan;
- lane tidak memiliki baseline tetapi diminta menghasilkan urutan gabungan;
- ownership HARSUS/ROW belum terbukti tetapi diminta distribusi;
- capacity/personnel/skill wajib belum tersedia;
- target/source approval/dependency/schedule wajib tidak lengkap;
- snapshot stale/conflict sehingga hard constraint tidak dapat dibuktikan;
- request memiliki write_intent atau mencoba action endpoint.

No-write invariant:

- tidak INSERT/UPDATE/DELETE WorkOrder, target, status, report, reschedule, escalation, issue, approval, audit decision, atau assignment;
- tidak memanggil generator penerbitan;
- tidak mengubah lifecycle/status/approval/identity;
- tidak menyimpan recommendation sebagai source of truth;
- tidak migration, seed, sync, scheduler, Neon/SPS/API eksternal;
- seluruh query read-only dan test terisolasi.

## 12. Pemeriksaan konsistensi terhadap implementasi

| Kontrak | Bukti implementasi | Hasil |
|---|---|---|
| Identity/status/terminal | backend/app/Models/WorkOrder.php, backend/app/Enums/WorkOrderStatus.php | SESUAI; gunakan enum dan scopeActive |
| Transition/terminal target release/log | backend/app/Services/WorkOrderLifecycleService.php | SESUAI; jangan bypass service |
| Team/work type mapping | WorkOrder::WORK_TYPES_BY_TEAM dan TeamWorkOrderCreator | SESUAI; territory universal HARSUS/ROW masih GAP |
| POSKO scope/team | FieldWorkScope, TeamWorkOrderCreator, P0Service | SESUAI pada workflow yang ada |
| APKUK candidate/baseline | ApkukCandidateService, BaselineCandidateRanking | SESUAI; b2.1 hanya APKUK |
| P0 approval/source/replacement | P0Item, Pasila/P0Service | SESUAI; proposal bukan WO |
| INSPEKSI follow-up gate | InspectionFinding, ApprovedFindingWorkOrderService, InspectionApkukWorkOrderService | SESUAI; validation DISETUJUI diperlukan |
| Target uniqueness | work_order_apkuk_targets, work_order_location_targets, RowPointConflictGuard | SESUAI untuk active key |
| Reschedule approval | WorkOrderReviewService, WorkOrderReschedule | SESUAI; pending tidak mengubah schedule |
| Escalation atomik | WorkEscalation, WorkOrderReviewService, TeamWorkOrderCreator | SESUAI; parent SELESAI_DITERUSKAN bukan physical completion |
| Issue semantics | WorkOrderIssue, WorkOrderReviewService | SESUAI; issue tidak mengubah status otomatis |
| Generator isolation | ApkukGeneratorGuard, RowPlanningReadOnlyPreview, RowAdminPlanDispatchPilot | SESUAI; preview wajib fail-closed |
| Read-only Admin recommendation | belum ada recommendation route/write-path | KONTRAK; ML-02 harus read-only |

Tidak ada kebutuhan mengubah lifecycle, authorization, generator guard, atau migration pada ML-01A.

## 13. Testing dan validasi aman

ML-01A tidak menambah unit test karena tidak ada source code/runtime contract yang diubah. Validasi batch ini:

- git status dibaca sebelum perubahan;
- audit ML-01 dibaca sebagai baseline;
- field/constraint dicocokkan dengan model, migration, service, dan guard di bagian 12;
- tidak menjalankan migration, seed, sync, scheduler, database production, Neon, SPS, atau API eksternal;
- tidak melatih model dan tidak memakai data simulasi sebagai histori.

Acceptance test untuk ML-02:

1. Finding INSPEKSI MENUNGGU_VALIDASI tidak muncul sebagai active WO.
2. P0Item MENUNGGU_ACC tidak muncul sebagai active WO.
3. WO SELESAI/SELESAI_DITERUSKAN/DIBATALKAN tidak masuk scheduling set.
4. P0 SELESAI_DITERUSKAN menunjukkan workflow completion dan physical completion unknown/not proven.
5. Duplicate active target menghasilkan ACTIVE_TARGET_CONFLICT.
6. Team/work type mismatch menghasilkan TEAM_TYPE_MISMATCH.
7. HARSUS/ROW tanpa proof ownership menghasilkan OWNERSHIP_UNVERIFIED dan BLOCKED jika assignment diminta.
8. APKUK eligible mengikuti b2.1 deterministically.
9. ROW/HARSUS/P0 tanpa policy ranking menghasilkan UNDECIDED_BUSINESS_PRIORITY.
10. Preview tidak mengubah row count, updated_at, status, target, assignment, approval, atau audit log pada DB terisolasi.

## 14. Blocker aktual

1. Belum ada keputusan sah tentang prioritas relatif P0 terhadap APKUK, ROW, dan HARSUS.
2. Belum ada taxonomy urgency/safety dan SLA/toleransi keterlambatan lintas tipe.
3. Belum ada canonical capacity per team/shift, personel minimum, skill, concurrency, dan attendance.
4. Belum ada standard effort/duration per work type; histori nonproduksi ber-versi untuk label belum tersedia.
5. Ownership wilayah canonical untuk HARSUS/ROW belum dibuktikan universal oleh creator/workflow.
6. Dependency umum selain parent-child escalation belum didefinisikan.
7. Kebijakan pemerataan beban dan transfer wilayah belum disahkan.
8. Format dan batas Admin override belum disahkan.
9. Definisi physical completion per work type belum seragam untuk label ML.
10. Snapshot lintas-WO lokal nonproduksi ber-versi belum tersedia; supervised ML tetap BLOCKED.

Bukan blocker ML-01A: tidak adanya model, migration, endpoint operasional, atau rekomendasi final. Batch ini memang hanya kontrak teknis.

## 15. File dibuat/diubah

Dibuat:

- docs/ML_PRIORITY_DATA_CONTRACT.md

Tidak diubah:

- source code Laravel, migration, route/controller/view/config;
- database produksi/lokal operasional;
- worktree pilot;
- file lokal pengguna yang sudah berubah.

## 16. Prompt implementasi ML-02

Gunakan prompt ini hanya setelah DEC-ML01A-001 sampai DEC-ML01A-009 DISETUJUI dan snapshot nonproduksi yang sah tersedia.

~~~text
# ML-02 — Preview Baseline Prioritas dan Distribusi Seluruh Work Order

Repository: D:\PROJECT\ulp-sribhawono
Fokus: Web Admin Laravel. Read-only, seluruh Work Order.

Gunakan:
- docs/ML_01_CROSS_WO_PRIORITY_DISTRIBUTION_AUDIT.md
- docs/ML_PRIORITY_DATA_CONTRACT.md
- keputusan DEC-ML01A-001 sampai DEC-ML01A-009 yang sudah DISETUJUI
- snapshot lintas-WO nonproduksi ber-versi dengan planning_cutoff_at

Tujuan:
1. Implementasikan preview read-only untuk P0/POSKO, APKUK, ROW, HARSUS, PASILA provenance, dan INSPEKSI provenance.
2. Finding PASILA/INSPEKSI bukan active WO sebelum WO sah terbit.
3. Terapkan eligibility hard constraint, kemudian lane, kemudian baseline explainable.
4. APKUK memakai BaselineCandidateRanking b2.1 hanya jika candidate guard lulus.
5. P0, ROW, dan HARSUS tidak diberi global weight jika policy ranking belum disahkan; keluarkan UNDECIDED_BUSINESS_PRIORITY.
6. Jika ownership/capacity/dependency/SLA policy belum tersedia, keluarkan reason code dan BLOCKED; jangan menginfer atau membuat model palsu.
7. Preview tidak boleh create/update/delete/approve/escalate/reschedule/change status/change target/assign team.

Kontrak input:
- preview_request_id, mode PREVIEW_ONLY, planning_cutoff_at, snapshot_version, policy_version, baseline_version, model_version nullable, scope, request actor, write_intent false;
- snapshot WO aktif dan terminal untuk exclusion/audit;
- provenance PASILA/P0/INSPEKSI;
- target APKUK/location, active target key;
- team, role, Posko, Penyulang, Section, canonical ownership;
- schedule, shift A/B/C, pending reschedule;
- capacity/personnel/skill bila policy mewajibkan;
- approved policy dan data quality.

Kontrak output:
- preview_run_id, COMPLETE/PARTIAL/BLOCKED, versions, computed_at, expiry, blockers;
- per WO: identity, lane, eligible, reason_codes, data availability, existing/recommended rank, optional score/null, proposed team/shift options, explanation, Admin comparison;
- allocation_preview terpisah dari WorkOrder source of truth;
- write_effects harus kosong.

Safety:
- periksa git status;
- jangan menyentuh perubahan lokal pengguna atau worktree pilot;
- jangan membaca/menampilkan secret;
- jangan checkout/reset/clean/stash/merge/commit/push;
- jangan migration, seed, sync, scheduler, Neon, SPS, atau API eksternal;
- test hanya SQLite :memory: atau PostgreSQL localhost/schema terisolasi;
- pertahankan lifecycle, authorization, FieldWorkScope, P0 approval, active target uniqueness, escalation atomicity, generator guard, dan fail-closed;
- jangan menambah endpoint operasional write-path.

Acceptance:
- terminal WO tidak masuk active scheduling set;
- finding/proposal tanpa WO tidak masuk active queue;
- P0 SELESAI_DITERUSKAN tidak diberi label physical completion;
- team/type/ownership/target/dependency/schedule punya reason code;
- lane output terpisah;
- APKUK b2.1 deterministic;
- lane tanpa policy menghasilkan UNDECIDED_BUSINESS_PRIORITY;
- incomplete/stale/conflict menghasilkan blocker yang terbaca;
- preview tidak mengubah database atau memanggil workflow mutation;
- fixture test berjalan pada DB terisolasi;
- tidak ada model training atau label sintetis.
~~~

## 17. Addendum ML-01B — keputusan prioritas dan rute PASILA

Tanggal addendum: 2026-12-06. Addendum ini mengikat keputusan bisnis ML-01B tanpa menghapus kontrak sebelumnya.

### 17.1 Gate INSPEKSI dan penerbitan WO

Rantai yang sah:

InspectionFinding dengan validation_status DISETUJUI
→ kandidat tindak lanjut dengan target/team yang valid
→ penerbitan WorkOrder melalui workflow resmi
→ active WO bila status non-terminal dan seluruh guard lulus.

Ketentuan:

- MENUNGGU_VALIDASI dan DITOLAK tidak eligible sebagai kandidat tindak lanjut.
- DISETUJUI hanya membuka eligibility; tidak menerbitkan WO otomatis.
- follow_up_work_order_id harus kosong sebelum penerbitan dan unik setelah link dibuat.
- suggested_team_type, target keypoint/vegetasi/APKUK, Posko, Penyulang, Section, dan authorization tetap divalidasi oleh service existing.
- Approval INSPEKSI tidak sama dengan approval penerbitan WO.

### 17.2 Bukti APKUK selesai untuk PASILA

APKUK baru menjadi origin PASILA bila seluruh bukti berikut tersedia pada snapshot cutoff:

- team_type POSKO dan work_type PEMASANGAN_APKUK;
- status WorkOrder SELESAI, bukan sekadar status source APKUK;
- completion report sah: PEMASANGAN_SELESAI dengan verification TIDAK_PERLU/DISETUJUI, atau TEMUAN_SUDAH_LENGKAP dengan verification DISETUJUI;
- completed_at tersedia;
- latitude/longitude dari lokasi penyelesaian report valid;
- posko_id WO sama dengan snapshot POSKO pemilik dan ownership berstatus VERIFIED.

SELESAI_DITERUSKAN tidak memenuhi bukti physical completion. Status laporan, waktu selesai, dan koordinat report harus disimpan sebagai evidence; preview tidak mengubah evidence tersebut.

### 17.3 Kontrak eligibility PASILA

Candidate stop PASILA harus memiliki:

- identity stabil;
- posko_id sama dengan POSKO pemilik pekerjaan APKUK;
- ownership_status VERIFIED;
- Section dan Penyulang;
- koordinat valid;
- access_status VERIFIED;
- safety_status VERIFIED;
- service_minutes positif;
- priority_rank hanya bila berasal dari policy yang sah; nilai kosong tidak boleh diimprovisasi menjadi urgency.

Candidate yang tidak lulus dikeluarkan dari rute dan dicatat pada diagnostics. Jika tidak ada candidate sah, preview BLOCKED dengan PASILA_NO_ELIGIBLE_STOPS.

### 17.4 Asal, tujuan, dan routing road-network

- Origin: id ORIGIN_APKUK_COMPLETION, koordinat dari completion report APKUK yang selesai dan terverifikasi.
- Destination: Kantor ULP Sribhawono dengan koordinat master data yang verified. Koordinat tidak boleh dikarang dari alamat atau konfigurasi lokal.
- Candidate stops: titik PASILA sah dalam wilayah/Section/Penyulang/Posko yang menjadi tanggung jawab pekerjaan.
- Road travel time: travel_minutes dari snapshot road-network; jarak garis lurus tidak menjadi waktu tempuh.
- Shift: starts_at/ends_at atau available_minutes yang telah disahkan; total travel plus service harus muat.
- Route output: origin → stop terpilih → destination. Tidak ada pembukaan/penutupan sesi, perubahan temuan, atau perubahan history.

Komponen routing dipisahkan menjadi:

1. pemilihan area berdasarkan ownership Posko/Section/Penyulang;
2. pemilihan titik berdasarkan eligibility dan policy selection;
3. pengurutan titik secara deterministik dengan priority_rank dan road travel time;
4. perhitungan waktu tempuh dari road-network snapshot.

Jika road-network, destination coordinate, shift window, stop duration, atau policy selection tidak tersedia, status harus BLOCKED.

### 17.5 Reason code tambahan

Engine ML-01B menggunakan kode berikut secara konsisten:

| Reason code | Arti |
|---|---|
| APKUK_NOT_COMPLETED | WO APKUK belum berstatus SELESAI sah |
| APKUK_COMPLETION_NOT_VERIFIED | Report/time selesai tidak memenuhi evidence |
| APKUK_COMPLETION_LOCATION_MISSING | Lokasi penyelesaian report tidak ada |
| APKUK_COMPLETION_LOCATION_INVALID | Koordinat penyelesaian report tidak valid |
| PASILA_POSKO_MISSING | Owner POSKO tidak tersedia |
| PASILA_POSKO_OWNERSHIP_UNVERIFIED | Owner POSKO belum terverifikasi atau tidak konsisten |
| PASILA_NO_ELIGIBLE_STOPS | Tidak ada titik patroli sah |
| PASILA_STOP_OUTSIDE_POSKO_SCOPE | Stop berada di luar wilayah owner |
| PASILA_STOP_LOCATION_INVALID | Koordinat stop invalid |
| PASILA_STOP_SECTION_MISSING | Section stop tidak tersedia |
| PASILA_STOP_PENYULANG_MISSING | Penyulang stop tidak tersedia |
| PASILA_STOP_ACCESS_UNVERIFIED | Akses jalan stop belum diverifikasi |
| PASILA_STOP_SAFETY_UNVERIFIED | Keselamatan stop belum diverifikasi |
| PASILA_STOP_DURATION_MISSING | Durasi layanan stop tidak tersedia/invalid |
| PASILA_STOP_SELECTION_POLICY_MISSING | Policy pemilihan stop belum disahkan |
| PASILA_DESTINATION_COORDINATE_MISSING | Koordinat Kantor ULP belum verified |
| PASILA_DESTINATION_COORDINATE_INVALID | Koordinat destination invalid |
| PASILA_SHIFT_WINDOW_MISSING | Batas waktu shift tidak tersedia |
| PASILA_SHIFT_WINDOW_INVALID | Batas waktu shift invalid |
| ROUTING_ROAD_NETWORK_UNAVAILABLE | Data road-network tidak tersedia |
| ROUTING_MATRIX_INCOMPLETE | Matrix waktu tempuh tidak lengkap |
| PASILA_SHIFT_INSUFFICIENT | Total route melebihi waktu tersedia |

### 17.6 Batas integrasi PASILA existing

PasilaShiftOpener dan lifecycle PASILA existing tidak diubah dalam ML-01B. Preview baru tidak memanggil opener, closure, finding service, P0 service, generator APKUK, atau workflow mutation. Integrasi Web Admin berikutnya harus berupa halaman read-only yang menampilkan snapshot version, input evidence, route, metrics, diagnostics, reason code, dan audit metadata.
