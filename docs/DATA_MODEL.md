# DATA MODEL SPECIFICATION
## Sistem Pengelolaan Pekerjaan Jaringan Distribusi — ULP Sribhawono

**Version:** v3.0 — 8 Oktober 2026  
**RDBMS:** PostgreSQL canonical server; SQLite Android untuk cache/outbox, bukan replika  
**Status:** IMPLEMENTED vs PLANNED dibedakan; ini rancangan logis, belum migration final

# 1. Prinsip dan status nyata

1. **Jangan reset atau recreate DB lama.** Migration applied historis tidak ditulis ulang; gunakan migration baru, uji dan backup sebelum deploy.
2. **Raw staging bukan canonical asset.** Raw dijaga untuk provenance/import, canonical diverifikasi lewat mapping.
3. **Penyulang–Posko many-to-many, Section ownership explicit.** Jangan atribusi aset otomatis hanya dari pivot.
4. **History immutable by default:** kerja/foto/event lama tidak ditimpa; koreksi ADMIN menulis old/new + alasan.
5. **Link lintas domain stabil:** aset, PASILA, P0, WO, gangguan, temuan, media, petugas saling merujuk dengan foreign key.
6. **Jangan menebak data hilang:** pusat punya coverage belum jelas; simpan null + verification/provenance status.
7. **Role spesifik:** ADMIN Web; 4 role lapangan Android. Account ≠ Petugas. Device-limit masih TBD.

# 2. Tabel yang ada di repository (IMPLEMENTED)

| Kelompok | Nama | Status |
|---|---|---|
| Staging | apkuk_source_rows | Migration & importer |
| Staging | asset_source_rows | Migration & importer (10 kolom ASSET_RAW; lihat SOURCE_IMPORT_RUNBOOK.md) |
| Staging | vegetasi_source_rows | Migration & importer (lihat SOURCE_IMPORT_RUNBOOK.md) |
| Staging | gangguan_source_rows | Migration & importer |
| Staging | section_pic_source_rows | Migration & importer |
| Staging | master_posko_source_rows | Migration & importer V2C.1; snapshot tepat enam identitas SPS |
| Staging | keypoint_source_rows | Migration & importer |
| Master | poskos | Migration + sync |
| Mapping identitas | posko_external_identifiers | V2C.1; external code per source ke UUID Posko, FK restrict dan unique dua arah |
| Master | penyulangs | Migration + sync |
| Pivot | posko_penyulang | Migration + sync |
| Auth | users, password_reset_tokens, sessions | Default Laravel skeleton, belum RBAC final |
| Operasional | work_orders, work_order_apkuk_targets, work_order_status_logs, work_order_reschedules, work_order_reports, work_order_report_personnel, work_order_media | Migration 20 Okt 2026 (branch `feat/workflows-v3-foundation`); WO APKUK manual Admin aktif. Status: DITUGASKAN, DIKERJAKAN, MENUNGGU_VERIFIKASI, RESCHEDULE_DIAJUKAN, DIJADWALKAN_ULANG, SELESAI, SELESAI_DITERUSKAN, DIBATALKAN; "terlambat" dihitung dari `due_at` WO aktif |
| Shift & generator | shift_instances, apkuk_generation_runs, apkuk_shift_allocations, work_orders.generation_run_id | Migration Batch B2 (29 Okt 2026, belum di production): identitas shift per hari operasional, log pratinjau/generate (ringkasan per Posko, kandidat ditahan, rincian kategori laporan `breakdown`), alokasi kuota per Posko per shift (beku setelah generate), provenance WO SYSTEM |
| Koreksi data | apkuk_section_overrides | Migration Batch B1 (29 Okt 2026, belum di production): koreksi Section internal Admin untuk laporan APKUK ber-Section kosong/DUMMY; nilai sumber `apkuks.section` tidak diubah, riwayat di `audit_logs` |

Checkpoint historis: 6 Posko, 16 Penyulang, 26 relasi. Snapshot raw angka dapat berubah setelah reimport; 73 tests / 274 assertions adalah laporan sebelumnya, bukan hasil re-run pada revisi ini.

# 3. Master & reference (PLANNED)

| Entity usulan | Kolom/relasi esensial | Keterangan |
|---|---|---|
| sections | id, penyulang_id, posko_id, kode/nama, start/end keypoint refs, status, geometry optional | Definisi segmen/batas dari data resmi; validasi dulu |
| assets | id, asset_type, external_id, name, penyulang_id, section_id, posko_id, lat/lon, status, verified_at, source | Identitas canonical; spesifikasi berbeda per jenis bisa JSON/tabel detail |
| asset_identifiers | asset_id, source_system, raw_identifier, confidence | Matching alias legacy/duplikat |
| vegetations | id, asset/section/penyulang refs, lat/lon, type, last_action_at, risk fields | Terkait WO ROW; lokasi bisa belum lengkap |
| apkuk_installations | id, asset_id, installed_quantity, installed_at, source_wo_id, state | Jangan menyamakan WO count dengan unit fisik |
| petugas | id, code, name, role/team_id, active, effective dates | Pelaksana manusia; dropdown sesuai tim |
| teams | id, type, posko_id nullable, active | Akun team scoped |
| users | id, role, team_id nullable, username/login, credential, active | Admin Web terpisah, tim mobile scoped |
| shift_assignments | id, team_id, shift_code, effective_from/to | Personel tim tetap, penugasan shift berubah |
| shift_instances | id, posko_id, work_date, shift_code, starts_at, ends_at | Unique per posko + work date + shift |
| reference_codes | id, category, code, label, role_scope, active, effective_from/to | Temuan, tindakan, jenis pekerjaan, alasan reschedule, dll |
| app_configs | config_key, value, effective_at, updated_by | Parameter shift/ranking, bukan magic numbers |

Belum diputuskan: tipe teknis serial aset per kategori, master referensi kode final, dan model topology Section paling akurat dari pusat.

# 4. Operasional (PLANNED)

| Entity | Kolom/relasi inti | Aturan |
|---|---|---|
| work_orders | id, source, team_type, work_type, target_asset_id/vegetation_id, section_id, penyulang_id, posko_id, shift_instance_id nullable, due_at, status, parent_wo_id nullable | POSKO APKUK; HARSUS PEKERJAAN_KHUSUS; ROW RABAS/PANGKAS/TEBANG |
| work_order_results | work_order_id, action_code, physical_apkuk_quantity nullable, outcome, occurred_at, received_at | Jumlah APKUK fisik bukan jumlah WO |
| pasila_sessions | **Dibangun B3.1:** id, code, shift_instance_id, posko_id, status, section_status (MENUNGGU_PENENTUAN/REKOMENDASI_SISTEM/DITETAPKAN_ADMIN), penyulang_id, section_key, section_name, section_hold_reason, recommendation (json), penetapan Admin, opened_at/trigger | Unik per shift_instance + Posko; dibuka awal shift; Section hanya dari `SectionPoskoMap` (kontrak: SECTION_REFERENCE_CONTRACT.md) |
| pasila_findings | **Dibangun B3.2:** id, pasila_session_id, sequence (unik per sesi), posko_id, penyulang_id, section_key/section_name (Section terverifikasi milik Posko saat dicatat), finding_code (reference_codes PASILA_FINDING), description, keypoint_id/asset_label opsional, lat/lon wajib + akurasi + coordinate_source, occurred_at/received_at, status, pengirim (tim/akun), client_request_id unik; `pasila_finding_media` dan `pasila_finding_personnel` (roster) per temuan | **Satu temuan satu GPS/foto/petugas**; dirujuk P0 kelak |
| pasila_nil_reports | **Dibangun B3.2:** id, pasila_session_id (unik), note, lat/lon, occurred_at/received_at, status AKTIF/DIGANTIKAN_TEMUAN, superseded_by_finding_id, pengirim, client_request_id; `pasila_nil_report_personnel` | Laporan nihil eksplisit; bukan temuan; daftar temuan kosong ≠ nihil |
| pasila_closures | **Dibangun B3.4:** id, pasila_session_id (unik), outcome ADA_TEMUAN/NIHIL, finding_count, pasila_nil_report_id (FK, bila nihil), note, lat/lon/akurasi opsional, personnel (json roster), snapshot (json: laporan patroli, kewajiban P0, WO APKUK saat ditutup), occurred_at/received_at, pengirim (tim/akun), client_request_id unik | Satu penutupan per sesi, tidak ditulis ulang; `pasila_sessions.status` → DITUTUP. Temuan yang tiba kemudian tetap tersimpan dan ditandai (dihitung, bukan disimpan) |
| p0_items | **Dibangun B3.3:** id, code, pasila_session_id + sequence (unik), posko_id, penyulang_id, section_key/section_name (dari sumber, terverifikasi milik Posko), origin SYSTEM/ADMIN, source_type PASILA_FINDING/INSPECTION_FINDING + FK sumber, active_source_key (unik; dikosongkan saat ditolak), source_snapshot, description, recommendation (json, `is_machine_learning`), approval_status MENUNGGU_ACC/DISETUJUI/DITOLAK/TIDAK_PERLU, replacement_status TIDAK_PERLU/WAJIB/TERPENUHI, replaces_p0_item_id (unik), work_order_id (unik), peninjau | Usulan terpisah dari WO aktif; pekerjaan = WO `work_type` P0 (tim POSKO, target lokasi sumber); petugas aktual dicatat di laporan WO |
| inspections | id, team_id, section_id, visit_at, has_finding, no_finding_record, status | No finding tersimpan jujur |
| inspection_findings | id, inspection_id, asset_id nullable, lat/lon, finding_code, validation_status, suggested_target_team | ACC Admin sebelum canonical |
| vegetation_risk_evaluations | id, vegetation_id, computed_at, score, due_reason, algorithm_version | Formula/cycle TBD |
| work_routes | id, route_type, team_id, work_date, section_id nullable, status | Cluster satu area/rute |
| work_route_stops | id, route_id, work_order_id, sequence, lat/lon snapshot | Banyak WO ROW/hari; titik APKUK |
| work_reschedules | id, origin_work_type/id, requested_by, from/to date, reason_code, note, status, created_at | **Dropdown reason + manual note wajib** |
| work_escalations | id, source_type/id, target_team_type, reason_code, requested_by, admin_decision, reviewed_by, child_wo_id | ACC → source SELESAI_DITERUSKAN dan child WO |
| approvals | id, entity_type/id, kind, decision, reviewer_id, reviewed_at, note nullable | System P0 proposal, finding inspeksi, escalation |
| work_participants | entity_type/id, petugas_id, assigned_at | Relasi tim/petugas aktual sesuai kegiatan |
| notifications | id, recipient_user/team_id, type, payload, delivery/status | Hanya relevan jika akun login; device policy TBD |

Tabel polimorfik di atas **desain logis**, bukan nama final yang memaksa implementasi: final migration boleh memilih junction eksplisit demi FK dan integritas.

# 5. Gangguan, aset, foto dan audit (PLANNED)

| Entity | Kolom esensial | Tujuan |
|---|---|---|
| disturbance_events | id, occurred_at, lat/lon_kejadian, penyulang_id, section_id nullable, cause/status, source | Marker Maps **lokasi kejadian gangguan** |
| disturbance_affected_assets | event_id, asset_id, impact_type | Satu gangguan bisa mengenai banyak aset |
| media_attachments | id, entity_type/id, asset_id nullable, photo_type, storage_path, sha256, captured_at, lat/lon, gps_accuracy, uploaded_at | BEFORE/AFTER/FINDING/SURVEY; tidak overwrite |
| asset_history_events | id, asset_id, event_type, source_type/id, occurred_at, recorded_at, status | Timeline perbaikan, pemasangan, inspeksi, gangguan |
| audit_logs | id, actor_user_id, entity_type/id, action, before_json, after_json, reason, created_at | Admin correction dengan old/new/reason |
| map_geometries | penyulang_id/section_id, geometry, provenance, version | Opsional jika GIS tersedia |
| data_quality_issues | source, source_record_id, field, issue_type, resolution, actor | Inventaris data yang belum lengkap |

**Foto utama aset bukan path foto yang ditimpa.** Query foto valid terbaru berdasarkan captured_at (dengan tie-breaker deterministic); galeri dan asset history tetap menyimpan seluruh bukti lama.

# 6. Relasi kritis

- Penyulang 1:N Section; Posko N:M Penyulang; Section 1:N Aset; kepemilikan Posko per Section/aset diverifikasi.
- Shift instance Posko 1:N WO APKUK, PASILA; PASILA 1:N findings dan 1:N P0 (target minimum per shift >=1, jumlah maksimum belum diputuskan).
- P0 wajib mempunyai PASILA valid; asset P0 harus dalam Section PASILA; executor POSKO. P0 SYSTEM approval wajib; reject menciptakan **obligation** replacement manual Admin (bukan diam-diam dianggap selesai).
- WO tetap sebagai parent source ketika eskalasi; approved escalation membuat child WO, status source SELESAI_DITERUSKAN, audit tersimpan.
- WO HARSUS manual **wajib asset jaringan**. WO ROW terkait vegetasi dan cluster rute harian.
- Field finding terpisah dari session agar satu PASILA bisa punya banyak lokasi/foto.
- Inspeksi no-finding tidak boleh dihitung temuan valid.
- Disturbance location dan affected asset berbeda, jangan meletakkan marker di semua aset terdampak sebagai satu event secara default.

# 7. Status dan invariants penting

**WO status proposal:** BARU / DITUGASKAN / DIKERJAKAN / RESCHEDULED / SELESAI / SELESAI_DITERUSKAN / DIBATALKAN. State machine final dan hak mutasi perlu tes.
**P0 proposal:** MENUNGGU_ACC / DITOLAK / DISETUJUI lalu executable states; Admin manual aktif sesuai validasi. Reject SYSTEM mensyaratkan pengganti manual.
**Sync local:** QUEUED / SENDING / ACKNOWLEDGED / RETRYABLE_ERROR / ACTION_REQUIRED dengan request_id/idempotency_key.
**Identitas sumber (keputusan 28 Okt 2026):** target ROW memakai **ID POHON** (unik 16.983/16.983 pada snapshot 28 Okt), bukan ID baris staging. Laporan APKUK yang hilang dari snapshot SPS BOS valid berstatus pending/histori (`source_missing_at`), tidak dihapus.
**Uniqueness:** shift_instance unik operational_date+shift (alokasi generator unik shift+Posko); generator PASILA/WO dan ROW harus idempotent terhadap job retry. Limpahan sah dihitung dalam kuota enam shift penerima (keputusan 29 Okt 2026). WO manual Admin juga menempati kuota dan ditolak bila shift penuh; hanya limpahan sah yang boleh melebihi enam. Penegakannya memakai kunci advisory kuota per shift, bukan constraint tabel. Aturan persis deduplikasi satu vegetasi/multi siklus juga **TBD**, walaupun banyak titik dan WO per hari diperbolehkan.

# 8. Index & query

- assets(penyulang_id,asset_type,section_id), external IDs unique under source/namespace; spatial index bila PostGIS digunakan.
- disturbance_events(penyulang_id,occurred_at) dan affected_assets(asset_id).
- work_orders(team_type,work_type,status,due_at), (posko_id,shift_instance_id).
- pasila_sessions unique(shift_instance_id, posko_id) dan (posko_id, section_key) untuk rotasi; pasila_findings unique(pasila_session_id, sequence), (posko_id, occurred_at), (section_key); pasila_nil_reports unique(pasila_session_id); pasila_closures unique(pasila_session_id), unique(client_request_id).
- p0(pasila_id,approval_status,status).
- media_attachments(asset_id,captured_at) dan asset_history_events(asset_id,occurred_at).
- approvals(kind,decision,created_at), work_escalations(admin_decision).

# 9. Strategi migration dan import

1. Snapshot/backup PostgreSQL dev nyata.
2. Cek migrations yang sudah applied dan jumlah source rows; jangan percaya snapshot historis sebagai data live.
3. Buat **migration baru secara additive**, seed reference/tim/shift, test FK, migration rollback pada DB khusus tes.
4. Import canonical via mapping idempotent dari staging + provenance, pertahankan missing/null bila belum dapat dari pusat.
5. Tambahkan transaction domain setelah invariant disepakati; jangan mengubah migration staging lama yang sudah dijalankan.
6. Data baru dari Web/Mobile → API → canonical PostgreSQL. Spreadsheet bukan auto-sync terus-menerus.
