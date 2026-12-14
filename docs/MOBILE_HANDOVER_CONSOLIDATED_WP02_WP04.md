# Mobile Handover Konsolidasi — WP-02 s.d. WP-04

Ditulis untuk Radit (pemilik Android). Status: **draf, belum dikirim.** Dokumen ini merangkum semua yang perlu diketahui client Android dari WP-02, WP-03, dan WP-04 dalam satu tempat. Rinciannya tetap ada di `MOBILE_HANDOVER_WP02.md`, `MOBILE_HANDOVER_WP03.md`, dan `MOBILE_HANDOVER_WP04.md`. Tidak ada perubahan Flutter/Android dari sisi backend.

Status aktivasi per 14 Desember 2026:

| Paket | Kode | Migrasi DB dev lokal | Flag | Joint test Android |
|---|---|---|---|---|
| WP-02 siklus POSKO, reschedule efektif, readiness PASILA | di `main` | sudah | generator, opener otomatis, scheduler **mati** | belum |
| WP-03 P0 lapangan, temuan, limpahan UTAMA/INDEPENDEN | di `main` | sudah (batch 13) | `P0_FIELD_WORKFLOW_ENABLED` **mati** | belum |
| WP-04 ganti target, buka kembali, koreksi laporan | di `main` | sudah (batch 14) | **tanpa flag**; aktif karena migrasi ada | belum |

Belum ada yang dinyatakan siap produksi. DB bersama dan produksi belum menerima migrasi WP-03 maupun WP-04.

## 1. Dasar API

- Base URL: `/api/v1/mobile`. Auth Sanctum Bearer dari `POST /auth/login`. Semua endpoint lain memerlukan token role lapangan (`POSKO`, `HARSUS`, `ROW`, `INSPEKSI`). Rate limit 120/menit.
- Envelope: `{ "data": …, "meta": { "server_time": "…", "idempotent_replay": bool? } }`.
- Cakupan data: setiap tim hanya melihat WO, P0, dan PASILA miliknya atau milik Poskonya. Di luar cakupan → `404`, bukan `403`.
- Waktu: ISO-8601. Hari operasional 08:00–08:00 WIB; shift `A`, `B`, `C` (C melewati tengah malam).

## 2. Daftar endpoint

| Metode | Path | Paket | Catatan |
|---|---|---|---|
| POST | `/auth/login`, `/auth/logout` · GET `/me`, `/bootstrap` | — | tetap |
| GET | `/dashboard` | WP-02 | khusus POSKO (role lain `403`); memuat blok `current_shift`, `apkuk`, `pasila`, `p0` |
| GET | `/work-feed?scope=active\|history\|all&status=…&work_date=…` | WP-02/04 | urutan aktif: `due_at`, WO yang diganti targetnya paling akhir, lalu kode |
| GET | `/work-orders/{id}` | WP-02/03/04 | detail + `reports[]` (versi), `reschedules[]`, `escalations[]`, `issues[]` |
| GET | `/work-orders/{id}/media/{media}` | — | foto bukti (private, no-store) |
| POST | `/work-orders/{id}/start` | WP-04 | opsional `target_revision`, `work_cycle` |
| POST | `/work-orders/{id}/reports` | WP-02/04 | multipart; wajib `client_request_id` |
| POST | `/work-orders/{id}/reschedules` | WP-02 | langsung `EFEKTIF` |
| POST | `/work-orders/{id}/escalations` | WP-03 | opsional `escalation_kind` (flag) |
| POST | `/work-orders/{id}/issues` | — | kendala |
| GET | `/work-orders/{id}/reports/by-client-request-id/{key}` | WP-02 | rekonsiliasi laporan (struktur tetap; revisi dibaca dari detail WO) |
| GET | `/work-orders/{id}/escalations/by-client-request-id/{key}` | WP-03 | rekonsiliasi limpahan |
| GET | `/pasila`, `/pasila/{id}` | WP-02 | blok `readiness` |
| POST | `/pasila/{id}/findings`, `/nil-report`, `/close` | WP-02 | |
| GET | `/pasila/{id}/findings/by-client-request-id/{key}` | WP-02 | |
| GET | `/p0`, `/p0/{id}`, `/p0/{id}/media/{media}` | WP-03 | `pasila_session` dapat `null` |
| POST | `/p0` | WP-03 | flag; tim POSKO |
| POST | `/p0/{id}/to-finding` | WP-03 | flag; P0 tidak tuntas → temuan |
| GET | `/p0/by-client-request-id/{key}`, `/p0/{id}/findings/by-client-request-id/{key}` | WP-03 | rekonsiliasi |
| GET/POST | `/inspections`, `/inspections/by-client-request-id/{key}` | — | tetap |

## 3. State machine

### 3.1 Status WO

```
DITUGASKAN ──start──▶ DIKERJAKAN ──laporan──▶ SELESAI            (APKUK PEMASANGAN_SELESAI, HARSUS/ROW PEKERJAAN_SELESAI)
     │                    │        └─laporan──▶ MENUNGGU_VERIFIKASI ──ACC──▶ SELESAI
     │                    │                         └──tolak──▶ DITUGASKAN   (foto tetap)
     ├──reschedule (WP-02, langsung efektif)──▶ DIJADWALKAN_ULANG ──start/laporan──▶ …
     ├──limpahan UTAMA di-ACC (WP-03)──▶ SELESAI_DITERUSKAN   (bukan selesai fisik)
     └──batal (Admin)──▶ DIBATALKAN
SELESAI ──buka kembali (WP-04, Admin)──▶ DITUGASKAN   (work_cycle +1, jadwal baru)
```

- Laporan langsung `SELESAI` (verifikasi `TIDAK_PERLU`): APKUK `PEMASANGAN_SELESAI`, serta HARSUS/ROW `PEKERJAAN_SELESAI`.
- Laporan menunggu ACC (`MENUNGGU_VERIFIKASI`): APKUK `TEMUAN_SUDAH_LENGKAP` dan WO P0 `PEKERJAAN_SELESAI`.
- `RESCHEDULE_DIAJUKAN` hanya untuk data legacy. Pengajuan baru tidak menghasilkan status ini.
- Limpahan INDEPENDEN (WP-03) **tidak** mengubah status WO induk.
- `SELESAI_DITERUSKAN` dan `DIBATALKAN` tidak pernah dibuka kembali. `SELESAI` dapat dibuka kembali oleh Admin, jadi client **tidak boleh** menganggap `SELESAI` final secara permanen di cache lokal.
- `is_overdue` dihitung server; jangan dihitung sendiri.

### 3.2 Revisi WO (WP-04)

| Field | Naik ketika | Dampak di HP |
|---|---|---|
| `target_revision` | TL mengganti target sebelum WO dimulai | data target lokal basi; kiriman lama → `409 WO_TARGET_CHANGED` |
| `work_cycle` | TL membuka kembali WO `SELESAI` | WO muncul lagi di feed aktif; kiriman siklus lama → `409 WO_CYCLE_CHANGED` |
| `priority_requeued` | target diganti | WO berada di urutan terakhir pada jadwalnya |

### 3.3 Versi laporan (WP-04)

`reports[]` dapat memuat beberapa versi: kiriman asli (`report_revision = 1`, `is_correction = false`) dan koreksi TL (`is_correction = true`, `supersedes_report_id`). Nilai berlaku = `is_current = true`. Foto ada pada versi asli.

### 3.4 Reschedule, limpahan, kendala

- Reschedule: `EFEKTIF` (baru, WP-02); `MENUNGGU_ACC`, `DISETUJUI`, `DITOLAK` hanya legacy.
- Limpahan: `MENUNGGU_ACC` → `DISETUJUI` (child WO terbit, lihat `child_work_order_id`) atau `DITOLAK`. Jenis: `UTAMA`, `INDEPENDEN`, atau `null` (legacy).
- Kendala: `TERBUKA` → `SELESAI`.

### 3.5 P0 (WP-03)

`stage` (nilai lama, aman untuk client lama): `MENUNGGU_ACC`, `MENUNGGU_PENGGANTI`, `DITOLAK_SUDAH_DIGANTI`, `AKTIF`, `MENUNGGU_VERIFIKASI`, `SELESAI`, `SELESAI_DITERUSKAN`, `TIDAK_DILANJUTKAN`, `DITOLAK`.

Nilai baru hanya ada di `monitoring_stage`: `MENJADI_TEMUAN`. Nilai ini dikirim sebagai `TIDAK_DILANJUTKAN` di `GET /p0`, dan sebagai `SELESAI_DITERUSKAN` di blok `p0` work-feed.

### 3.6 PASILA readiness (WP-02)

`READY`, `WAITING_GENERATOR`, `GENERATOR_FAILED`, `GENERATOR_CUTOFF`, `WORK_INCOMPLETE`, `INVALID_RESCHEDULE`. Gunakan `code` untuk logika dan `reason` untuk teks. Readiness gagal bukan izin membuka PASILA dari HP.

## 4. Contoh payload

**Laporan APKUK** (multipart `POST /work-orders/{id}/reports`):

```
client_request_id = rpt-7f3a…            (≤ 64 karakter, dibuat sekali saat submit)
report_type       = PEMASANGAN_SELESAI    (atau TEMUAN_SUDAH_LENGKAP)
installed_quantity= 2                     (wajib untuk PEMASANGAN_SELESAI; 1–1000)
latitude/longitude= -5.2001 / 105.7001    (wajib)
gps_accuracy_m    = 8.5
occurred_at       = 2026-10-28T09:40:00+07:00
personnel_ids[]   = <uuid>                (atau personnel_names[])
photos_before[]   = <file>                (wajib untuk penyelesaian)
photos_after[]    = <file>                (wajib untuk penyelesaian)
target_revision   = 1                     (WP-04, dari data WO saat disiapkan)
work_cycle        = 1                     (WP-04)
```

Respons `201`: `{ "data": { "report_id", "verification_status", "work_order": {…summary…} }, "meta": { "idempotent_replay": false } }`.

**Reschedule** (JSON): `{ client_request_id, reason_code, note (≥5), proposed_work_date, proposed_shift_code, target_revision, work_cycle }` → `201 { reschedule_id, status: "EFEKTIF" }`.

**P0 lapangan** (WP-03, flag): `{ client_request_id, source_type: "WORK_ORDER"|"PASILA_SESSION", source_id, description, latitude, longitude, asset_label?, section?, occurred_at? }` → objek P0 dengan `work_order` baru `DITUGASKAN`.

**Limpahan** (WP-03): `{ client_request_id, target_team_type: "HARSUS"|"ROW", target_work_type, reason_code, note, escalation_kind?: "UTAMA"|"INDEPENDEN", latitude?, longitude?, asset_label?, target_revision?, work_cycle? }`.

**Konflik WP-04**:

```json
{ "message": "…", "errors": { "workflow": ["…"], "code": ["WO_TARGET_CHANGED"] },
  "current": { "work_order_id": "…", "code": "WO-…", "status": "DITUGASKAN", "target_revision": 2, "work_cycle": 1 } }
```

## 5. Penanganan galat

| Status | Kode mesin | Arti | Tindakan |
|---|---|---|---|
| `201` + `idempotent_replay = true` | — | kiriman sudah ter-commit sebelumnya | anggap sukses, hapus outbox |
| `401` | — | token tidak sah | login ulang; outbox tetap |
| `403` | `FIELD_P0_DISABLED` | flag P0 lapangan mati | tampilkan pesan, **jangan retry** |
| `403` | (tanpa kode) | role tidak berhak | jangan retry |
| `404` | — | di luar cakupan, atau rekonsiliasi: belum ter-commit | untuk rekonsiliasi: kirim ulang payload yang sama |
| `409` | `WO_TARGET_CHANGED` | target diganti TL | **jangan retry**; unduh ulang WO; kerjakan target baru dengan kunci baru |
| `409` | `WO_CYCLE_CHANGED` | WO dibuka kembali | **jangan retry**; unduh ulang WO |
| `409` | `WO_TARGET_REVISION_REQUIRED` | WO pernah diganti targetnya; kiriman tanpa `target_revision` | **jangan retry**; build baru wajib kirim revisi |
| `409` | (tanpa kode) | konflik status (WO selesai/batal, P0 sudah temuan, dll.) | muat ulang WO; jangan retry otomatis |
| `413` | — | payload terlalu besar | kompres/pecah foto |
| `422` | `errors.client_request_id` | kunci sama, isi berbeda | **jangan** retry dengan kunci itu; buat kunci baru hanya untuk kiriman yang memang baru |
| `422` | field lain | validasi bisnis | tampilkan pesan server; perbaiki input |
| `423` / `409` lock | — | lock shift/generator | retry terbatas dengan backoff, lalu minta muat ulang |
| `429` | — | rate limit | backoff sesuai `Retry-After` |
| non-JSON / timeout | — | respons tidak pasti | rekonsiliasi dulu, jangan kirim payload baru |

## 6. Reliabilitas offline (wajib)

1. **Outbox beku.** Saat petugas menekan kirim, bekukan payload, foto, `client_request_id`, `target_revision`, dan `work_cycle`. Jangan ubah isinya saat retry.
2. **Retry identik.** Selama belum ada hasil definitif, kirim ulang payload dan kunci yang sama. Server menjamin tidak ada record atau foto ganda.
3. **Rekonsiliasi setelah timeout.** Panggil endpoint `…/by-client-request-id/{key}` yang sesuai. `200 DITERIMA` → selesai. `404` → kirim ulang payload yang sama.
4. **Hasil definitif negatif** (`403` berkode, `409`, `422`) tidak di-retry otomatis. Tampilkan alasan dan minta keputusan petugas.
5. **Data basi (WP-04).** Sebelum menyiapkan laporan, sebaiknya segarkan detail WO bila ada koneksi. Saat online kembali, `409 WO_TARGET_CHANGED`/`WO_CYCLE_CHANGED` berarti pekerjaan di HP tidak berlaku untuk keadaan WO sekarang. Server **tidak pernah** mencatatnya sebagai pekerjaan target/siklus baru.
6. **Diterima ≠ diverifikasi.** `DITERIMA` hanya berarti tersimpan. Status verifikasi atau validasi tetap menunggu TL Teknik.
7. **Jangan menghitung sendiri** kuota, keterlambatan, readiness PASILA, atau realisasi. Baca dari server.

## 7. Kompatibilitas client lama

- Semua perubahan respons WP-02 s.d. WP-04 bersifat aditif. Ada dua titik **berpotensi breaking** yang harus dicek di build saat ini (WP-03):
  - `pasila_session` di `GET /p0` dan `p0.pasila_session_code` di work-feed dapat `null`, tetapi hanya setelah flag P0 lapangan aktif;
  - enum tahap atau filter yang di-hardcode.
- Build lama tanpa `target_revision` tetap berfungsi untuk WO yang tidak pernah diganti targetnya. Untuk WO yang **pernah** diganti, semua mutasi build lama ditolak `409 WO_TARGET_REVISION_REQUIRED`. Ini disengaja: build lama dapat memulai dan melapor offline untuk tiang lama setelah penggantian, dan server tidak boleh mencatatnya sebagai pekerjaan tiang baru. Build baru wajib mengirim revisi.
- WO yang dibuka kembali muncul lagi di feed aktif. Build lama yang menyembunyikan WO karena pernah `SELESAI` di cache lokal perlu diperbaiki.

## 8. Kriteria penerimaan Android (untuk joint test)

**WP-02**

- [ ] Reschedule langsung `EFEKTIF`; detail WO menampilkan tanggal/shift tujuan dari server; retry idempoten.
- [ ] PASILA menampilkan `readiness.code`/`reason`; tidak dapat dibuka paksa; Shift C lintas tengah malam benar.
- [ ] Rekonsiliasi laporan dan temuan PASILA setelah timeout (`200`/`404`).

**WP-03** (setelah flag diaktifkan di lingkungan uji)

- [ ] P0 dari WO harian (sudah dimulai) dan dari PASILA; flag mati → `403 FIELD_P0_DISABLED` tanpa retry.
- [ ] Laporan P0 → `MENUNGGU_VERIFIKASI`; penolakan → `DITUGASKAN` tanpa P0 pengganti.
- [ ] P0 tidak tuntas → temuan (`SELESAI_DITERUSKAN`, `monitoring_stage = MENJADI_TEMUAN`).
- [ ] Limpahan INDEPENDEN tidak menutup WO induk; UTAMA menutup induk setelah ACC.
- [ ] Null-safety `pasila_session`.

**WP-04** (setelah migrasi WP-04 diterapkan di lingkungan uji)

- [ ] Feed dan detail menampilkan `target_revision`, `work_cycle`, dan urutan WO yang diganti targetnya.
- [ ] Start/laporan/reschedule/limpahan/kendala mengirim revisi dari data yang dibekukan di outbox.
- [ ] Laporan offline target lama → `409 WO_TARGET_CHANGED`, outbox ditandai, WO terunduh ulang, tanpa retry otomatis.
- [ ] WO dibuka kembali muncul di feed; laporan siklus lama → `409 WO_CYCLE_CHANGED`; laporan siklus baru diterima.
- [ ] Detail laporan menampilkan versi berlaku dan foto versi asli setelah koreksi TL.

**Umum**

- [ ] Build lama tetap dapat login, membaca feed/detail, dan mengirim laporan normal.
- [ ] Timeout → rekonsiliasi → replay tanpa duplikasi untuk setiap jenis kiriman.

Hasil joint test belum ada. Tanpa hasil itu, WP-02 s.d. WP-04 tidak diklaim kompatibel dengan build Android mana pun.
