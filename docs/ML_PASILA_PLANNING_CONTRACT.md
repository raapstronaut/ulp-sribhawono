# ML-01B — PASILA Planning Contract dan Read-only Preview

Tanggal: 2026-12-06
Status: IMPLEMENTASI PREVIEW READ-ONLY / ROUTING OPERASIONAL BLOCKED TANPA ROAD-NETWORK
Ruang lingkup: Web Admin Laravel, seluruh WO, optimasi PASILA setelah APKUK selesai sah.

## 1. Keputusan yang mengikat

Keputusan ML-01B yang menjadi input kontrak:

1. Sistem membantu prioritas dan pembagian WO POSKO, ROW, dan HARSUS.
2. Temuan INSPEKSI wajib mendapat ACC Admin sebelum menjadi kandidat tindak lanjut.
3. Tindakan otomatis hanya boleh ada jika jenis tindakan telah diizinkan dan semua guard lulus.
4. PASILA direncanakan setelah pekerjaan APKUK selesai.
5. Origin PASILA adalah lokasi akhir pekerjaan POSKO/APKUK yang selesai dan terverifikasi.
6. Destination adalah Kantor ULP Sribhawono dengan koordinat terverifikasi.
7. Area patrol mengikuti lokasi APKUK dan wilayah tanggung jawab POSKO.
8. Preview tidak dapat melewati approval, safety, authorization, atau lifecycle.
9. Hasil eligibility dan routing harus berversi, explainable, dan dapat diaudit.

Keputusan tersebut tidak mengubah workflow PASILA existing. PasilaShiftOpener tetap memiliki perilaku existing; preview ini tidak membuka, menutup, atau mengubah sesi.

## 2. State diagram APKUK → PASILA

~~~text
APKUK WO aktif
    |
    | status bukan SELESAI / report belum sah / completed_at kosong
    v
BLOCKED: APKUK_NOT_COMPLETED atau APKUK_COMPLETION_NOT_VERIFIED
    |
    | status SELESAI + report completion sah + lokasi report valid
    v
APKUK_COMPLETION_VERIFIED
    |
    | Posko owner verified + candidate stop sah + policy selection tersedia
    v
PASILA_CANDIDATES_READY
    |
    | road-network matrix + shift + duration + safety/access lengkap
    v
PASILA_ROUTE_PREVIEW_READY
    |
    | total travel + service <= waktu shift
    v
PASILA_ROUTE_FEASIBLE_PREVIEW
    |
    | Admin/operational workflow existing, jika kelak diizinkan
    v
ACTION TERPISAH — bukan bagian ML-01B
~~~

Tidak ada transisi otomatis dari preview ke penerbitan WO, pembukaan sesi, penutupan sesi, atau perubahan histori.

## 3. Skema input preview

Service App\Services\Pasila\PasilaPlanningPreview menerima snapshot array yang ekuivalen dengan struktur berikut:

~~~text
{
  "apkuk_work_order": {
    "id": "uuid",
    "code": "WO-...",
    "team_type": "POSKO",
    "work_type": "PEMASANGAN_APKUK",
    "status": "SELESAI",
    "posko_id": "uuid",
    "completed_at": "datetime",
    "completion_report": {
      "report_type": "PEMASANGAN_SELESAI",
      "verification_status": "TIDAK_PERLU|DISETUJUI",
      "latitude": -5.0,
      "longitude": 105.0
    }
  },
  "posko": {
    "id": "uuid",
    "ownership_status": "VERIFIED"
  },
  "candidate_stops": [
    {
      "id": "uuid",
      "posko_id": "uuid",
      "section_name": "SECTION",
      "penyulang_id": "uuid",
      "latitude": -5.0,
      "longitude": 105.0,
      "eligible": true,
      "ownership_status": "VERIFIED",
      "access_status": "VERIFIED",
      "safety_status": "VERIFIED",
      "service_minutes": 20,
      "priority_rank": 1
    }
  ],
  "destination": {
    "id": "KANTOR_ULP_SRIBHAWONO",
    "label": "Kantor ULP Sribhawono",
    "latitude": -5.0,
    "longitude": 105.0,
    "verified": true
  },
  "shift": {
    "starts_at": "datetime",
    "ends_at": "datetime"
  },
  "policy": {
    "approved": true,
    "selection_mode": "ALL_ELIGIBLE|MAX_STOPS",
    "max_stops": 10
  },
  "road_network": {
    "version": "road-snapshot-v1",
    "travel_minutes": {
      "ORIGIN_APKUK_COMPLETION": {
        "stop-1": 12,
        "KANTOR_ULP_SRIBHAWONO": 30
      },
      "stop-1": {
        "KANTOR_ULP_SRIBHAWONO": 18
      }
    }
  }
}
~~~

Road-network snapshot adalah input eksternal yang harus disediakan melalui mekanisme yang disetujui pada batch berikutnya. ML-01B tidak mengambil data Maps/API dan tidak mengarang koordinat atau waktu jalan.

## 4. Eligibility APKUK sebagai origin

APKUK tidak dianggap selesai hanya karena source APKUK memiliki status selesai. Semua syarat berikut harus lulus:

| Syarat | Bukti | Reason jika gagal |
|---|---|---|
| Jenis WO | POSKO/PEMASANGAN_APKUK | APKUK_NOT_COMPLETED |
| Status lifecycle | WorkOrder SELESAI | APKUK_NOT_COMPLETED |
| Report | PEMASANGAN_SELESAI dengan TIDAK_PERLU/DISETUJUI, atau TEMUAN_SUDAH_LENGKAP dengan DISETUJUI | APKUK_COMPLETION_NOT_VERIFIED |
| Waktu selesai | completed_at | APKUK_COMPLETION_NOT_VERIFIED |
| Lokasi selesai | latitude/longitude report valid | APKUK_COMPLETION_LOCATION_MISSING/INVALID |
| Pemilik pekerjaan | posko_id dan ownership verified | PASILA_POSKO_MISSING/PASILA_POSKO_OWNERSHIP_UNVERIFIED |
| Physical completion | tidak boleh SELESAI_DITERUSKAN | APKUK_NOT_COMPLETED |

## 5. Candidate stop PASILA

Candidate stop harus berasal dari sumber PASILA yang sah atau snapshot candidate yang sudah lolos workflow sumber. Preview tidak mengubah temuan.

Wajib:

- identity stabil;
- Posko sama dengan owner APKUK;
- ownership VERIFIED;
- Section dan Penyulang terisi;
- koordinat valid;
- akses jalan VERIFIED;
- safety VERIFIED;
- service duration positif;
- priority_rank hanya dipakai jika policy telah disahkan.

Candidate yang tidak lulus tidak dimasukkan ke rute. Diagnostics menyimpan alasan eliminasi. Tidak adanya candidate sah menghasilkan BLOCKED.

## 6. Routing dan optimasi

### 6.1 Pemilihan area

Area dibatasi oleh:

- POSKO pemilik WO APKUK;
- Section yang terverifikasi;
- Penyulang yang terverifikasi;
- ownership snapshot pada planning cutoff.

Kepemilikan ambigu tidak boleh diselesaikan dengan nearest distance.

### 6.2 Pemilihan titik

Default yang tersedia adalah policy selection eksplisit:

- ALL_ELIGIBLE: semua candidate sah dipertimbangkan;
- MAX_STOPS: jumlah maksimum harus diberikan dan telah disahkan.

Jika policy belum approved, output BLOCKED dengan PASILA_STOP_SELECTION_POLICY_MISSING.

### 6.3 Pengurutan

Implementasi preview menggunakan urutan deterministik:

1. priority_rank bila tersedia;
2. travel time dari titik sebelumnya berdasarkan road-network matrix;
3. Section;
4. identity stop.

Tidak ada global score lintas tipe WO dan tidak ada ML terlatih pada batch ini.

### 6.4 Perhitungan waktu

Total waktu:

- waktu jalan origin ke stop pertama;
- waktu jalan antar-stop;
- waktu jalan stop terakhir ke Kantor ULP;
- service_minutes setiap stop.

Route hanya berstatus feasible bila total <= available shift window. Jika melebihi shift, output BLOCKED dengan PASILA_SHIFT_INSUFFICIENT dan route kosong.

## 7. Output preview

Output service:

- status COMPLETE atau BLOCKED;
- mode PREVIEW_ONLY;
- origin dari completion report;
- destination verified;
- eligible_stops;
- route sequence jika seluruh constraint lulus;
- travel_minutes;
- service_minutes;
- required_minutes;
- available_minutes;
- slack_minutes;
- reason_codes;
- missing_data;
- diagnostics;
- explanation;
- write_effects yang harus selalu array kosong.

Preview tidak mengeluarkan:

- penerbitan WO;
- assignment field team;
- pembukaan/penutupan PASILA;
- perubahan session/finding/nil report;
- perubahan status APKUK;
- perubahan report atau koordinat;
- integrasi Maps;
- approval atau override.

## 8. Reason code dan kasus gagal

| Kasus | Status | Reason |
|---|---|---|
| APKUK masih DITUGASKAN/DIKERJAKAN | BLOCKED | APKUK_NOT_COMPLETED |
| APKUK SELESAI tanpa report sah | BLOCKED | APKUK_COMPLETION_NOT_VERIFIED |
| APKUK SELESAI tanpa koordinat report | BLOCKED | APKUK_COMPLETION_LOCATION_MISSING |
| Koordinat completion invalid | BLOCKED | APKUK_COMPLETION_LOCATION_INVALID |
| Posko owner kosong | BLOCKED | PASILA_POSKO_MISSING |
| Posko berbeda/tidak verified | BLOCKED | PASILA_POSKO_OWNERSHIP_UNVERIFIED |
| Tidak ada stop eligible | BLOCKED | PASILA_NO_ELIGIBLE_STOPS |
| Stop di luar Posko | exclude stop | PASILA_STOP_OUTSIDE_POSKO_SCOPE |
| Stop tanpa Section/Penyulang | exclude stop | PASILA_STOP_SECTION_MISSING/PENYULANG_MISSING |
| Stop tanpa koordinat valid | exclude stop | PASILA_STOP_LOCATION_INVALID |
| Akses/safety belum verified | exclude stop | PASILA_STOP_ACCESS_UNVERIFIED/PASILA_STOP_SAFETY_UNVERIFIED |
| Durasi stop kosong/invalid | exclude stop | PASILA_STOP_DURATION_MISSING |
| Policy selection belum disahkan | BLOCKED | PASILA_STOP_SELECTION_POLICY_MISSING |
| Koordinat kantor ULP belum verified | BLOCKED | PASILA_DESTINATION_COORDINATE_MISSING |
| Koordinat kantor ULP invalid | BLOCKED | PASILA_DESTINATION_COORDINATE_INVALID |
| Shift tidak ada/invalid | BLOCKED | PASILA_SHIFT_WINDOW_MISSING/INVALID |
| Road-network tidak tersedia | BLOCKED | ROUTING_ROAD_NETWORK_UNAVAILABLE |
| Matrix antar titik tidak lengkap | BLOCKED | ROUTING_MATRIX_INCOMPLETE |
| Waktu route melebihi shift | BLOCKED | PASILA_SHIFT_INSUFFICIENT |

## 9. Integrasi dengan PASILA existing

Tidak ada perubahan pada:

- PasilaShiftOpener;
- PasilaSession status;
- PasilaFinding/PasilaNilReport;
- PasilaClosure;
- PasilaSectionService;
- P0Service;
- WorkOrderLifecycleService;
- generator APKUK;
- authorization atau quota.

Integrasi yang dirancang untuk Web Admin adalah panel read-only yang memanggil preview dengan snapshot yang telah diotorisasi. Panel harus menampilkan:

- APKUK code, POSKO, completed_at, report verification, dan origin;
- candidate stop yang dipakai dan yang dieliminasi;
- destination verification;
- road-network version;
- shift budget dan route metrics;
- reason code/diagnostics;
- preview run timestamp dan snapshot version;
- perbandingan keputusan Admin bila sudah ada;
- tombol action tidak tersedia pada batch ini.

## 10. Rancangan API read-only

Endpoint belum dibuat pada ML-01B. Kontrak endpoint yang disiapkan:

~~~text
POST /admin/ml/pasila/preview
GET  /admin/ml/pasila/previews/{preview_run_id}
~~~

Keduanya harus:

- memakai authorization Admin dan scope Posko;
- menerima snapshot version dan planning cutoff;
- memiliki mode PREVIEW_ONLY;
- menolak write_intent;
- tidak memanggil service mutation;
- tidak membuka/menutup sesi;
- tidak menyimpan hasil sebagai source of truth;
- menggunakan storage recommendation append-only hanya setelah schema dan retention disetujui pada batch berikutnya.

Karena endpoint operasional belum dibuat, implementasi ML-01B hanya menyediakan pure service dan fixture test.

## 11. Keputusan bisnis tambahan yang masih diperlukan

1. Apakah semua candidate stop wajib dikunjungi atau boleh subset berdasarkan coverage.
2. Definisi priority_rank titik PASILA.
3. Durasi standar tiap tipe patrol stop.
4. Jam efektif, break, dan batas perjalanan per shift.
5. Batas safety/access yang menyebabkan stop dikeluarkan.
6. Sumber resmi koordinat Kantor ULP Sribhawono.
7. Sumber dan TTL road-network matrix.
8. Kewenangan Admin terhadap route preview.
9. Kebijakan bila route tidak muat: subset, reschedule, atau BLOCKED.
10. Apakah route preview dapat menjadi input pembukaan sesi pada batch masa depan.
11. Retention dan audit trail preview.
12. SLA refresh data koordinat/ownership/road network.

Tanpa keputusan tersebut, service tetap fail-closed dan tidak membuat route feasible palsu.

## 12. Status implementasi ML-01B

| Area | Status |
|---|---|
| Eligibility WorkOrder POSKO/P0, APKUK, ROW, HARSUS | IMPLEMENTED sebagai pure snapshot evaluator |
| Terminal exclusion | IMPLEMENTED |
| P0 SELESAI_DITERUSKAN bukan physical completion | IMPLEMENTED dalam explanation |
| Inspection approval gate | IMPLEMENTED pada snapshot field |
| Team/work type/ownership/target conflict | IMPLEMENTED dengan reason code |
| APKUK completion evidence | IMPLEMENTED |
| PASILA origin/destination/stop eligibility | IMPLEMENTED |
| Road-network route preview | IMPLEMENTED jika snapshot matrix tersedia |
| Real road routing provider | BLOCKED / belum ada sumber yang disahkan |
| Web Admin endpoint/view | DESAIN SAJA |
| Session/WO automation | TIDAK DIAKTIFKAN |
| ML training/model | BLOCKED; tidak diperlukan untuk deterministic preview |
| Existing PASILA opener replacement | BLOCKED sampai desain pengganti disahkan |

## 13. File dan batas keamanan

File yang boleh dibuat pada ML-01B:

- backend/app/Services/Ml/Priority/WorkOrderEligibilityEngine.php
- backend/app/Services/Pasila/PasilaPlanningPreview.php
- backend/tests/Unit/Ml/WorkOrderEligibilityEngineTest.php
- backend/tests/Unit/PasilaPlanningPreviewTest.php
- docs/ML_PASILA_PLANNING_CONTRACT.md
- addendum pada docs/ML_PRIORITY_DATA_CONTRACT.md

Tidak dilakukan:

- migration, seed, sync, scheduler;
- query ke Neon/SPS/API eksternal;
- perubahan workflow/approval/lifecycle/quota;
- perubahan worktree pilot;
- route/controller/view operasional;
- commit/push/merge;
- pelatihan model atau penggunaan data simulasi sebagai bukti akurasi.

## 14. Kriteria penerimaan

- Finding INSPEKSI belum ACC tidak eligible dan tidak membuat WO.
- Finding INSPEKSI approved hanya menjadi kandidat; tidak otomatis menerbitkan WO.
- APKUK berjalan atau completion evidence tidak sah menghasilkan BLOCKED.
- APKUK SELESAI_DITERUSKAN tidak menjadi origin physical completion.
- Origin selalu berasal dari completion report yang valid.
- Destination tanpa koordinat verified menghasilkan BLOCKED.
- Stop di luar Posko atau tanpa safety/access/road duration tidak dirutekan.
- Shift tidak cukup menghasilkan BLOCKED dan tidak mengembalikan route feasible.
- Road matrix kosong/tidak lengkap menghasilkan BLOCKED.
- write_effects selalu kosong.
- Fixture test berjalan dengan SQLite in-memory atau unit murni.

## 15. WEB-01 preflight — adapter snapshot dan dashboard read-only

### 15.1 Adapter yang direncanakan

Adapter berikut belum dibuat sebagai endpoint pada ML-01B. Ia harus menjadi read-only service, misalnya `WorkOrderSnapshotReader`, yang memetakan model Laravel ke input `WorkOrderEligibilityEngine` tanpa mengubah model:

| Input engine | Sumber Laravel | Aturan adapter |
|---|---|---|
| id/code | WorkOrder.id/code | Pertahankan UUID dan code asli |
| status | WorkOrder.status cast WorkOrderStatus | Kirim value enum, bukan label tampilan |
| team/work type/source | WorkOrder constants/columns | Validasi terhadap WORK_TYPES_BY_TEAM |
| Posko/Penyulang/Section | WorkOrder.posko_id, penyulang_id, section_name | Jangan mengisi owner dari nearest distance |
| team_active/scope | FieldTeam dan FieldWorkScope | Scope request Admin tetap diterapkan sebelum snapshot |
| target | apkukTarget/locationTarget | Bawa target_key, active_target_key, coordinates, snapshot |
| active conflict | active target relation/query read-only | Duplikasi menghasilkan ACTIVE_TARGET_CONFLICT |
| INSPEKSI approval | InspectionFinding.validation_status | DISETUJUI hanya gate kandidat; tidak membuat WO |
| report completion | WorkOrder.reports | Bawa report_type, verification_status, occurred/received/verified time, GPS |
| parent/escalation | parent, children, sourceEscalation | Jangan mengubah hubungan atau status |
| reschedule/issue | reschedules/issues | Pending reschedule tidak mengganti schedule resmi |

Adapter harus memakai eager loading dan pagination, tidak memakai `lockForUpdate`, mutation service, generator, atau query ke source eksternal. Untuk status terminal gunakan semantics WorkOrder::scopeActive; jangan membuat daftar terminal kedua yang dapat drift.

### 15.2 GAP yang harus fail-closed pada adapter

- Ownership canonical HARSUS/ROW belum tersedia universal; hasil assignment harus OWNERSHIP_UNVERIFIED/BLOCKED.
- Model existing belum menyediakan master koordinat Kantor ULP Sribhawono yang terverifikasi dalam kontrak ML-01B.
- PasilaFinding adalah laporan temuan, bukan catalog candidate stop yang otomatis sah untuk route. Adapter tidak boleh mengubah semua finding menjadi stop.
- Road-network travel matrix, TTL, dan sumbernya belum tersedia pada repository.
- Priority rank PASILA dan selection policy belum menjadi reference data resmi.

### 15.3 Rancangan controller dan service WEB-01

Implementasi berikutnya, setelah feature flag dan policy disetujui:

1. `Admin\MlPriorityController@index` hanya membaca filter dan mengirim snapshot paginated ke view.
2. `Admin\MlPasilaPreviewController@store` menerima request preview terotorisasi, memanggil snapshot reader dan `PasilaPlanningPreview`, lalu mengembalikan hasil read-only.
3. `WorkOrderSnapshotReader` menjalankan query read-only dengan filter team/type/Posko/Penyulang/Section/status/shift/overdue/incomplete.
4. `PriorityPreviewQuery` mengembalikan cursor pagination dan snapshot_version, bukan Eloquent object untuk mutation.
5. Feature flag `web_admin.ml_priority_preview` default OFF; OFF berarti route/view tidak membuka action.
6. Semua output membawa policy_version, snapshot_version, computed_at, reason_codes, missing_data, dan write_effects kosong.

Tidak boleh ada controller action untuk create WO, assign team, approve finding, approve report, reschedule, escalate, open/close PASILA, atau mengubah session.

### 15.4 Rancangan dashboard Admin

Halaman read-only yang direncanakan:

- antrean WorkOrder dengan pagination dan filter;
- lane POSKO/P0, POSKO/APKUK, ROW, HARSUS terpisah;
- panel identity, status, approval, target aktif, Posko/Section/Penyulang, parent-child, due, dan data availability;
- panel eligibility dengan reason code dan constraint passed/blocked;
- panel perbandingan recommendation versus keputusan Admin, tanpa tombol apply;
- panel PASILA yang menampilkan APKUK completion evidence, origin, destination, candidate stop, road-network version, shift budget, route metrics, dan diagnostics;
- status BLOCKED yang terlihat jelas ketika data atau policy belum tersedia;
- tidak ada tombol penerbitan, approval, reschedule, dispatch, atau perubahan session.

### 15.5 Prompt WEB-01

~~~text
# WEB-01 — Read-only Admin Priority Queue dan PASILA Preview

Gunakan docs/ML_PRIORITY_DATA_CONTRACT.md dan docs/ML_PASILA_PLANNING_CONTRACT.md.

Implementasikan adapter snapshot read-only, controller authorized, query pagination/filter, feature flag default OFF, dan view dashboard Admin. Gunakan WorkOrderEligibilityEngine serta PasilaPlanningPreview aktual; jangan membuat engine baru atau global score.

Wajib:
- preserve WorkOrder UUID/code, WorkOrderStatus, team/work type, target active key, approval INSPEKSI, report APKUK, GPS, completed_at, Posko/Section/Penyulang;
- terminal WO tidak masuk active distribution;
- SELESAI_DITERUSKAN bukan physical completion;
- finding INSPEKSI approved tidak otomatis membuat WO;
- ownership, candidate stop, destination coordinate, road-network, shift, dan policy yang tidak dapat diverifikasi menghasilkan BLOCKED;
- query paginated dan read-only;
- feature flag default OFF;
- output snapshot_version, policy_version, reason_codes, missing_data, explanation, write_effects=[];
- SQLite in-memory untuk test dan tidak mengakses Neon/SPS/API eksternal.

Jangan membuat endpoint mutation, automatic dispatch, approval, reschedule, WO creation, session mutation, migration, seed, scheduler, commit, atau push.
~~~
