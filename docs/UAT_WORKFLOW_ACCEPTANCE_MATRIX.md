# Matriks Acceptance Workflow — UAT backend & Web Admin (WP-09)

Status per 15 Desember 2026. Target 20 Desember 2026: **workflow lengkap dan siap UAT**, bukan go-live produksi.

Semua bukti di bawah adalah **tes HTTP kernel Laravel di SQLite `:memory:`** (`php artisan test`, tanpa `--env`). Tes ini **tidak** membuktikan tampilan browser, aplikasi Android, atau PostgreSQL. Bukti browser dan Android dicari lewat checklist walkthrough di bagian akhir dokumen.

## 1. Skenario lintas role

Nama tes ditulis tanpa awalan `test_`. Folder `tests/Feature/Operations/` kecuali disebut lain.

| # | Skenario | Role | Bukti otomatis | Celah / catatan UAT |
|---|---|---|---|---|
| 1 | INSPEKSI lapor temuan → validasi TL → penugasan POSKO, ROW, HARSUS | INSPEKSI, TL, Admin | `InspectionApprovedWorkOrderFlowTest` (ROW dari temuan ACC; satu temuan hanya satu WO; ROW tidak boleh ke HARSUS; HARSUS wajib keypoint terverifikasi); `InspectionRowWp05Test::candidate_pool_states_follow_validation_classification_and_work_order`; `InspectionPoskoFullExecutionFlowTest::approved_full_finding_wo_completes_via_posko_mobile_with_photos_and_traceable_origin` | Temuan rutin masuk kolam kandidat, tidak langsung menjadi WO. |
| 2 | Minta koreksi temuan → temuan keluar dari kolam → dikoreksi → kembali ke validasi | TL, INSPEKSI | `InspectionRowWp05Test::request_correction_removes_finding_from_pool_and_correction_returns_it_to_validation` | — |
| 3 | WO POSKO → PASILA → P0 | Admin, POSKO | `PasilaSessionTest` (20 tes: opener, rotasi Section, flag); `FieldP0WorkflowTest::field_p0_from_a_pasila_session_uses_the_session_window_and_section_ownership`; `FieldP0WorkflowTest::field_p0_from_a_daily_work_order_needs_no_acc_and_stays_outside_quota` | P0 lapangan di balik `P0_FIELD_WORKFLOW_ENABLED` (mati). |
| 4 | P0 tidak selesai → temuan → tindak lanjut | POSKO, TL | `FieldP0WorkflowTest`: `unfinished_p0_becomes_one_finding_atomically_and_idempotently`, `tl_teknik_validates_a_finding_into_exactly_one_follow_up`, `finding_follow_up_to_posko_issues_a_new_p0_without_carry_over` | — |
| 5 | Limpahan UTAMA dan INDEPENDEN | POSKO, Admin | `FieldP0WorkflowTest::independent_escalation_leaves_the_parent_and_main_escalation_forwards_it`; `TeamWorkOrderFlowTest::escalation_approval_creates_child_work_order_atomically_and_rejection_creates_none`; `InspectionRowWp05Test::forwarded_follow_up_is_not_physical_completion_until_successor_finishes` | UTAMA membuat induk `SELESAI_DITERUSKAN`. Status itu tidak dihitung sebagai selesai fisik di dashboard, IE, maupun gerbang ML. |
| 6 | ROW → laporan → observasi vegetasi | ROW, TL | `InspectionRowWp05Test::row_report_records_append_only_vegetation_observation_with_unit_and_history`; `TeamWorkOrderFlowTest::row_work_order_on_vegetation_point_completes_through_verification`; **`Wp09WorkflowCompletionTest::internal_tree_can_be_row_target_sharing_identity_with_sps_and_tl_records_condition_observations`** | Kontrak vegetasi wajib (`ROW_REPORT_VEGETATION_REQUIRED`) mati. Jarak aman, DT8, dan klasifikasi risiko **tidak** dibuat karena tidak ada referensi resmi. |
| 7 | Pohon internal TL sebagai target ROW | Admin | `Wp09WorkflowCompletionTest` (skenario 6): kunci `POHON:<id>` sama dengan SPS sehingga konflik target aktif lintas sumber tertolak; ID ambigu lintas penyulang ditolak; HARSUS tidak menerima pohon | — |
| 8 | Gangguan → pemulihan → validasi → analitik | POSKO, TL | `IncidentReportWp06Test` (9 tes): laporan tanpa WO/PASILA, pemulihan, koreksi, deduplikasi, peta, analitik tanpa hitung ganda | Status pulih terpisah dari status validasi. Flag `INCIDENT_REPORTING_ENABLED` mati. |
| 9 | Retry gangguan: kunci sama, isi berbeda | POSKO | `IncidentReportWp06Test::idempotent_retry_timeout_reconciliation_and_same_key_different_payload` (lapor, pulih); **`IncidentReportWp06Test::tl_validation_correction_…`** (koreksi, WP-09) | **Diperbaiki WP-09:** retry koreksi dengan isi atau catatan berbeda dulu diterima diam-diam; sekarang ditolak 422. |
| 10 | Kebutuhan APKUK internal → penugasan → realisasi | TL, Admin, POSKO | `InternalAssetApkukNeedTest::internal_apkuk_need_without_sps_enters_pool_generator_preview_and_manual_work_order_without_double_counting`; **`Wp09WorkflowCompletionTest::internal_apkuk_need_realization_follows_field_report_correction_and_reopen_without_double_counting`**; **`…::cancelled_need_work_order_is_reported_and_tl_can_record_a_new_need`** | Realisasi diturunkan dari target WO (terpasang/sisa). Tidak ada baris SPS palsu. WO manual di luar kuota. |
| 11 | Aset internal → HARSUS → riwayat | Admin, HARSUS | **`Wp09WorkflowCompletionTest::internal_asset_relations_show_harsus_history_and_map_streams_internal_asset_layer`**; `TeamWorkOrderFlowTest::harsus_completion_releases_asset_after_admin_verification` | Penyelesaian HARSUS diuji pada aset SPS; jalurnya sama dengan aset internal. |
| 12 | Offline / idempotensi | Semua tim lapangan | `MobileRetryResilienceTest` (11 tes); `WorkOrderReportReconciliationApiTest` (8 tes) | — |
| 13 | Isolasi role | Semua | `MobileApiSecurityTest`; `Admin/Foundation/AdminModuleAccessTest`; `IncidentReportWp06Test::role_isolation_scope_and_flag`; `Wp09WorkflowCompletionTest` (akun lapangan 403 pada observasi TL) | — |
| 14 | Target berubah atau WO dibuka ulang vs kiriman mobile basi | Admin, POSKO | `WorkOrderManagementTest::offline_submissions_for_an_old_target_are_rejected_and_never_recorded_for_the_new_target`; `…::admin_forms_carry_the_revision_so_a_stale_page_is_rejected`; `…::reopen_starts_a_new_cycle_outside_quota_without_double_counting_realization` | — |
| 15 | Dashboard memisahkan WO uji | Admin/TL | **`Wp09WorkflowCompletionTest::dashboard_separates_integration_test_work_orders_and_lists_tl_queues`** | 3 WO `UJI INTEGRASI` di DB dev keluar dari KPI dan ditampilkan sebagai catatan terpisah. |
| 16 | IE dan gerbang ML jujur | Admin | `IntelligenceWp08Test`; `Ml/MlValidationGateTest`; **`Wp09WorkflowCompletionTest::ml_gate_counts_only_physical_completions_and_navigation_marks_subpages_active`** | Gerbang menjadi lebih ketat: `SELESAI_DITERUSKAN`, WO uji, dan WO batal tidak dihitung. Uji mundur ditandai retrospektif, bukan point-in-time. |

## 2. Generator: diuji lewat mekanisme terisolasi resmi

Generator **tidak dijalankan** di DB utama. Pembuktian memakai mekanisme yang sudah ada:

- `InspectionFullGeneratorPilotTest`: generate hanya jalan dengan flag uji dan database `:memory:`; pilot PG menolak SQLite, URL remote dev, dan gerbang yang kurang.
- `RowPgDispatchIsolatedEngineTest`: dispatch ROW PG menolak SQLite, menolak tanpa opt-in eksplisit, menolak bentuk koneksi tidak aman, dan menolak database bernama produksi.
- `InspectionRowWp05Test::row_generator_*`: kuota 10 SYSTEM per tim, WO manual di luar kuota, idempoten, jendela waktu, dan konflik pohon aktif.

Gerbang ML tidak dilemahkan.

## 3. Transaksi UAT di data nyata

UAT pada DB lokal yang berisi data nyata hanya boleh memakai transaksi bertanda uji yang **disetujui Rafi**:

- catatan WO diawali `UJI INTEGRASI`;
- dashboard, analitik, IE, dan gerbang ML mengecualikannya lewat `App\Support\TestWorkOrder`.

Tanpa persetujuan itu, walkthrough hanya membaca.
