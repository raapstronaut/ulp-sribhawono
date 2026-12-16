# WP-09B — Penutupan Gap Akhir Kontrak Mobile (B6–B8)

Tanggal: 16 Des 2026 · Pemilik backend: Rafi · Konsumen: Flutter (Radit)
Basis: `143523a` (main = origin/main). Semua perubahan **aditif**: tidak ada migration, flag, `.env`, atau perubahan lifecycle.

## 1. Ringkasan verifikasi

| Gap | Hasil verifikasi terhadap source | Status |
|---|---|---|
| **B6** Koreksi temuan INSPEKSI oleh petugas | Terkonfirmasi gap. Yang ada hanya jalur TL/Admin web (WP-05): `requestCorrection` (MENUNGGU_VALIDASI → PERLU_KOREKSI, catatan di `validation_note`) dan `correctFinding` (khusus Admin, PERLU_KOREKSI → MENUNGGU_VALIDASI, hanya mengubah `suggested_team_type`, `apkuk_no_tiang`, `apkuk_target_quantity`). Tidak ada endpoint mobile, tidak ada penyimpanan `client_request_id` koreksi, tidak ada riwayat koreksi terstruktur selain audit log. | **BLOCKED** — butuh migration + keputusan bisnis (§4). Tidak diimplementasikan. |
| **B7** Foto temuan INSPEKSI | Terkonfirmasi gap. Mobile hanya menerima `photo_count`; foto hanya dapat dibuka TL lewat web (`admin.media.inspections`, tidak diubah). | **SELESAI** |
| **B8** Foto temuan lapangan hasil P0 | Terkonfirmasi gap. Foto disimpan di `work_order_media` (`field_finding_id`, `work_order_report_id = null`), sehingga endpoint media WO (wajib laporan) tidak melayaninya, dan `GET /p0/{id}/media/{media}` hanya melayani foto temuan **sumber** (PASILA/INSPEKSI). | **SELESAI** |

Mekanisme yang sudah ada dan dipakai ulang:
- Pola respons media privat yang sudah ada: `Storage::disk()->response`, whitelist MIME, `Cache-Control: private, no-store` dan `nosniff`.
- `FieldWorkScope` / `findScoped` (POSKO), cakupan `field_team_id` (INSPEKSI), dan `FieldWorkflowSchema::ready()`.

## 2. Endpoint baru (read-only)

### B7 — `GET /api/v1/mobile/inspections/{inspection}/findings/{finding}/media/{media}`
Route `api.mobile.inspections.media`. Ketiga parameter harus UUID.

- **Otorisasi:** akun tim INSPEKSI; selain itu → 403. Media harus milik `finding`, `finding` harus milik `inspection`, dan `inspection.field_team_id` harus sama dengan tim akun. Jika satu syarat gagal → 404, tanpa membocorkan keberadaan data.
- **Respons 200:** biner gambar dengan header berikut:
  - `Content-Type` sesuai whitelist (jpeg/png/webp/heic/heif; selain itu `application/octet-stream`);
  - `Cache-Control: private, no-store`, `X-Content-Type-Options: nosniff`, `Content-Disposition: inline`.
- **Berkas hilang di disk:** 404 `{"message": "Foto temuan tidak ditemukan."}`. Baris media tidak diubah.
- Path filesystem dan disk tidak pernah dikirim, dan berkas tidak dipindah ke public storage.

`GET /api/v1/mobile/inspections/{id}` (WP-09A) mendapat field aditif `findings[].photos`. Datanya dimuat lewat eager load, sehingga jumlah query tetap walau jumlah temuan bertambah. Contoh aktual:

```json
{
  "id": "01a27e27-c514-71d1-ae93-97a21a69c8f6",
  "finding_code": "POHON_DEKAT",
  "photo_count": 1,
  "validation_status": "MENUNGGU_VALIDASI",
  "validation_label": "Menunggu validasi",
  "validation_note": null,
  "has_follow_up_work_order": false,
  "photos": [
    {
      "id": "01a27e27-c515-711c-9212-ea42ee043f8e",
      "mime_type": "image/jpeg",
      "size_bytes": 727,
      "captured_at": "2026-10-29T01:00:00+00:00",
      "uploaded_at": "2026-10-29T02:00:00+00:00",
      "url": "/api/v1/mobile/inspections/01a27e27-c512-728b-a61d-8e1d6ce78d8b/findings/01a27e27-c514-71d1-ae93-97a21a69c8f6/media/01a27e27-c515-711c-9212-ea42ee043f8e"
    }
  ]
}
```

Record lama tanpa media menghasilkan `"photos": []`. Endpoint rekonsiliasi `GET /inspections/by-client-request-id/{id}` **tidak berubah**; strukturnya dikunci oleh test.

### B8 — `GET /api/v1/mobile/p0/{p0}/field-finding/media/{media}`
Route `api.mobile.p0.field-finding-media`.

- **Otorisasi:** akun POSKO; selain itu → 403. P0 harus berada dalam cakupan tim (`findScoped`, sama dengan `GET /p0/{id}`). Media harus ber-`field_finding_id` sama dengan temuan lapangan P0 tersebut. Jika satu syarat gagal → 404.
- Jika P0 belum punya temuan lapangan, atau skema field workflow belum siap → 404 `{"message": "Foto temuan lapangan tidak ditemukan."}`.
- Berkas fisik tidak diduplikasi: endpoint melayani baris `work_order_media` yang sama dengan yang dibuat saat konversi `to-finding`.
- Pemisahan sumber foto:
  - **foto temuan sumber** (PASILA/INSPEKSI) tetap di `finding.photos` dan `GET /p0/{id}/media/{media}`;
  - **foto temuan lapangan** ada di `field_finding.photos` dan endpoint baru ini.
  - Masing-masing endpoint menolak (404) ID foto milik endpoint lainnya.
- Lifecycle tidak berubah: `stage`, `monitoring_stage` (`MENJADI_TEMUAN` dan `SELESAI_DITERUSKAN`), serta relasi P0, WO asal dan PASILA tetap seperti semula.

`GET /api/v1/mobile/p0/{id}` mendapat field aditif `field_finding.photos`, khusus di detail; list tidak berubah. Contoh aktual:

```json
"field_finding": {
  "id": "01a27e27-c4e9-7118-8b0a-1e4182778d53",
  "code": "TMN-P0L-20261029A-PUGUNG-01",
  "kind": "P0_TIDAK_TUNTAS",
  "validation_status": "MENUNGGU_VALIDASI",
  "follow_up": null,
  "photos": [
    {
      "id": "01a27e27-c4ea-7356-bbe1-5c8cea909764",
      "type": "BEFORE",
      "mime_type": "image/jpeg",
      "size_bytes": 727,
      "captured_at": "2026-10-29T02:00:00+00:00",
      "uploaded_at": "2026-10-29T02:00:00+00:00",
      "url": "/api/v1/mobile/p0/01a27e27-c4ce-703c-ac2a-9f2ff6418511/field-finding/media/01a27e27-c4ea-7356-bbe1-5c8cea909764"
    }
  ]
}
```

### Kontrak error (B7/B8)

| Kode | Arti | Tindakan Flutter |
|---|---|---|
| 401 | Token tidak valid | Alur login ulang yang sudah ada |
| 403 | Peran akun salah. Pesan B7 memakai teks lama `"Hanya akun tim INSPEKSI yang dapat mencatat inspeksi."` | Sembunyikan fitur; jangan retry |
| 404 | Di luar cakupan, relasi tidak cocok, belum ada temuan lapangan, atau berkas hilang | Tampilkan placeholder "Foto tidak tersedia"; jangan retry otomatis |

Kedua endpoint hanya membaca. Karena itu tidak ada idempotensi atau rekonsiliasi khusus: retry GET aman.

## 3. Instruksi integrasi Flutter (Radit)

1. Gunakan `url` relatif dari respons dan gabungkan dengan base URL API. Jangan menyusun path sendiri.
2. Kirim header `Authorization: Bearer <token>` saat mengunduh gambar, misalnya `Image.network(url, headers: ...)` atau unduh lewat Dio. URL tidak berfungsi tanpa token.
3. Jangan simpan cache gambar ke penyimpanan persisten (server mengirim `no-store`). Cache di memori selama layar terbuka tidak masalah.
4. **INSPEKSI:** foto temuan ada di layar detail kunjungan dari `GET /inspections/{id}` → `findings[].photos`. Endpoint list dan rekonsiliasi tetap hanya membawa `photo_count`.
5. **P0:**
   - di detail P0, tampilkan dua galeri terpisah, "Foto temuan sumber" (`finding.photos`) dan "Foto temuan lapangan" (`field_finding.photos`, dengan label `type` BEFORE/AFTER bila ada);
   - `field_finding` bisa `null`;
   - `field_finding.photos` hanya ada di detail, tidak di list.
6. Perlakukan field baru sebagai opsional (`?? []`) agar tetap kompatibel dengan backend lama.
7. **B6:** belum ada endpoint koreksi untuk petugas. Untuk temuan berstatus `PERLU_KOREKSI`:
   - tampilkan `validation_label` dan `validation_note` (catatan TL) secara read-only dari `GET /inspections/{id}`;
   - perbaikan sementara dilakukan Admin/TL di web (`correctFinding`);
   - jangan membuat tombol "Kirim koreksi" yang memanggil `POST /inspections` ulang, karena itu akan menjadi kunjungan baru atau replay idempotensi, bukan koreksi.

## 4. B6 — desain usulan dan blocker (perlu keputusan)

Alur yang diminta adalah: petugas kirim, TL minta koreksi, petugas membaca catatan dan mengirim perbaikan, temuan kembali ke MENUNGGU_VALIDASI, lalu TL memvalidasi ulang dengan riwayat yang dapat dilacak.

Alur ini **tidak bisa dibuat aman tanpa migration**:

- **Idempotensi dan rekonsiliasi** koreksi butuh `client_request_id` yang disimpan permanen dengan constraint unik. Saat ini tidak ada kolom atau tabel untuk itu. Kunci `client_request_id` di `inspections` milik kunjungan, bukan koreksi.
- **Riwayat koreksi tanpa menimpa data asli**, termasuk foto lama yang tidak boleh dihapus, butuh tabel snapshot. `inspection_finding_media` tidak punya penanda "foto koreksi ke-n", jadi foto baru akan bercampur dengan bukti asli.

Desain usulan (belum dibuat):

- **Tabel `inspection_finding_corrections`:** `id`, `inspection_finding_id`, `client_request_id` (unik per tim), `field_team_id`, `submitted_by_user_id`, `requested_note` (salinan `validation_note` saat diminta), `before` (JSON), `after` (JSON), `officer_note`, `submitted_at`, `request_hash`.
- **Kolom nullable `correction_id`** pada `inspection_finding_media`, sehingga foto koreksi terpisah dari bukti asli.
- **`POST /api/v1/mobile/inspections/{inspection}/findings/{finding}/corrections`** (multipart):
  - hanya menerima temuan tim sendiri dengan status `PERLU_KOREKSI` dan `follow_up_work_order_id = null`;
  - `lockForUpdate` mencegah balapan dengan koreksi TL di web;
  - status kembali ke `MENUNGGU_VALIDASI`; **tidak pernah** menjadi `DISETUJUI`;
  - `submission_status` milik koreksi (`DITERIMA`) terpisah dari `validation_status` milik temuan;
  - status lain → 409; replay kunci sama → respons sama; kunci sama dengan isi berbeda → 422.
- **`GET .../corrections/by-client-request-id/{key}`** untuk rekonsiliasi setelah timeout.

Keputusan bisnis yang dibutuhkan (TL Teknik / Rafi):

1. Field apa saja yang boleh diubah petugas: deskripsi, foto tambahan, koordinat, label aset? Klasifikasi (`suggested_team_type`, APKUK tiang/kuantitas) sejauh ini wewenang TL/Admin (WP-05).
2. Apakah petugas boleh **mengganti** foto, atau hanya **menambah**? Usulan: hanya menambah.
3. Perilaku saat TL dan petugas mengoreksi bersamaan. Usulan: siapa pun yang lebih dulu memindahkan status menang; yang lain mendapat 409.
4. Batas jumlah siklus koreksi, dan apakah temuan yang sudah punya WO tindak lanjut boleh dikoreksi. Usulan: tidak boleh (409).

Setelah keempat keputusan disetujui, implementasi membutuhkan satu migration aditif (tabel baru dan satu kolom nullable) yang harus di-apply terpisah dengan prosedur checkpoint migration yang biasa.

## 5. Hasil regresi

Lingkungan uji: SQLite in-memory (`OperationsTestCase`), tanpa DB pengembangan.

| Cakupan | Hasil |
|---|---|
| Uji baru `MobileApiFinalGapWp09bTest` (B7 + penjaga B6) | 6/6 |
| Uji baru di `FieldP0WorkflowTest` (B8) | 2/2 |
| Targeted (FieldP0Workflow, Inspection, MobileApi, P0, Pasila) | 179/179 |
| Full backend | **1066/1066** (sebelumnya 1058, ditambah 8 uji baru) |
| PHP lint (5 file), Pint (scoped), `git diff --check` | bersih |

Skenario yang diuji:
- **Jalur utama:** happy path dan header privat; field `photos` di detail.
- **Otorisasi:** tim INSPEKSI lain → 404; POSKO → 403 (B7); HARSUS → 403 (B8); POSKO lain → 404 (B8).
- **Relasi salah:** media temuan lain atau kunjungan lain → 404; URL bukan UUID → 404.
- **Data lama dan berkas hilang:** berkas hilang → 404 tanpa mengubah baris; record lama tanpa media → `photos: []`.
- **Kompatibilitas:** jumlah query detail konstan (1 vs 3 temuan); kontrak rekonsiliasi INSPEKSI tidak berubah.
- **Pemisahan sumber foto (B8):** endpoint foto sumber dan foto temuan lapangan saling menolak.
- **Lifecycle B8:** stage tidak berubah; P0 tanpa temuan lapangan → 404; skema belum siap → 404.
- **Penjaga B6:** belum ada route koreksi mobile; route TL/Admin tetap ada.

## 6. Risiko kompatibilitas

- Hanya ada field tambahan pada respons detail; field lama tidak berubah. Klien lama yang mengabaikan field asing tidak terdampak.
- Ukuran respons `GET /inspections/{id}` dan `GET /p0/{id}` bertambah sesuai jumlah foto (metadata saja, tanpa biner).
- Pesan 403 B7 memakai teks lama ("…mencatat inspeksi"). Klien sebaiknya bergantung pada kode status, bukan teks.
