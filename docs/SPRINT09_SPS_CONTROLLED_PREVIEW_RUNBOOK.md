# Runbook — Pembacaan Sumber SPS Aktual Terkendali (preview pertama)

Untuk operator backend (Rafi) pada tahap berikutnya. Dokumen ini **belum dijalankan**: sampai
checkpoint Sprint 09 belum ada pembacaan Google Sheets aktual, apply, maupun sync.

Cakupan: `gangguan:sync`, `keypoint:sync`, `apkuk:sync`. Import vegetasi dan aset **tidak**
termasuk.

## 1. Prasyarat (periksa, jangan ubah)

| Periksa | Harus |
|---|---|
| `APP_ENV` | `local` |
| Database | `ulp_sribhawono_dev`, schema `public`, host lokal |
| Migration | `php artisan migrate:status --pending` → tidak ada yang tertunda (`source_sync_runs` sudah diterapkan 11 Des 2026) |
| Scheduler | tidak berjalan (tidak ada `schedule:run`/`schedule:work`) |
| Generator APKUK / pembuka PASILA otomatis | nonaktif |
| Kredensial Google Sheets | berkas ada (cek keberadaan saja; **jangan** menampilkan isi) |

- Jangan memakai `--env` pada command artisan apa pun.
- Catat ringkasan baris tabel bisnis sebelum mulai (jumlah dan checksum per tabel, dalam
  transaksi READ ONLY) untuk dibandingkan sesudahnya.

## 2. Dry-run (setelah disetujui)

```
php artisan gangguan:sync --dry-run
php artisan keypoint:sync --dry-run
php artisan apkuk:sync --dry-run
```

**Yang ditulis:**

| Command | Data bisnis | Metadata audit |
|---|---|---|
| `gangguan:sync --dry-run` | tidak ada | 1 baris `source_sync_runs` (mode/status `DRY_RUN`) |
| `keypoint:sync --dry-run` | tidak ada | 1 baris `source_sync_runs` (mode/status `DRY_RUN`) |
| `apkuk:sync --dry-run` | tidak ada | tidak ada; dry-run APKUK tidak dicatat, sesuai kontrak lama `apkuk_sync_runs` |

Ketiganya **membaca** Google Sheets (akses eksternal baca saja).

## 3. Meninjau hasil

Setiap dry-run yang lolos mencetak `PREVIEW_FINGERPRINT=<64 heksadesimal>`. Sidik ini mengikat:
- isi sumber ternormalisasi, termasuk baris yang ditolak;
- selisih: baru, berubah per kolom, hilang, tidak valid;
- dampak ke WO/temuan;
- keadaan awal tabel tujuan di PostgreSQL;
- kebijakan yang memengaruhi hasil: identitas sumber, pengaman, aturan normalisasi, batas `--max-*`.

**Periksa per sumber:**

| Sumber | Periksa |
|---|---|
| Gangguan | baru / berubah; klasifikasi penyebab berubah; penyulang/lokasi berubah; hilang dari sumber (tetap disimpan); baris tidak valid (tanpa ID, tanggal, angka) |
| Keypoint | identitas hilang (sync menolak); koordinat berubah, dipisah: pernah dirujuk temuan / temuan terbuka / WO aktif / histori pekerjaan |
| APKUK | rencana (baru, diperbarui, hilang → antrean, identitas ditahan); pelanggaran pengaman; dampak WO aktif dan POSKO |

**Mencatat persetujuan:** catat fingerprint, waktu dry-run, dan keputusan reviewer di catatan
review. Fingerprint bukan rahasia, tetapi juga bukan izin: apply tetap butuh persetujuan
tertulis.

## 4. Apply (bukan bagian tahap ini)

Setelah disetujui:

```
php artisan gangguan:sync --preview=<fingerprint>
php artisan keypoint:sync --preview=<fingerprint>
php artisan apkuk:sync --preview=<fingerprint>   # dengan opsi --max-* yang sama seperti dry-run
```

- Apply dengan `--preview` hanya berjalan bila audit dapat dicatat.
  - Gangguan/keypoint: status SUCCESS dicatat di transaksi yang sama dengan data. Bila gagal
    dicatat, seluruh apply dibatalkan.
  - APKUK: tercatat di `apkuk_sync_runs.details.approved_preview`.
- `SPS_SYNC_REQUIRE_PREVIEW=true` mewajibkan `--preview` untuk ketiga sumber. Mengubah `.env`
  butuh persetujuan; default `false` agar cron lama tidak berubah.

## 5. Penolakan preview

Apply ditolak tanpa menulis data bisnis bila sidik yang dihitung ulang berbeda dari `--preview`.
Hasilnya status `FAILED`, tahap `PREVIEW_BINDING`. Penyebabnya bisa:
- sumber berubah;
- data PostgreSQL berubah (termasuk baris yang "tidak berubah");
- dampak WO/temuan berubah;
- batas pengaman berubah.

Pemeriksaan diulang setelah kunci database diambil.

**Tindakan:** jalankan dry-run baru, tinjau ulang, dan setujui fingerprint baru. Jangan memakai
fingerprint lama.

**Batas perlindungan:**
- Kunci hanya dipegang command sync. Penulis lain yang tidak memakai kunci yang sama, misalnya
  edit manual langsung di database, tidak dihalangi selama transaksi berjalan.
- Run `STARTED` yang tidak selesai lebih dari 30 menit dilaporkan "hasil tidak diketahui"
  (`ops:sync-status`).

## 6. Sesudah

- Bandingkan ringkasan tabel bisnis dengan langkah 1. Setelah dry-run, yang boleh bertambah hanya
  `source_sync_runs`.
- Periksa 3 WO uji tetap DITUGASKAN dan 6 sesi PASILA tidak berubah.
