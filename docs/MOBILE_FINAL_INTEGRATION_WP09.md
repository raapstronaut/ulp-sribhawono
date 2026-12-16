# Mobile Final Integration — WP-09 (Flutter siap UAT)

> **Status diperbarui 16 Desember 2026.** Dokumen ini adalah laporan checkpoint Flutter `3cdc6df`. Temuan B1–B5 (§12) sudah diselesaikan backend (`097061d`) dan diintegrasikan Flutter (`4b441b9`); batasan §9 nomor 1–6 dan 8 sudah dikerjakan. Keadaan terbaru, hasil tes, dan APK final ada di `docs/MOBILE_FINAL_INTEGRATION_WP09A.md`. Bagian lain di bawah dipertahankan sebagai catatan sejarah. APK di §7 sudah digantikan.

Tanggal: 15 Desember 2026. Penulis: Flutter (Radit). Target bersama: **WORKFLOW COMPLETE & UAT READY pada 20 Desember 2026** (bukan go-live produksi).

Dokumen ini memisahkan tiga hal yang tidak boleh dicampur: **sudah diuji di mesin pengembang dengan server tiruan**, **sudah diuji di HP Android**, dan **sudah diuji langsung bersama backend Rafi**. Per tanggal ini hanya yang pertama yang dilakukan. Bagian 7 dan 8 merincinya.

## 1. Checkpoint

| Item | Nilai |
|---|---|
| Backend yang dibaca (sumber kebenaran) | `origin/main` = `d4fa957` (diverifikasi `git fetch`, sama dengan HEAD lokal sebelum merge) |
| Flutter sebelum | `main` `d4fa957` tidak memuat pekerjaan reliabilitas Radit; itu ada di `feat/mobile-p0` `1166efd` (8 komit di depan `main`, 28 di belakang) |
| Integrasi | `feat/mobile-p0` di-merge ke `main` lokal tanpa konflik: `1bdb9dc` (merge commit, **belum di-push**) |
| Flutter sesudah | `1bdb9dc` + perubahan di working tree **belum di-commit** (menunggu review Radit; tidak ada push) |
| Flutter / Dart | Flutter 3.47.8 stable |
| Perangkat Android terhubung | **Tidak ada** saat pengerjaan (`flutter devices`: hanya Chrome dan Edge) |

Pekerjaan reliabilitas yang dipertahankan: SQLite draft, outbox per akun, foto permanen, `client_request_id` stabil, rekonsiliasi `INSPECTION`/`WO_REPORT`/`PASILA_FINDING`, penanganan 401/403/409/413/422/429/503, login ulang setelah kegagalan autentikasi sinkronisasi.

## 2. Perbedaan dokumentasi vs source backend

Diperiksa dengan membaca controller dan route di `d4fa957`, bukan hanya dokumen.

| # | Dokumen | Source / fakta | Dampak Flutter |
|---|---|---|---|
| D1 | `MOBILE_HANDOVER_CONSOLIDATED_WP02_WP04` §3.4: tampilkan hubungan parent/child limpahan "bila tersedia" | `GET /work-orders/{id}` → `escalations[]` hanya berisi `id,status,target_team_type,target_work_type,review_note`. **Tidak ada** `escalation_kind` dan `child_work_order_id`; keduanya hanya ada di respons `POST` dan rekonsiliasi | Flutter belum bisa menampilkan UTAMA/INDEPENDEN dan WO anak dari detail WO. Lihat B1 |
| D2 | `MOBILE_HANDOVER_WP06` §5: rekonsiliasi gangguan "read-only" | Respons rekonsiliasi gangguan **tidak** memuat `submission_status` (tiga endpoint lain memuatnya). Kunci pemulihan/koreksi dikenali lewat `matched_event` | Validasi rekonsiliasi gangguan dibuat terpisah di `SubmissionReconciliation._validIncident` |
| D3 | `MOBILE_HANDOVER_WP05` §1: `vegetation_id_pohon` boleh kosong untuk target pohon, wajib untuk target lokasi | API WO tidak mengirim jenis target (`target_key`/tipe). Aplikasi tidak dapat tahu target itu pohon atau lokasi | Field ID POHON dibuat opsional dengan petunjuk; server memutuskan lewat 422. Lihat B2 |
| D4 | `MOBILE_HANDOVER_FINAL_SPRINT07` §13: baseline APK "belum ada panggilan rekonsiliasi" | Sudah usang: `feat/mobile-p0` (komit `400d578`) menambahkannya | Tidak ada |
| D5 | `MOBILE_HANDOVER_WP06`: `GET /incidents` kosong dengan `meta.available=false` bila skema belum ada | Sesuai source. Sama dengan WP-05 `meta.available` | Ditangani: layar menjelaskan "modul belum tersedia di server" |
| D6 | `GET /inspections` (riwayat) | Hanya `id, code, visited_at, has_finding, finding_count`. Status validasi per temuan **tidak ada**, `client_request_id` juga tidak ada | Riwayat INSPEKSI tidak bisa menampilkan status validasi. Lihat B3 |
| D7 | Handover menyebut status laporan pemulihan/koreksi "200" | Sesuai source: `recovery` dan `corrections` menjawab **200**; hanya `POST /incidents` menjawab 201 | `OutboxSyncEngine` mengharapkan 200 untuk dua jenis ini (201 diperlakukan "belum pasti") |

## 3. Matriks endpoint

Basis: `{BASE}/api/v1/mobile`. Semua kecuali login memerlukan `Authorization: Bearer`. Throttle 120/menit per akun; login 6/menit per IP dan 10/menit per username.

Status Flutter: **Selesai** = diimplementasi dan bertes (server tiruan). **Sebagian** = diimplementasi dengan batasan di §9. **Tidak dipakai** = sengaja tidak dipakai.

| Metode | Path | Role | Request | Respons | Flag | Galat khas | Flutter | Tes |
|---|---|---|---|---|---|---|---|---|
| POST | `/auth/login` | semua | `username,password` | token + akun | — | 422 kredensial, 429 | Selesai | `posko_login_test`, `posko_http_auth_test` |
| POST | `/auth/logout` | semua | — | — | — | 401 | Selesai | auth tests |
| GET | `/me`, `/bootstrap` | semua | — | tim, personel, `reference_codes`, `penyulangs`, `shifts` | — | 401, 403 nonaktif | Selesai | session tests |
| GET | `/dashboard` | POSKO | — | blok shift, APKUK, PASILA, P0 | — | 403 role lain | Selesai | `beranda_screen_test` |
| GET | `/work-feed` | POSKO/HARSUS/ROW | `scope,status,work_date,page` | WO + `target_revision,work_cycle,priority_requeued` | — | 403 | Selesai | `work_order_read_api_test`, `wp04_revision_test` |
| GET | `/work-orders/{id}` | idem | — | detail + `reports[]` (versi), `reschedules`, `escalations`, `issues` | — | 404 luar cakupan | Selesai (label versi laporan WP-04 baru) | `daftar_wo_module_test`, `wo_versions_and_escalation_recon_test` |
| GET | `/work-orders/{id}/media/{media}` | idem | — | berkas foto | — | 404 | Tidak dipakai (foto riwayat belum ditampilkan) | — |
| POST | `/work-orders/{id}/start` | idem | opsional `target_revision,work_cycle` | WO `DIKERJAKAN` | — | 409 `WO_TARGET_CHANGED`/`WO_CYCLE_CHANGED`/`WO_TARGET_REVISION_REQUIRED` | Selesai | `wp04_revision_test` |
| POST | `/work-orders/{id}/reports` | idem | multipart + revisi + (ROW) `vegetation_*` | `report_id`, status verifikasi | vegetasi: `ROW_REPORT_VEGETATION_REQUIRED` | 409, 413, 422, 503 `VEGETATION_SCHEMA_UNAVAILABLE` | Selesai | `outbox_sync_engine_test`, `row_flow_test`, `vegetation_test` |
| POST | `/work-orders/{id}/reschedules` | idem | `reason_code,note,proposed_work_date,proposed_shift_code`+revisi | `status: EFEKTIF` | — | 409, 422 | Selesai (aturan baru: langsung efektif) | `reschedule_escalation_contract_test` |
| POST | `/work-orders/{id}/escalations` | idem | tim/jenis tujuan, alasan, catatan, opsional `escalation_kind` | `escalation_id,status,escalation_kind,child_work_order_id` | `escalation_kind` butuh flag P0 lapangan (422 bila mati) | 409, 422 | Selesai | `reschedule_escalation_contract_test` |
| POST | `/work-orders/{id}/issues` | idem | `issue_type,description`+revisi | `issue_id` | — | 409 | Selesai | `wp04_revision_test` |
| GET | `/work-orders/{id}/reports/by-client-request-id/{key}` | idem | — | `submission_status: DITERIMA` | — | 404 = belum pasti | Selesai | `submission_reconciliation_test` |
| GET | `/work-orders/{id}/escalations/by-client-request-id/{key}` | idem | — | status, kategori, `child_work_order_id` | — | 404 | Selesai (baru) | `wo_versions_and_escalation_recon_test` |
| GET | `/pasila`, `/pasila/{id}` | POSKO | — | sesi + `readiness` | — | 403 | Selesai (+ readiness dari server) | `pasila_flow_test`, `p0_field_test` |
| POST | `/pasila/{id}/findings`, `/nil-report`, `/close` | POSKO | multipart/JSON | temuan/nihil/penutupan | — | 409, 422 | Selesai | `pasila_flow_test` |
| GET | `/pasila/{id}/findings/by-client-request-id/{key}` | POSKO | — | `DITERIMA` + `follow_ups[]` | — | 404 | Selesai | `submission_reconciliation_test` |
| GET | `/p0`, `/p0/{id}` | POSKO | — | P0 + `monitoring_stage`, `origin`, `source_work_order`, `field_finding`; `pasila_session` bisa `null` | — | 403 | Selesai | `p0_flow_test`, `p0_field_test` |
| POST | `/p0` | POSKO | `source_type,source_id,description,latitude,longitude,asset_label?,section?,occurred_at?` | P0 + WO baru | `P0_FIELD_WORKFLOW_ENABLED` | 403 `FIELD_P0_DISABLED`, 422 | Selesai | `p0_field_test` |
| POST | `/p0/{id}/to-finding` | POSKO | `reason,notes?,lat/lon?,photos_before/after` | temuan lapangan | idem | 403, 409 | Selesai | `p0_field_test` |
| GET | `/p0/by-client-request-id/{key}`, `/p0/{id}/findings/by-client-request-id/{key}` | POSKO | — | `DITERIMA` | tanpa flag | 404 | Selesai (baru) | `p0_field_test` |
| GET | `/p0/{id}/media/{media}` | POSKO | — | foto | — | 404 | Tidak dipakai | — |
| GET | `/incidents` | POSKO | `recovery_status,page` | daftar + `meta.available` | baca tanpa flag | 403 `INCIDENT_POSKO_ONLY` | Selesai | `incident_flow_test`, `incident_screens_test` |
| POST | `/incidents` | POSKO | multipart (lihat WP-06 §1) | detail laporan, 201 | `INCIDENT_REPORTING_ENABLED` | 403 `INCIDENT_REPORTING_DISABLED`, 503 `INCIDENT_SCHEMA_UNAVAILABLE`, 413, 422 | Selesai | idem |
| GET | `/incidents/{id}` | POSKO | — | detail + `history[]` + `media[]` | — | 404 | Selesai | idem |
| POST | `/incidents/{id}/recovery` | POSKO | `client_request_id,recovered_at,actions_taken?,photos[]` | detail, **200** | flag | 409 `INCIDENT_ALREADY_RECOVERED`/`INCIDENT_CLOSED` | Selesai | idem |
| POST | `/incidents/{id}/corrections` | POSKO | field koreksi + `note` | detail, **200** | flag | 409 `INCIDENT_NOT_CORRECTABLE` | Selesai | idem |
| GET | `/incidents/by-client-request-id/{key}` | POSKO | — | detail (+ `matched_event`) | tanpa flag | 404 | Selesai | idem |
| GET | `/incidents/{id}/media/{media}` | POSKO | — | foto | — | 404 | Tidak dipakai (hanya jumlah foto) | — |
| GET | `/vegetation/{idPohon}/observations` | ROW, INSPEKSI | — | observasi + `meta.available,note` | skema WP-05 | 403 role lain | Sebagian (layar ada di detail WO ROW; belum di menu INSPEKSI) | `vegetation_test` |
| GET/POST | `/inspections` | INSPEKSI | multipart | kunjungan | — | 403, 422 | Selesai (karya Radit sebelumnya; vegetasi per temuan **belum**) | `inspection_api_test`, `inspection_draft_store_test` |
| GET | `/inspections/by-client-request-id/{key}` | INSPEKSI | — | `DITERIMA` + temuan | — | 404 | Selesai | `submission_reconciliation_test` |

## 4. Matriks workflow per role

| Workflow | Role | Status | Catatan |
|---|---|---|---|
| APKUK: terima, detail, navigasi Maps, mulai, personel, foto sebelum/sesudah, laporan, selesai/verifikasi | POSKO | Selesai | Target APKUK dibaca dari `target.label` + koordinat; aplikasi tidak memakai ID baris SPS, sehingga target legacy, temuan INSPEKSI, maupun internal diperlakukan sama |
| Reschedule langsung efektif | POSKO | Selesai | Label "Berlaku langsung"; status legacy `MENUNGGU_ACC`/`DISETUJUI`/`DITOLAK` tetap terbaca. Jadwal akhir selalu dari server |
| PASILA: sesi, detail, temuan, nihil, tutup, histori | POSKO | Selesai | Kartu **kesiapan** dari server (`code`, `reason`, WO penghalang). Aplikasi tidak menghitung kelayakan |
| P0 dari WO harian atau sesi PASILA, tanpa ACC awal | POSKO | Selesai (flag server mati: kiriman ditahan) | Tombol "Buat P0 dari WO ini" hanya untuk WO APKUK yang sudah dimulai; tombol "Buat P0 dari sesi ini" di sesi PASILA |
| P0 tidak tuntas → temuan lapangan | POSKO | Selesai | WO jadi "Selesai Diteruskan" dan **tidak** disebut selesai fisik |
| P0 legacy / `pasila_session` null | POSKO | Selesai | Tampil "P0 dari WO harian"; tombol "Buka sesi PASILA" disembunyikan |
| Limpahan UTAMA / INDEPENDEN | POSKO, HARSUS, ROW | Sebagian | Petugas dapat memilih kategori (default: TL yang menentukan). Hubungan parent/child **tidak dapat ditampilkan** dari detail WO (D1/B1) |
| Laporan Gangguan: buat, pulih, koreksi, rekonsiliasi | POSKO | Selesai | Berdiri sendiri; dua status ditampilkan terpisah; tab "Gangguan" |
| INSPEKSI: kunjungan, banyak temuan, foto, GPS, draf offline, riwayat | INSPEKSI | Selesai (karya Radit) | Riwayat tidak menampilkan status validasi (B3). Vegetasi per temuan belum |
| ROW: target, tindakan RABAS/PANGKAS/TEBANG, personel, foto, kondisi, jarak + satuan M/CM, catatan | ROW | Selesai | Kontrak vegetasi `vegetation_contract=1` selalu dikirim (kondisi, jarak, satuan wajib). Riwayat observasi per ID POHON |
| HARSUS: WO manual/limpahan, detail aset, mulai, foto, laporan, histori | HARSUS | Selesai | Tidak memakai asumsi keypoint SPS; target dibaca generik |
| Ganti target / buka kembali / koreksi laporan | semua WO | Selesai | `target_revision` dan `work_cycle` dibekukan di outbox; 409 ditahan tanpa retry; draf per target/siklus |

## 5. Perubahan implementasi

Berkas baru:

- `mobile/lib/features/incidents/` — `data/incident_models.dart`, `data/incident_api.dart`, `data/incident_submitter.dart`, `screens/incident_list_screen.dart`, `screens/incident_detail_screen.dart`, `screens/incident_form_screen.dart`
- `mobile/lib/features/posko/data/p0_field.dart`, `mobile/lib/features/posko/home/p0_field_forms.dart`
- `mobile/lib/features/reports/data/vegetation_report.dart`
- `mobile/lib/features/vegetation/vegetation_observations.dart`

Berkas diubah (ringkas): `api_client.dart` (kode mesin `errors.code`, `current`, `isStaleWorkOrder`, `isFeatureDisabled`, `isSchemaUnavailable`); `outbox_sync_engine.dart` (409 WP-04 ditahan, 403 `*_DISABLED` ditahan, `Retry-After` untuk 503, status 200 untuk pemulihan/koreksi, jenis kiriman baru); `submission_reconciliation.dart` (limpahan, gangguan, P0); model/pembaca WO (revisi, siklus, `priority_requeued`); submitter WO (revisi di payload mulai, laporan, reschedule, limpahan, kendala); `work_order_actions.dart` (deteksi kiriman basi); `work_report_screen.dart` (vegetasi, kunci draf per revisi/siklus, draf lama tidak dipakai otomatis); `detail_wo_screen.dart`, `pasila_screens.dart`, `p0_screen.dart`, `wo_request_screen.dart`, `wo_request.dart`, `sync_queue_screen.dart`, `role_menu.dart`, `role_shell.dart`, `app_scope.dart`, `actual_location_field.dart` (judul dapat diatur), `inspection_screen.dart` (waktu riwayat WIB).

Perilaku penting:

1. **Revisi/siklus (WP-04).** Nilai diambil dari WO saat petugas menyiapkan kiriman dan dibekukan di payload outbox. Bila server belum mengirim revisi (server lama), field tidak dikirim.
2. **409 WP-04** (`WO_TARGET_CHANGED`, `WO_CYCLE_CHANGED`, `WO_TARGET_REVISION_REQUIRED`): kiriman ditahan sebagai "perlu tindakan" dengan petunjuk berbahasa Indonesia, **tidak di-retry**, kunci tidak diganti otomatis, foto dan payload tetap ada. Tombol "Kirim ulang" disembunyikan untuk kiriman ini. Detail WO menampilkan peringatan bila ada kiriman tertunda untuk target/siklus lama.
3. **Draf per target/siklus.** Kunci draf mendapat akhiran `-r{revisi}c{siklus}` hanya bila revisi atau siklus > 1 (draf lama revisi 1 tetap terbaca). Draf dari target/siklus lama **tidak dipakai atau dikirim otomatis**: tampil kartu "Ada draf untuk target atau siklus sebelumnya" dengan pilihan "Salin isian" (hanya teks; foto lama tidak dipindah) atau "Buang draf" (dengan konfirmasi). Tidak ada penghapusan diam-diam.
4. **403 `*_DISABLED`** (fitur backend mati): kiriman ditahan dengan pesan jelas; setelah Rafi mengaktifkan flag, petugas menekan "Kirim ulang" dengan kunci dan payload yang sama. Dibedakan dari 403 role dan 403 akun nonaktif.
5. **503 `*_SCHEMA_UNAVAILABLE`**: dicoba lagi memakai `Retry-After` bila ada.
6. **Gangguan.** Tidak ada WO dibuat dari aplikasi. Penyebab opsional ("Belum diketahui"); APKT tidak diisi bila kosong; GPS opsional dan berpasangan. Aplikasi tidak menghitung durasi (hanya menampilkan `duration_minutes` dari server) dan tidak mengubah riwayat.
7. **Vegetasi.** Hanya kondisi aktual (teks, jarak mentah, satuan). Tidak ada batas aman, laju tumbuh, DT8, tanggal bahaya, atau klasifikasi risiko. Hanya observasi `TERVALIDASI` ditandai "dapat dibaca sebagai kondisi acuan".

## 6. Feature flag dan prasyarat server

Bootstrap tidak menampilkan flag, jadi Flutter membedakan keadaan dari kode galat, bukan dari tebakan.

| Kemampuan | Dibutuhkan di server | Bila belum aktif, Flutter menampilkan |
|---|---|---|
| Laporan Gangguan (tulis) | migrasi WP-06 + `INCIDENT_REPORTING_ENABLED=true` | Daftar: "modul belum tersedia" (`meta.available=false`). Kirim: ditahan dengan pesan fitur belum aktif |
| P0 lapangan, jenis limpahan UTAMA/INDEPENDEN | migrasi WP-03 + `P0_FIELD_WORKFLOW_ENABLED=true` | Kiriman ditahan (403 `FIELD_P0_DISABLED`); jenis limpahan ditolak 422, petugas kirim ulang tanpa jenis |
| Revisi target/siklus kerja | migrasi WP-04 (tanpa flag) | Server lama: field tidak dikirim |
| Observasi vegetasi | migrasi WP-05 | Kirim membawa field → 503 `VEGETATION_SCHEMA_UNAVAILABLE` (ditahan, dicoba lagi); riwayat → `meta.available=false` |
| Vegetasi wajib bagi semua laporan ROW | `ROW_REPORT_VEGETATION_REQUIRED` (fase 2) | Tidak perlu: build ini sudah selalu mengirim kontrak 1 |
| Generator PASILA / opener otomatis | flag WP-02 | Kartu kesiapan menampilkan `WAITING_GENERATOR` dsb. dari server |

## 7. Pengujian

Semua pengujian di bawah memakai **server tiruan (`MockClient`/`FakeWoServer`)**. Tidak ada satu pun yang menyentuh backend nyata.

Hasil akhir 15 Desember 2026: `flutter analyze` → **No issues found**; `flutter test` → **532 lulus, 0 gagal**. Sebelum pekerjaan ini: 446 lulus + 1 gagal (tes *flaky* `wo_request_flow_test` yang lulus bila dijalankan sendiri).

Catatan lingkungan: run penuh sempat macet karena **disk C: penuh** (sisa 0,4 GB, galat "Free up space" dari alat uji Flutter), bukan karena tes. Cache build `mobile/build/app/intermediates` (yang bisa dibuat ulang) dihapus untuk melanjutkan.

**Build APK debug:** berhasil (`flutter build apk --debug`, 200 MB, 22:45). Namun tiga perubahan kecil terakhir (rekonsiliasi limpahan, label versi laporan, format waktu riwayat INSPEKSI) diedit saat build berjalan, jadi APK itu **mungkin belum memuatnya**. Bangun ulang memerlukan ±2 GB ruang kosong; di mesin ini hanya ±0,5 GB tersedia. Bangun ulang sebelum dipasang ke HP.

Cakupan baru (file uji ditambah pada pekerjaan ini):

| File | Fokus |
|---|---|
| `test/features/incidents/incident_flow_test.dart` | model status terpisah, validasi, outbox, 403/503/409, 200 vs 201, rekonsiliasi (termasuk `matched_event`) |
| `test/features/incidents/incident_screens_test.dart` | layar daftar/detail/form, termasuk layar 320 px, tersimpan ke outbox |
| `test/core/sync/wp04_revision_test.dart` | parsing revisi, payload dibekukan, 409 ditahan tanpa retry dengan foto utuh, kiriman basi |
| `test/features/posko/p0_field_test.dart` | P0 `pasila_session` null, `MENJADI_TEMUAN`, outbox P0, `FIELD_P0_DISABLED`, rekonsiliasi P0, readiness |
| `test/features/vegetation/vegetation_test.dart` | kontrak vegetasi, validasi jarak/satuan, riwayat, `available=false` |
| `test/features/work_orders/reschedule_escalation_contract_test.dart` | `EFEKTIF`, status legacy, kategori limpahan |
| `test/features/work_orders/wo_versions_and_escalation_recon_test.dart` | versi laporan WP-04, rekonsiliasi limpahan |
| `test/integration/row_flow_test.dart` (diperbarui) | alur ROW offline dengan jarak + satuan |

Skenario yang diminta dan padanan tesnya:

1. APKUK legacy/internal — target dibaca generik (`work_order_read_api_test`, `daftar_wo_module_test`). Tidak ada asumsi ID SPS.
2. Reschedule efektif — `reschedule_escalation_contract_test`.
3. Readiness PASILA — `p0_field_test` (parsing) dan kartu di `pasila_screens.dart`.
4. P0 tanpa PASILA — `p0_field_test`.
5. P0 jadi temuan — `p0_field_test`.
6. Limpahan UTAMA/INDEPENDEN — `reschedule_escalation_contract_test`, rekonsiliasi di `wo_versions_and_escalation_recon_test`.
7. INSPEKSI dan temuan — `inspection_api_test`, `inspection_draft_store_test`.
8. ROW dan observasi — `row_flow_test`, `vegetation_test`.
9. HARSUS aset internal — tidak ada asumsi keypoint; tes umum WO.
10. Gangguan hingga pulih dan koreksi — `incident_flow_test`.
11. Stale revisi — `wp04_revision_test`.
12. Siklus dibuka kembali — `wp04_revision_test` (`WO_CYCLE_CHANGED`).
13. Rekonsiliasi timeout — `incident_flow_test`, `p0_field_test`, `submission_reconciliation_test`.
14. Isolasi role/akun — `role_navigation_test`.
15. Persistensi offline — `outbox_sync_engine_test`, `work_report_draft_test`.
16. Foto dan batas ukuran — `photo_attachment_controller_test`, `outbox_sync_engine_test` (413), batas 6 MB per kiriman pada validasi gangguan/P0.

## 8. Pengujian perangkat nyata dan live

| Tahap | Status |
|---|---|
| HP Android fisik | **Belum.** Tidak ada perangkat terhubung saat pengerjaan |
| Emulator | Belum |
| Live dengan backend Rafi | **Belum.** Tidak ada koneksi ke server Rafi dari sesi ini; tidak ada transaksi dibuat |
| Mock/isolated | Selesai (lihat §7) |

Jangan menyimpulkan bahwa Laporan Gangguan, P0 lapangan, atau vegetasi sudah terbukti berjalan di perangkat sebelum §10 dijalankan.

## 9. Batasan dan hal yang belum dikerjakan (jujur)

1. **Vegetasi per temuan INSPEKSI** (WP-05 §2: `findings.N.vegetation_*`) belum ada di form INSPEKSI.
2. **Riwayat vegetasi** hanya dapat dibuka dari detail WO ROW, belum dari menu INSPEKSI.
3. **Label "Perlu koreksi"** untuk temuan INSPEKSI belum ada; riwayat INSPEKSI tidak menampilkan status validasi (B3).
4. **Hubungan parent/child limpahan** tidak dapat ditampilkan dari detail WO (B1).
5. **Foto bukti dari server** (`/work-orders/{id}/media`, `/incidents/{id}/media`, `/p0/{id}/media`) belum ditampilkan; hanya jumlah foto.
6. **Cache offline** daftar gangguan belum ada (daftar kosong saat offline); laporan yang dibuat tetap aman di outbox dan tampil sebagai "kiriman belum diterima".
7. **Pilihan jenis limpahan** memakai konstanta `UTAMA`/`INDEPENDEN` karena API tidak mengirim daftar.
8. **Bootstrap tidak memuat flag**, jadi aplikasi tidak dapat menyembunyikan fitur yang dimatikan sebelum petugas mencoba; ini dipilih daripada menebak.
9. AI Assistant/Ollama **tidak** dikerjakan (sesuai instruksi).

## 10. Rencana integrasi bersama Rafi

### Tahap 1 — hanya baca (tanpa persetujuan khusus)

- [ ] Rafi dan Radit menyepakati jalur jaringan privat (Wi-Fi sama atau tunnel privat). **Jangan** membuka API atau PostgreSQL ke publik.
- [ ] Server dijalankan dengan `backend/scripts/serve-lan.ps1` (bukan `artisan serve`). `GET {BASE}/up` dari browser HP → 200.
- [ ] Build APK dengan `--dart-define=ULP_API_BASE_URL=<alamat yang disepakati>` (lihat §11).
- [ ] Login tiap role: POSKO, HARSUS, INSPEKSI, ROW. Menu sesuai role; tidak ada menu AI.
- [ ] `GET /bootstrap`: shift, personel, `penyulangs`, `reference_codes` terbaca.
- [ ] POSKO: Beranda, daftar WO, detail WO (lihat `target_revision`/`work_cycle` di data), PASILA (kartu kesiapan), P0 (termasuk P0 `pasila_session` null bila ada), tab Gangguan (daftar; mungkin "belum tersedia").
- [ ] ROW/HARSUS: daftar pekerjaan dan histori.
- [ ] INSPEKSI: histori.
- [ ] Catat setiap perbedaan antara layar dan data server (tanpa mengubah data).

### Tahap 2 — **hanya setelah izin Rafi**, semua transaksi ditandai `UJI INTEGRASI` dan dicatat ID-nya

- [ ] Penugasan uji → mulai → foto → laporan APKUK; validasi TL lintas role.
- [ ] Reschedule langsung efektif; jadwal baru tampil dari server.
- [ ] Setelah Rafi mengaktifkan `P0_FIELD_WORKFLOW_ENABLED` di lingkungan uji: P0 dari WO, P0 dari PASILA, P0 → temuan, limpahan INDEPENDEN dan UTAMA.
- [ ] Setelah migrasi WP-06 dan `INCIDENT_REPORTING_ENABLED`: laporan gangguan berlangsung → pemulihan → minta koreksi TL → koreksi.
- [ ] Setelah migrasi WP-05: laporan ROW dengan jarak M dan CM; riwayat observasi.
- [ ] WP-04: TL mengganti target setelah HP mengunduh WO → kirim laporan offline lama → 409 `WO_TARGET_CHANGED`; buka kembali WO → 409 `WO_CYCLE_CHANGED`; koreksi laporan → detail menampilkan versi berlaku.
- [ ] Timeout: matikan jaringan saat kirim → pastikan rekonsiliasi dan **tidak ada duplikat** (cek halaman Admin Rekonsiliasi Kiriman).
- [ ] Foto besar: kirim di atas batas → 413 ditangani tanpa kunci baru.

## 11. Build dan jalankan Android

```powershell
cd mobile
flutter pub get
flutter analyze
flutter test
flutter build apk --debug --dart-define=ULP_API_BASE_URL=http://<alamat-server-disepakati>:8000/api/v1/mobile
# Instal ke HP (USB debugging aktif):
flutter install -d <id-perangkat>
```

- Alamat API **tidak** di-hardcode; diatur saat build lewat `ULP_API_BASE_URL`. Build rilis mewajibkan HTTPS; build debug mengizinkan HTTP.
- Berpindah dari server development ke domain cloud cukup mengganti nilai `--dart-define`; logika bisnis tidak berubah.
- Token disimpan di penyimpanan aman perangkat, tidak di repositori.
- Database lokal hanya untuk cache, draf, dan outbox. Basis data operasional ada di PostgreSQL backend.
- Peringatan Gradle 8.14.3 / AGP 8.13.1 "akan segera tidak didukung" muncul saat build; bukan kegagalan.

## 12. Laporan defect/usulan untuk backend (tidak mengubah backend)

Tidak ada perubahan pada source atau database Rafi. Berikut temuan dari membaca source `d4fa957`.

**B1 — Detail WO tidak memuat jenis dan WO anak limpahan** · Severity: sedang
- Endpoint: `GET /work-orders/{id}` (`WorkOrderController::detail`, array `escalations`).
- Yang diharapkan: handover WP-03/WP-02 menyatakan kategori dan `child_work_order_id` tersedia; spesifikasi UAT meminta hubungan parent/child ditampilkan.
- Yang terjadi: `escalations[]` hanya `{id,status,target_team_type,target_work_type,review_note}`. `escalation_kind` dan `child_work_order_id` hanya muncul di respons `POST` dan rekonsiliasi.
- Reproduksi (lingkungan dev yang sah): ajukan limpahan UTAMA lalu `GET` detail WO induk; bandingkan dengan respons `POST` atau `/escalations/by-client-request-id`.
- Usulan: tambahkan `escalation_kind`, `child_work_order_id`, dan `child_work_order.code/status` (aditif) ke `escalations[]`, dan blok `parent_work_order` pada WO anak.

**B2 — Jenis target ROW tidak diketahui klien** · Severity: rendah–sedang
- Endpoint: `GET /work-feed`, `GET /work-orders/{id}` (`target`).
- Yang diharapkan: klien dapat memutuskan apakah ID POHON wajib diisi.
- Yang terjadi: hanya `target.label`; `target_key` (`POHON:<id>`) tidak dikirim.
- Dampak: field ID POHON di aplikasi dibuat opsional; salah isi baru ketahuan lewat 422 setelah laporan dibekukan di outbox (menjadi `REJECTED_VALIDATION`, harus dibuat ulang).
- Usulan: tambahkan `target.type` (`POHON`/`LOKASI`) dan `target.id_pohon` (aditif).

**B3 — Riwayat INSPEKSI tanpa status validasi** · Severity: sedang
- Endpoint: `GET /inspections`.
- Yang diharapkan: "Histori dan status validasi" terlihat di aplikasi (kebutuhan UAT).
- Yang terjadi: item hanya `id,code,visited_at,has_finding,finding_count`; tidak ada `findings_by_validation_status` maupun `client_request_id`, sehingga klien tidak dapat memanggil rekonsiliasi per kunjungan untuk mendapatkannya.
- Usulan: tambahkan `findings_by_validation_status` (sudah dihitung di rekonsiliasi) dan `client_request_id` ke item daftar (aditif).

**B4 — Flag fitur tidak terlihat oleh klien** · Severity: rendah
- Endpoint: `GET /bootstrap`.
- Yang terjadi: tidak ada blok `features` (mis. `incident_reporting`, `field_p0`, `escalation_kind`). Klien hanya tahu setelah 403/422/503.
- Usulan: blok `features` boolean (aditif) agar menu/pilihan yang dimatikan dapat disembunyikan.

**B5 — Rekonsiliasi gangguan tidak seragam** · Severity: rendah
- Endpoint: `GET /incidents/by-client-request-id/{key}`.
- Yang terjadi: tidak memuat `submission_status` seperti tiga endpoint rekonsiliasi lain. Klien membedakan pemulihan/koreksi lewat `matched_event`.
- Usulan: tambahkan `submission_status: "DITERIMA"` agar kontrak seragam.

## 13. Checklist UAT (bagi pihak PLN saat pemaparan)

- [ ] Tiap role login dan melihat menu yang benar; tidak ada menu AI.
- [ ] POSKO: APKUK dari awal sampai selesai; reschedule; PASILA dan alasan belum tersedia; P0; gangguan sampai pulih dan koreksi.
- [ ] INSPEKSI: kunjungan dengan beberapa temuan dan foto; kerja tanpa sinyal; kirim saat sinyal kembali.
- [ ] ROW: pekerjaan selesai dengan jarak dan satuan; riwayat vegetasi.
- [ ] HARSUS: WO manual dan hasil limpahan.
- [ ] Matikan jaringan saat kirim: data tetap, tidak ada duplikat setelah sinyal kembali.
- [ ] Tanggal/jam tampil WIB; angka berformat Indonesia; tidak ada data contoh tampil sebagai data PLN.
- [ ] Layar tidak meluber di HP kecil; tombol berfungsi.
