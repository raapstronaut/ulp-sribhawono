# WP-09A — Penyelarasan kontrak API mobile (B1–B5)

Kontrak koordinasi Rafi (backend) dan Radit (Flutter). Dasar: laporan `docs/MOBILE_FINAL_INTEGRATION_WP09.md` §12 dari checkpoint Flutter `3cdc6df`, diverifikasi terhadap source backend `d4fa957`.

Semua perubahan **aditif**:
- tidak ada field lama yang dihapus atau diganti maknanya;
- tidak ada perubahan status HTTP, validasi mutasi, lifecycle, maupun idempotensi;
- tanpa migration, tanpa flag yang diaktifkan.

## 1. Temuan yang dikonfirmasi dari source

| # | Laporan Radit | Hasil verifikasi source | Tindakan |
|---|---|---|---|
| B1 | Detail WO tidak memuat jenis dan WO anak limpahan | **Terkonfirmasi.** `WorkOrderController::detail` hanya `id,status,target_team_type,target_work_type,review_note`. WO anak tidak tahu induknya | Ditambah `escalation_kind`, `child_work_order_id`, `child_work_order`, dan `parent_work_order` |
| B2 | Jenis target ROW tidak diketahui klien | **Terkonfirmasi.** `target` hanya label + koordinat. Aturan ID POHON ada di `WorkOrderExecutionService::vegetationFields` dan bergantung pada `target_type`/`target_key` yang tidak dikirim | Ditambah `target.type`, `id_pohon`, `tree_origin`, `report_requires_id_pohon` |
| B3 | Riwayat INSPEKSI tanpa status validasi | **Terkonfirmasi.** `GET /inspections` hanya 5 field. Tidak ada endpoint yang memberi catatan koreksi TL per temuan | Ringkasan per kunjungan di daftar, plus endpoint detail read-only `GET /inspections/{id}`. Rekonsiliasi tidak diubah |
| B4 | Flag fitur tidak terlihat klien | **Terkonfirmasi.** Bootstrap tanpa blok kemampuan | Ditambah `features` |
| B5 | Rekonsiliasi gangguan tidak seragam | **Terkonfirmasi.** Tidak ada `submission_status` | Ditambah `submission_status`, `reconciled_client_request_id`, `matched_event_type` |

## 2. Perubahan endpoint

### B1 — `GET /work-orders/{id}` (detail saja; feed tidak berubah)

Tambahan pada tiap elemen `escalations[]`:

| Field | Tipe | Isi |
|---|---|---|
| `escalation_kind` | `"UTAMA" \| "INDEPENDEN" \| null` | Nilai dari database. `null` untuk limpahan legacy tanpa klasifikasi, atau bila skema WP-03 belum ada. Tidak pernah ditebak |
| `child_work_order_id` | `uuid \| null` | WO tindak lanjut setelah ACC; `null` selama `MENUNGGU_ACC` atau `DITOLAK` |
| `child_work_order` | objek ringkas `\| null` | `{id, code, team_type, work_type, status, status_label, accessible}` |

Tambahan di akar `data`:

| Field | Isi |
|---|---|
| `parent_work_order` | Pada WO anak limpahan berisi `{id, code, team_type, work_type, status, status_label, accessible, escalation_id, escalation_kind}`. Pada WO biasa: `null` |

Aturan akses:
- `accessible = true` hanya bila akun ini boleh membuka WO tersebut (cakupan `FieldWorkScope` yang sama dengan `GET /work-orders/{id}`).
- WO tim lain hanya diringkas: kode, tim, jenis, status. Target, laporan, foto, dan personel **tidak** ikut.
- Membuka detail atau media WO tim lain tetap **404**.

Contoh nyata dari tes, WO induk POSKO setelah limpahan UTAMA ke HARSUS di-ACC:

```json
"escalations": [{
  "id": "01a27ac1-80d2-71c4-b1ba-8222be981073",
  "status": "DISETUJUI",
  "target_team_type": "HARSUS",
  "target_work_type": "PEKERJAAN_KHUSUS",
  "review_note": "Disetujui",
  "escalation_kind": "UTAMA",
  "child_work_order_id": "01a27ac1-80df-7378-8b80-1bdfff453fed",
  "child_work_order": {
    "id": "01a27ac1-80df-7378-8b80-1bdfff453fed",
    "code": "WO-HARSUS-20261028-0001",
    "team_type": "HARSUS",
    "work_type": "PEKERJAAN_KHUSUS",
    "status": "DITUGASKAN",
    "status_label": "Ditugaskan",
    "accessible": false
  }
}]
```

WO anak dilihat oleh akun HARSUS:

```json
"parent_work_order": {
  "id": "01a27ac1-80ab-700e-85af-7a250b593bab",
  "code": "WO-APKUK-20261028-0001",
  "team_type": "POSKO",
  "work_type": "PEMASANGAN_APKUK",
  "status": "SELESAI_DITERUSKAN",
  "status_label": "Selesai Diteruskan",
  "accessible": false,
  "escalation_id": "01a27ac1-80d2-71c4-b1ba-8222be981073",
  "escalation_kind": "UTAMA"
}
```

### B2 — `target` pada `GET /work-feed` dan `GET /work-orders/{id}`

Tambahan dalam objek `target`; `label`, koordinat, `google_maps_url`, dan `apkuk_target_quantity` tetap.

| Field | Nilai |
|---|---|
| `type` | `POHON` (target vegetasi), `LOKASI` (lokasi temuan INSPEKSI/PASILA, temuan lapangan, atau WO asal limpahan), `ASET` (keypoint atau aset internal TL), `TIANG_APKUK` (target APKUK), `null` (tanpa target) |
| `id_pohon` | Hanya untuk `POHON`, diambil dari kunci target `POHON:<id>`. **Bukan dari label.** `null` selain itu |
| `tree_origin` | `SPS` atau `INTERNAL` (pohon internal TL) untuk `POHON`; `null` selain itu |
| `report_requires_id_pohon` | Hanya WO ROW. `false` = server mengisi ID POHON dari target, dan ID lain ditolak 422. `true` = laporan pekerjaan yang membawa data vegetasi wajib mengisi `vegetation_id_pohon`. `null` untuk tim lain |

Snapshot mentah dan `target_key` tidak diekspos. Contoh nyata, feed ROW dengan pohon SPS:

```json
"target": {
  "label": "PH-001 · Bambu · F.REOG.000123",
  "latitude": -5.2222,
  "longitude": 105.7777,
  "google_maps_url": "https://www.google.com/maps/search/?api=1&query=-5.2222,105.7777",
  "apkuk_target_quantity": null,
  "type": "POHON",
  "id_pohon": "PH-001",
  "tree_origin": "SPS",
  "report_requires_id_pohon": false
}
```

Pohon internal TL: `"type": "POHON", "id_pohon": "PH-INT-9", "tree_origin": "INTERNAL"`.

Lokasi hasil limpahan POSKO → ROW: `"type": "LOKASI", "id_pohon": null, "tree_origin": null, "report_requires_id_pohon": true`.

Validasi server **tidak diubah**. Tes membuktikan penanda ini sejalan dengan perilaku server:
- `LOKASI` tanpa ID → 422 `vegetation_id_pohon`;
- `POHON` dengan ID berbeda → 422;
- `POHON` tanpa ID → diterima.

### B3 — `GET /inspections` dan `GET /inspections/by-client-request-id/{key}`

Tambahan per item daftar:

| Field | Isi |
|---|---|
| `client_request_id` | Kunci kiriman HP; `null` untuk kunjungan input Admin |
| `submission_status` | Selalu `DITERIMA`: kunjungan ada di server. Bukan status validasi |
| `findings_by_validation_status` | Empat kunci tetap (`MENUNGGU_VALIDASI`, `PERLU_KOREKSI`, `DISETUJUI`, `DITOLAK`), nilai 0 bila tidak ada |
| `validation_summary` | `TANPA_TEMUAN`, `PERLU_KOREKSI` (ada temuan diminta koreksi; prioritas tertinggi), `MENUNGGU_VALIDASI`, atau `SELESAI_DIVALIDASI` (semua disetujui/ditolak) |
| `findings_with_follow_up` | Jumlah temuan yang sudah punya WO tindak lanjut. Dipisah dari validasi |

Hitungan diambil dari satu query teragregasi per halaman. Tes membuktikan jumlah query sama untuk 3 dan 8 kunjungan, jadi tidak ada N+1.

Contoh nyata satu item daftar:

```json
{
  "id": "01a27ac1-810b-721f-820c-bd7d5ffe764d",
  "code": "INS-1",
  "visited_at": "2026-10-28T01:00:00+00:00",
  "has_finding": true,
  "finding_count": 3,
  "client_request_id": "ins-1",
  "submission_status": "DITERIMA",
  "findings_by_validation_status": {"MENUNGGU_VALIDASI": 1, "PERLU_KOREKSI": 1, "DISETUJUI": 1, "DITOLAK": 0},
  "validation_summary": "PERLU_KOREKSI",
  "findings_with_follow_up": 0
}
```

**Endpoint baru: `GET /inspections/{id}`.** Detail kunjungan read-only, role INSPEKSI, hanya kunjungan tim sendiri.
- Kunjungan tim lain atau ID bukan UUID → 404; role lain → 403.
- Dibuat karena status, catatan koreksi, dan tindak lanjut per temuan dibutuhkan untuk UAT, sedangkan rekonsiliasi `by-client-request-id` dikunci sebagai kontrak minimal oleh tes yang ada (`InspectionReconciliationApiTest`, struktur persis). **Rekonsiliasi tidak diubah.**
- Isi: `id, code, client_request_id, submission_status, visited_at, received_at, penyulang_id, section_name, has_finding, finding_count, findings_by_validation_status, validation_summary, findings[]`.
- Per temuan:

```json
{
  "id": "01a27ac1-810d-719a-8d4d-fd387c784cd2",
  "finding_code": "POHON_DEKAT",
  "description": "Temuan 1",
  "asset_label": null,
  "suggested_team_type": "ROW",
  "photo_count": 0,
  "validation_status": "PERLU_KOREKSI",
  "validation_label": "Perlu koreksi",
  "validation_note": "Lengkapi foto dari sisi jalan",
  "validated_at": null,
  "has_follow_up_work_order": false
}
```

ID WO tindak lanjut tidak diekspos karena WO itu milik tim lain; yang dikirim hanya boolean.

Catatan nilai: status menunggu di database adalah `MENUNGGU_VALIDASI`, bukan `MENUNGGU`.

### B4 — `GET /bootstrap` → `data.features`

Lima kemampuan. Masing-masing berisi:

| Field | Arti |
|---|---|
| `role_allowed` | Role akun boleh memakai kemampuan ini |
| `schema_ready` | Migration terkait sudah ada di server |
| `flag_enabled` | Rollout guard dari config runtime; `null` bila kemampuan tanpa flag |
| `available` | `role_allowed && schema_ready && flag_enabled !== false` |

| Kemampuan | Role | Skema | Flag |
|---|---|---|---|
| `incident_reporting` | POSKO | WP-06 | `INCIDENT_REPORTING_ENABLED` |
| `field_p0` | POSKO | WP-03 | `P0_FIELD_WORKFLOW_ENABLED` |
| `escalation_kind` | POSKO, HARSUS, ROW | WP-03 | `P0_FIELD_WORKFLOW_ENABLED` |
| `vegetation_observation` | ROW, INSPEKSI | WP-05 | — (`null`) |
| `row_report_vegetation_required` | ROW | WP-05 | `ROW_REPORT_VEGETATION_REQUIRED`. `available=true` berarti server mewajibkan kondisi dan jarak pada **semua** laporan pekerjaan ROW, termasuk build lama |

Contoh nyata, POSKO dengan flag mati (kondisi lokal saat ini):

```json
"incident_reporting": {"available": false, "role_allowed": true, "schema_ready": true, "flag_enabled": false},
"field_p0":           {"available": false, "role_allowed": true, "schema_ready": true, "flag_enabled": false},
"escalation_kind":    {"available": false, "role_allowed": true, "schema_ready": true, "flag_enabled": false},
"vegetation_observation": {"available": false, "role_allowed": false, "schema_ready": true, "flag_enabled": null},
"row_report_vegetation_required": {"available": false, "role_allowed": false, "schema_ready": true, "flag_enabled": false}
```

Yang tidak diekspos: isi `.env`, nama variabel environment, dan nilai config lain (diuji). Bootstrap hanya informasi. Setiap mutasi tetap diperiksa server, sehingga kode 403 `*_DISABLED`, 422, dan 503 `*_SCHEMA_UNAVAILABLE` tetap berlaku.

Nilai dihitung saat bootstrap dipanggil. Bila Rafi mengubah flag, klien perlu memanggil bootstrap ulang (misalnya saat aplikasi dibuka atau setelah login).

### B5 — `GET /incidents/by-client-request-id/{key}`

Tambahan:

| Field | Isi |
|---|---|
| `submission_status` | `DITERIMA` bila kunci ditemukan dalam cakupan POSKO ini |
| `reconciled_client_request_id` | Kunci yang ditanyakan |
| `matched_event_type` | `CREATED` (laporan baru), `RECOVERY_UPDATED` (pemulihan), atau `CORRECTED` (koreksi) |

Yang dipertahankan:
- `client_request_id` tetap kunci laporan asal.
- `matched_event` tetap hanya ada untuk kunci pemulihan/koreksi, sama seperti sebelumnya.
- `recovery_status` dan `validation_status` tetap terpisah. `DITERIMA` ≠ `DISETUJUI`.
- 404 tetap untuk kunci tidak dikenal, POSKO lain, atau skema belum ada; role non-POSKO tetap 403.

Contoh nyata untuk kunci pemulihan:

```json
{
  "id": "01a27ac1-813d-7010-af48-6489192501ae",
  "code": "GGI-20261028-0001",
  "recovery_status": "PULIH",
  "validation_status": "MENUNGGU",
  "client_request_id": "gg-1",
  "matched_event": {"id": "01a27ac1-8148-72fc-876a-365663320be0", "event_type": "RECOVERY_UPDATED", "created_at": "2026-10-28T02:00:00+00:00"},
  "reconciled_client_request_id": "gg-1-pulih",
  "submission_status": "DITERIMA",
  "matched_event_type": "RECOVERY_UPDATED"
}
```

Isi laporan di atas dibuang sebagian demi ringkas; field lain tetap ada.

## 3. Nullability ringkas

| Field | `null` bila |
|---|---|
| `escalations[].escalation_kind` | Limpahan legacy, atau skema WP-03 belum ada |
| `escalations[].child_work_order_id` / `child_work_order` | Belum ACC atau ditolak |
| `parent_work_order` | WO bukan hasil limpahan |
| `target.type` | WO tanpa target lokasi/APKUK |
| `target.id_pohon`, `target.tree_origin` | Target bukan `POHON`, atau kunci pohon tidak sah |
| `target.report_requires_id_pohon` | WO bukan ROW |
| `inspections[].client_request_id` | Kunjungan input Admin |
| `features.*.flag_enabled` | Kemampuan tanpa flag (`vegetation_observation`) |

## 4. Error contract

Tidak berubah:
- 404 untuk WO, inspeksi, atau laporan di luar cakupan;
- 403 role;
- 403 `INCIDENT_REPORTING_DISABLED` / `FIELD_P0_DISABLED`;
- 422 validasi (termasuk `vegetation_id_pohon`, dan `escalation_kind` saat flag mati);
- 409 WP-04;
- 503 `*_SCHEMA_UNAVAILABLE`.

## 5. Kompatibilitas mundur

- Klien lama mengabaikan field baru. Semua field lama tetap dengan nama, tipe, dan makna yang sama. Tes memeriksa struktur lama untuk `escalations[]`, `target`, daftar inspeksi, dan bootstrap.
- Rekonsiliasi INSPEKSI, gangguan, WO, P0, dan PASILA: bentuk lama tetap. Gangguan hanya mendapat field tambahan.
- Satu endpoint baru yang hanya membaca (`GET /inspections/{id}`). Tidak ada migration, perubahan validasi mutasi, atau perubahan lifecycle maupun approval limpahan.

## 6. Instruksi perubahan Flutter untuk Radit

1. **Limpahan (B1).** Di detail WO:
   - tampilkan kategori dari `escalations[].escalation_kind`; untuk `null` tampilkan "Belum diklasifikasi" atau "Legacy", jangan diisi sendiri;
   - tampilkan `child_work_order.code` dan `status_label` sebagai "WO tindak lanjut";
   - pada WO anak, tampilkan `parent_work_order` sebagai "Limpahan dari …";
   - buka detail hanya bila `accessible == true`; selain itu teks saja, tanpa tombol, tanpa memuat foto.
2. **Target ROW (B2).**
   - Bila `report_requires_id_pohon == false`: kunci field ID POHON dengan nilai `target.id_pohon` (hanya baca), atau jangan kirim field itu.
   - Bila `true`: field ID POHON wajib diisi sebelum laporan masuk outbox.
   - Bila `null` atau field tidak ada (server lama): pertahankan perilaku sekarang (opsional + 422).
   - Gunakan `tree_origin` hanya sebagai label sumber.
3. **Riwayat INSPEKSI (B3).**
   - Tampilkan badge dari `validation_summary`, dengan "Perlu koreksi" paling menonjol, plus hitungan per status.
   - Untuk detail per temuan dan catatan TL, panggil `GET /inspections/{id}` memakai `id` dari item daftar. Ini juga berlaku untuk kunjungan tanpa `client_request_id`.
   - Tindak lanjut (`findings_with_follow_up`) ditampilkan terpisah dari validasi.
4. **Kemampuan (B4).**
   - Baca `data.features` saat bootstrap. Sembunyikan atau nonaktifkan menu/pilihan bila `available == false`, dengan alasan dari `role_allowed` / `schema_ready` / `flag_enabled`.
   - Bila blok `features` tidak ada (server lama), pertahankan perilaku berbasis kode galat.
   - Tetap tangani 403/422/503 karena flag bisa berubah setelah bootstrap.
5. **Rekonsiliasi gangguan (B5).**
   - `submission_status == "DITERIMA"` berarti kiriman tercatat. Gunakan `matched_event_type` untuk membedakan laporan baru, pemulihan, dan koreksi.
   - Pembacaan `matched_event` yang ada tetap valid.
   - Jangan menampilkan `DITERIMA` sebagai "disetujui".

## 7. Hasil pengujian

- Tes baru `tests/Feature/Operations/MobileApiContractWp09aTest.php`: 6 tes, lulus.
  - Cakupan: B1 legacy/UTAMA/skema hilang, akses lintas tim 404; B2 pohon SPS, pohon internal, lokasi limpahan, APKUK, aset, konsistensi dengan validasi 422; B3 empat status, tanpa temuan, input Admin, tim lain (404), tanpa N+1, detail dan catatan koreksi, rekonsiliasi tidak berubah, role lain 403; B4 flag OFF/ON, per role, skema hilang, tanpa kebocoran env; B5 buat, pulih, koreksi, 404 tetap, 403 role, skema hilang.
- Regresi penuh backend (16 Desember 2026, SQLite `:memory:`): **1058/1058 lulus** dalam satu run. Baseline sebelumnya 1052, ditambah 6 tes baru.
- Lint dan Pint: bersih.

## 8. Blocker yang masih ada

- Belum diuji dengan aplikasi nyata. Flutter perlu menyesuaikan diri (§6) dan menjalankan uji live Tahap 1 bersama Rafi.
- Flag `INCIDENT_REPORTING_ENABLED`, `P0_FIELD_WORKFLOW_ENABLED`, dan `ROW_REPORT_VEGETATION_REQUIRED` tetap mati sampai Rafi menyetujui aktivasi. Bootstrap akan melaporkan `available=false` untuk ketiganya.
- Daftar jenis limpahan masih konstanta `UTAMA`/`INDEPENDEN` di klien. Tidak ada endpoint daftar, dan itu tidak dibutuhkan untuk UAT.
- Foto bukti dari server belum ditampilkan di aplikasi. Ini batasan sisi Flutter, bukan backend.
