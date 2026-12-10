# Runbook Gladi Bersih — data SPS aktual, transaksi terisolasi

> **Status 10 Des 2026:** tidak dipakai untuk pemaparan. Pemaparan dan pengembangan memakai sistem development utama (APP_ENV=local, skema public, port 8000). Lingkungan ini dipertahankan sebagai cadangan pengujian; pengembangan khusus gladi dihentikan.

Lingkungan: skema PostgreSQL `gladi_bersih` di `ulp_sribhawono_dev` (lokal). Isinya salinan baca-saja data SPS/master dari skema `public`: APKUK 4.809, vegetasi 16.983, aset 17.350, JTM 17.744, keypoint 129, 12 tim, dan 66 personel. Semua WO, temuan, dan laporan yang dibuat saat gladi hanya ada di skema ini; histori operasional di `public` tidak tersentuh. Konfigurasi: `backend/.env.gladi` (di-ignore Git). Pengaturannya: generator dan scheduler mati, PASILA dibuka manual oleh Admin, dan Priority Preview aktif.

## Persiapan (sekali, ±1 menit)

```powershell
cd backend
$php = "$env:USERPROFILE\.config\herd\bin\php84\php.exe"
& $php artisan gladi:prepare --env=gladi --fresh
```

Perintah ini membangun ulang skema `gladi_bersih` saja. Akun dan password baru ditulis ke `storage/app/private/provisioning/gladi/`; hapus berkas lama sebelum menjalankannya. Server: lihat `docs/MOBILE_INSPEKSI_HANDOVER.md` §6.

Uji ulang seluruh alur lewat HTTP (Admin web + API mobile), dengan server gladi berjalan di 127.0.0.1:8001:

```powershell
$env:APP_ENV='gladi'; & $php scripts/gladi-http-smoke.php (Get-Location) http://127.0.0.1:8001
& $php artisan gladi:prepare --env=gladi --fresh   # kembalikan ke keadaan bersih sesudahnya
```

## Urutan peragaan (Admin di laptop, tim di HP)

1. **Admin** login `http://<server>:8001/login` → *PASILA* → **Buka sesi shift berjalan** (6 sesi, satu per Posko).
2. **POSKO APKUK:** Admin → *Kuota Shift* → **Pratinjau baseline** (baca-saja) → *Work Order → Buat* (tiang dari rencana PUGUNG, mis. F.BEDANA.001270) → HP `posko_pugung`: Mulai → Laporan PEMASANGAN_SELESAI (foto before/after, jumlah, petugas shift) → **SELESAI**.
3. **Reschedule:** WO APKUK kedua → HP ajukan reschedule (alasan CUACA) → Admin *Review → Reschedule → ACC* → **DIJADWALKAN_ULANG**.
4. **Limpahan:** WO APKUK ketiga → HP Mulai → Limpahkan ke HARSUS (BUTUH_PADAM) → Admin ACC limpahan (tim HARSUS) → WO asal **SELESAI_DITERUSKAN** → HP `harsus` mengerjakan WO baru → **SELESAI**.
5. **HARSUS manual:** Admin *HARSUS → Buat WO* pada keypoint aktual (mis. FCO BRAJA CAKA, REOG) → HP `harsus` → **SELESAI**.
6. **ROW manual:** Admin *ROW → Buat WO* dari master vegetasi (ID POHON 24494, REOG) → HP `row_tim_1` → **SELESAI**.
7. **INSPEKSI → ROW:** HP `inspeksi_tim_1` kirim kunjungan + temuan VEGETASI_DEKAT_JTM (foto) → Admin *Inspeksi → ACC temuan → Terbitkan WO ROW (Pangkas)* → HP `row_tim_1` → **SELESAI**.
8. **PASILA → P0:** HP `posko_pugung` buka sesi PASILA → temuan POHON_DEKAT_JTM (foto + GPS) → Admin buat P0 dari temuan → HP kerjakan WO P0 → **MENUNGGU_VERIFIKASI** → Admin *Review → Laporan → ACC* → **SELESAI**. Posko lain dapat mengirim **laporan nihil**.
9. **Monitoring Admin:** Dashboard, *PASILA*, *Work Order* (APKUK), *ROW*, *HARSUS*, *P0*, *Monitoring → Prioritas & Distribusi WO* (baca-saja).

Bukti 10 Des 2026: kesepuluh langkah dalam `scripts/gladi-http-smoke.php` lulus lewat HTTP nyata (Admin web dengan CSRF, API mobile dengan token). Aplikasi Android sendiri belum diuji pada perangkat.

## Batasan yang perlu disampaikan saat pemaparan

- Kode alasan dan temuan masih **USULAN**, belum ditetapkan PLN.
- 134 kandidat APKUK masih tertahan karena beda penamaan REC/RECLOSER. Alias sudah disiapkan tetapi **belum diverifikasi PLN**, jadi kandidat itu belum dibagikan ke Posko. Pratinjau dampaknya: `php artisan section-aliases:preview`.
- Rute patroli PASILA belum dioptimasi karena data jaringan jalan belum tersedia.

## Membersihkan

`DROP SCHEMA gladi_bersih CASCADE;`, hapus `backend/.env.gladi`, `storage/app/gladi/`, dan `storage/app/private/provisioning/gladi/`.
