# WP-03 — P0 Lapangan, Temuan, dan Limpahan UTAMA/INDEPENDEN

Status: **implementasi lokal di balik flag; migrasi diterapkan ke DB dev lokal `ulp_sribhawono_dev` pada 14 Desember 2026 (batch 13), belum ke DB bersama atau produksi.** Flag tetap mati. Dokumen ini mencatat keputusan teknis pengembang. Dokumen ini **bukan** pengesahan PLN.

Baseline: HEAD `7e9b648` (WP-02 selesai, 982/982 PASS, ledger batch 12).

## 1. Keputusan yang dipakai

### Keputusan bisnis Rafi (WP-03)

- Petugas POSKO membuat P0 dari WO harian atau dari PASILA, **tanpa ACC awal**.
- P0 berada di luar kuota enam WO APKUK. Tidak ada batas minimum atau maksimum per shift.
- Tidak semua masalah jaringan layak dikerjakan POSKO. Kelayakan tetap menjadi tanggung jawab petugas dan prosedur PLN. Sistem tidak mengarang aturan K3.
- TL Teknik memverifikasi hasil. Minimal satu foto BEFORE dan satu foto AFTER.
- Penolakan hasil **tidak** mewajibkan P0 pengganti.
- P0 yang tidak tuntas menjadi temuan. Tidak ada carry-over otomatis ke shift berikutnya.
- Histori dan bukti parsial dipertahankan.
- TL Teknik memutuskan tindak lanjut: POSKO, ROW, atau HARSUS.
- Temuan independen tidak menutup WO induk.
- Limpahan UTAMA menutup WO induk sebagai `SELESAI_DITERUSKAN` **hanya bila** WO tindak lanjut berhasil dibuat. `SELESAI_DITERUSKAN` bukan penyelesaian fisik.
- HARSUS:
  - tanpa generator;
  - tidak dapat membuat P0;
  - jenis target tidak diperluas di luar keypoint dan target `WORK_ORDER` yang sudah ada.

### D-09 — keputusan teknis, bukan kebijakan

D-09 menanyakan apakah P0 yang muncul saat WO harian memakai entitas sesi PASILA atau tertaut ke WO asal. Keputusan teknisnya: **tertaut ke WO asal.**

- `p0_items.source_work_order_id` menunjuk WO harian.
- `p0_items.pasila_session_id` dibuat nullable.
- Tidak ada sesi PASILA fiktif yang dibuat.
- P0 dari PASILA tetap memakai `pasila_session_id`.

Sumber P0 dibedakan lewat `source_type`:

| `source_type` | Relasi | Asal |
|---|---|---|
| `WORK_ORDER` | `source_work_order_id` (WO APKUK POSKO milik tim, sudah dimulai, tidak dibatalkan) | P0 lapangan |
| `PASILA_SESSION` | `pasila_session_id` (sesi Posko tim, waktu kejadian di dalam jendela shift sesi) | P0 lapangan |
| `FIELD_FINDING` | `field_finding_id` | Tindak lanjut POSKO dari temuan yang divalidasi TL Teknik |
| `PASILA_FINDING`, `INSPECTION_FINDING` | relasi lama | P0 manual Admin dan usulan SYSTEM (legacy) |

### D-10 — keputusan teknis

`SELESAI_DITERUSKAN` dipertahankan untuk:

- limpahan UTAMA;
- P0 yang dikonversi menjadi temuan.

Keduanya **tanpa** `completed_at` untuk konversi P0, dan keduanya tidak dihitung sebagai penyelesaian fisik. Limpahan INDEPENDEN tidak mengubah status WO induk.

## 2. Relasi data (migrasi aditif `2026_12_14_000001`)

| Tabel | Perubahan |
|---|---|
| `field_findings` (baru) | Satu temuan per P0 (`p0_item_id` unik). Mencatat:<br>• WO P0 (`source_work_order_id`) dan WO harian asal (`origin_work_order_id`);<br>• sesi PASILA, posko, tim, penyulang, Section;<br>• tanggal operasional, shift, waktu kejadian;<br>• alasan, catatan, GPS, aset, `target_snapshot`;<br>• validasi (`MENUNGGU_VALIDASI`/`DISETUJUI`/`DITOLAK`), validator, catatan;<br>• `follow_up_team_type`, `follow_up_work_order_id` (unik);<br>• `client_request_id` (unik). |
| `p0_items` | `pasila_session_id` nullable.<br>Kolom baru: `workflow_version` (`FIELD_V1`), `source_work_order_id`, `field_team_id`, `field_finding_id`, `operational_date`, `shift_code`, `occurred_at`, `latitude`, `longitude`, `asset_label`, `client_request_id` (unik).<br>Indeks Posko/tanggal/shift. |
| `work_order_media` | `field_finding_id` (foto parsial temuan, tetap milik WO P0) |
| `work_escalations` | Kolom baru: `escalation_kind` (nullable: `UTAMA`, `INDEPENDEN`, NULL = legacy), `latitude`, `longitude`, `asset_label`.<br>Indeks (`source_work_order_id`, `escalation_kind`, `status`). |

Prinsip migrasi:

- Tidak ada kolom yang dihapus.
- Tidak ada backfill histori.
- Tidak ada perubahan data bisnis.
- `down()` menghapus kolom dan tabel baru serta mengembalikan `NOT NULL` pada `pasila_session_id`.

**Risiko rollback:**

- Rollback menghilangkan provenance P0 lapangan, temuan, dan jenis limpahan.
- Rollback gagal bila sudah ada P0 lapangan tanpa sesi, karena `NOT NULL` tidak dapat dipulihkan. Baris itu harus diarsip dahulu.
- Rollback hanya aman sebelum data WP-03 terbentuk.

## 3. State machine

### P0 — sebelum

```
SYSTEM: MENUNGGU_ACC ──ACC──▶ WO P0 (AKTIF → MENUNGGU_VERIFIKASI → SELESAI)
                     └─tolak─▶ MENUNGGU_PENGGANTI ──P0 manual──▶ DIGANTI
ADMIN manual: WO P0 langsung (wajib sesi PASILA)
```

### P0 — sesudah

```
P0 lapangan (FIELD_V1, tanpa ACC) ─▶ WO P0 DITUGASKAN (AKTIF)
  AKTIF ──lapor BEFORE+AFTER──▶ MENUNGGU_VERIFIKASI ──TL setuju──▶ SELESAI
                                                   └─TL tolak──▶ AKTIF (bukti tetap, tanpa pengganti)
  AKTIF ──to-finding──▶ MENJADI_TEMUAN (WO SELESAI_DITERUSKAN, tanpa completed_at)
  AKTIF ──limpahan UTAMA di-ACC──▶ SELESAI_DITERUSKAN
Usulan SYSTEM lama: MENUNGGU_ACC ──tolak──▶ DITOLAK (pengganti opsional → DIGANTI)
```

Aturan:

- Petugas tidak dapat menyetujui laporannya sendiri. Rute review hanya untuk Admin/TL Teknik.
- Semua transisi tercatat di `work_order_status_logs` dan `audit_logs`.
- P0 yang belum tuntas tidak dihitung selesai.
- Baris lama `REPLACEMENT_WAJIB` tetap dibaca dengan label "Ditolak (catatan lama: pengganti pernah diwajibkan, kini tidak wajib)". Tidak ada migrasi otomatis P0 historis.

### Temuan lapangan

```
MENUNGGU_VALIDASI ──TL setuju (POSKO/ROW/HARSUS)──▶ DISETUJUI + satu WO tindak lanjut
                  └─TL tolak (alasan wajib)──────▶ DITOLAK (tanpa WO)
```

### Limpahan

| Jenis | Syarat pengajuan | Saat ACC |
|---|---|---|
| UTAMA | WO induk dapat dikerjakan; satu UTAMA/legacy menunggu per WO | Child WO dibuat, lalu induk menjadi `SELESAI_DITERUSKAN`, dalam satu transaksi. Bila child gagal, induk tidak terminal. |
| INDEPENDEN | WO induk sudah dimulai dan tidak dibatalkan (boleh sudah selesai); boleh lebih dari satu | WO tindak lanjut dibuat dengan jenis target `WORK_ORDER` yang sudah ada, pada koordinat yang dilaporkan, dengan kunci target sendiri (`ESC:<id>`). Untuk ROW berlaku guard titik ROW. Induk tidak berubah dan hanya mendapat log. |
| NULL (legacy) | Klien lama tanpa `escalation_kind` | Bila workflow WP-03 aktif (skema **dan** flag), TL Teknik **wajib memilih** UTAMA/INDEPENDEN saat ACC. Selama flag mati atau tanpa skema, perilaku lama (pekerjaan utama diteruskan) berlaku dan kolom tetap NULL. Tidak ada backfill spekulatif. |

## 4. Konversi P0 menjadi temuan

Endpoint: `POST /api/v1/mobile/p0/{id}/to-finding`. Yang bisa memakainya: tim POSKO dalam cakupan WO P0. Endpoint ini mematuhi flag.

- Alasan minimal 10 karakter. Foto BEFORE/AFTER parsial opsional (maksimal 10 per jenis). GPS dan `occurred_at` opsional.
- File disimpan lebih dulu. Lalu dalam satu transaksi:
  - P0 dan WO dikunci, lalu status diperiksa ulang (`DITUGASKAN`, `DIKERJAKAN`, `DIJADWALKAN_ULANG`);
  - temuan dibuat;
  - media ditautkan;
  - WO dipindah ke `SELESAI_DITERUSKAN` dengan aksi `P0_CONVERTED_TO_FINDING` dan payload `physical_completion=false`;
  - audit dicatat.
- Bila gagal, file dibuang dan tidak ada yang tercatat.
- Idempoten:
  - kunci sama dengan isi sama menghasilkan record yang sama tanpa media ganda;
  - isi berbeda menghasilkan `422`;
  - kunci baru untuk P0 yang sudah menjadi temuan menghasilkan `409`.
- Asal P0 dari WO harian **tidak** dipaksa ke PASILA. `pasila_session_id` hanya terisi bila P0 memang dari sesi.
- Tidak ada konversi otomatis di akhir shift dan tidak ada temuan fiktif. P0 aktif yang shift kerjanya sudah lewat ditampilkan ke Admin sebagai "P0 belum tertangani".

## 5. Validasi temuan oleh TL Teknik

Lokasinya Review & Validasi → tab "Temuan lapangan POSKO".

| Pilihan | Hasil |
|---|---|
| POSKO | P0 baru:<br>• `origin=ADMIN`, `source_type=FIELD_FINDING`, `field_finding_id`;<br>• WO P0 dengan sumber `FIELD_FINDING`;<br>• shift wajib belum berakhir;<br>• target `TEMUAN_LAPANGAN` `FF:<id>`. |
| ROW / HARSUS | `TeamWorkOrderCreator` dengan sumber `FIELD_FINDING`. Parent = WO P0. Target `WORK_ORDER` pada titik temuan (bukan jenis target baru). `lockTarget` aktif, ditambah guard titik ROW. |
| Tolak | Alasan wajib. Tidak ada WO. |

Satu temuan hanya menghasilkan satu tindak lanjut (`follow_up_work_order_id` unik dan dikunci).

## 6. Dampak pada PASILA dan kuota

- WO P0 memakai `work_type=P0`. `WorkOrder::apkuk()`, `ApkukShiftQuota`, ledger, alokasi, dan generator tidak melihatnya. Tes `quotaState()` membuktikan jumlah WO APKUK, ledger, alokasi, dan hasil `PasilaReadinessGate` identik sebelum dan sesudah P0 dibuat.
- P0 tidak membuka atau menutup PASILA. Gate readiness tidak berubah.
- Cutoff, jadwal generator, aturan manual, reschedule, dan ledger tidak diubah.
- Label Kuota Shift:
  - "WO limpahan sah · Reschedule yang disetujui" menjadi "WO pindahan reschedule · Reschedule berlaku langsung ke shift ini; bukan limpahan antar-tim".
  - Angka tetap dihitung dari data nyata.

## 7. Kontrak API (ringkas)

Rincian dan contoh ada di `docs/MOBILE_HANDOVER_WP03.md`. Semua endpoint berada di `/api/v1/mobile` dan memakai envelope `{data, meta}`. Tidak ada versi API baru.

| Endpoint | Flag |
|---|---|
| `POST /p0` | ya (`403 FIELD_P0_DISABLED`) |
| `POST /p0/{id}/to-finding` | ya |
| `GET /p0/by-client-request-id/{key}` | tidak (rekonsiliasi) |
| `GET /p0/{id}/findings/by-client-request-id/{key}` | tidak |
| `POST /work-orders/{id}/escalations` + `escalation_kind`, `latitude`, `longitude`, `asset_label` (opsional) | `escalation_kind` hanya diterima bila flag aktif |
| `GET /work-orders/{id}/escalations/by-client-request-id/{key}` | tidak |

Laporan hasil P0 memakai `POST /work-orders/{id}/reports` yang sudah ada. Alias `POST p0/{id}/report` sengaja **tidak** dibuat agar tidak ada dua jalur idempotensi untuk satu laporan.

## 8. Web Admin

- **P0 index**: kolom sumber membedakan WO harian, PASILA, dan lainnya. Tahap baru "Tidak tuntas, menjadi temuan". Panel "P0 belum tertangani (shift sudah berakhir)". Penjelasan alur diganti.
- **P0 detail**:
  - aman untuk P0 tanpa sesi;
  - panel P0 lapangan, panel temuan beserta tindak lanjut, dan riwayat WO P0;
  - teks "pengganti wajib" diganti.
- **PASILA index dan detail**:
  - "hanya diterbitkan Admin" dihapus;
  - "Pengganti wajib dibuat Admin" dan "Kewajiban pengganti Admin" menjadi "P0 pengganti tidak wajib";
  - opsi pengganti diberi label opsional.
- **Review & Validasi**:
  - kategori "Temuan lapangan POSKO";
  - badge jenis limpahan;
  - pemilih jenis wajib untuk limpahan legacy;
  - teks konfirmasi berbeda untuk UTAMA dan INDEPENDEN.
- **WO detail**:
  - jenis limpahan;
  - label induk sesuai sumber (P0 lapangan, tindak lanjut temuan, atau limpahan);
  - pemilih jenis pada form limpahan Admin bila flag aktif.
- **HARSUS**: penjelasan UTAMA dan INDEPENDEN.
- **Rekonsiliasi Kiriman**: jenis baru Permintaan limpahan, P0 lapangan POSKO, dan Temuan lapangan.
- **Kuota Shift**: label reschedule dibedakan dari limpahan.

Tanpa migrasi (`FieldWorkflowSchema::ready() === false`):

- semua halaman tetap merender tanpa galat SQL;
- tab temuan lapangan menampilkan "migrasi WP-03 belum diterapkan";
- ACC limpahan memakai perilaku lama. Hal yang sama berlaku bila skema ada tetapi flag mati.

## 9. Kompatibilitas legacy

- `GET /p0`:
  - `pasila_session` menjadi `null` untuk P0 dari WO harian. Sebelumnya field ini selalu berupa objek: perubahan bentuk ini **berpotensi breaking**.
  - `stage` lama dipertahankan: `MENJADI_TEMUAN` dipetakan ke `TIDAK_DILANJUTKAN`. Nilai baru ada di `monitoring_stage`.
- `work-feed` `p0.pasila_session_code` dapat `null`. `p0.stage` tidak pernah bernilai `MENJADI_TEMUAN`; nilai itu dipetakan ke `SELESAI_DITERUSKAN` dan nilai baru tersedia di `monitoring_stage`.
- Respons `POST escalations` bertambah field. Field lama tetap ada.
- P0 historis tidak dimigrasikan.
- `backend/AGENTS.md` masih berbunyi "P0 wajib terkait PASILA". Kalimat itu digantikan keputusan Rafi untuk WP-03, tetapi file tidak diubah pada WP-03 (lihat §11).

## 10. Aktivasi (belum dilakukan)

1. Rafi meninjau dan menyetujui migrasi `2026_12_14_000001`. **Selesai untuk DB dev lokal.**
2. Backup, lalu `php artisan migrate` pada DB target. Sudah diterapkan di DB dev lokal (batch 13); belum di DB bersama atau produksi.

Bukti migrasi lokal (14 Desember 2026): migrasi `2026_12_14_000001` diterapkan ke `ulp_sribhawono_dev` (PostgreSQL 18.7, schema `public`, APP_ENV `local`) dengan `--path` spesifik, batch 13, atas persetujuan Rafi khusus DB dev lokal. Sebelumnya `--pretend` ditinjau: seluruhnya aditif, tanpa DROP atau backfill. Integritas sebelum apply: `p0_items`=0, `work_escalations`=0, `work_order_media`=0. Sesudah apply: `p0_items.pasila_session_id` nullable dengan FK tetap ada; `field_findings` 0 baris dengan 15 constraint (PK, FK, unique); tidak ada pending migration; flag tetap `false`. Snapshot 63 tabel: satu-satunya selisih adalah baris tabel baru `field_findings` (0) dan satu baris `migrations`. Empat WO (tiga WO uji `DITUGASKAN`, satu `DIBATALKAN`) dan enam sesi PASILA historis tidak berubah. Smoke read-only pasca-migrasi (mode skema siap, flag mati): 13 halaman Admin (P0, Review, tab temuan lapangan, tab limpahan, PASILA, Kuota Shift, Rekonsiliasi Kiriman, HARSUS, ROW, empat detail WO) HTTP 200 tanpa galat SQL; mobile POSKO `dashboard`/`work-feed`/`pasila`/`p0` 200, lookup `client_request_id` tak dikenal 404, `POST p0` 403 `FIELD_P0_DISABLED`; HARSUS/INSPEKSI/ROW `work-feed` 200 dan `dashboard` 403. Snapshot sesudah smoke identik dengan sesudah migrasi. Migrasi belum diterapkan pada DB bersama (Neon/Railway) atau produksi.
3. Joint test dengan Radit pada lingkungan uji.
4. Set `P0_FIELD_WORKFLOW_ENABLED=true`, lalu `config:clear`.
5. Rollback cepat: set flag `false`. Mutasi baru tertolak `403`; data tetap terbaca.

## 11. Keputusan terbuka

- Apakah P0 dari WO harian juga boleh bersumber dari WO yang sudah `SELESAI`? Saat ini boleh selama WO sudah dimulai; ini keputusan teknis.
- Kebijakan K3 tentang jenis pekerjaan yang layak dikerjakan POSKO: **PLN**.
- Apakah `backend/AGENTS.md` diperbarui mengikuti WP-03: Rafi.
- Duplikasi titik untuk limpahan INDEPENDEN ke HARSUS: target per limpahan, jadi dua limpahan di titik yang sama tidak saling memblokir. ROW memakai guard titik.
- Pengesahan PLN atas keputusan [RAFI]: belum ada.
