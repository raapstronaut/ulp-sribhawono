# WP-02 — Siklus Operasional POSKO

Status: implementasi lokal di branch `main`; migration ledger diterapkan pada database development lokal 14 Desember 2026. Dokumen ini adalah handover teknis-operasional; bukan persetujuan PLN dan bukan bukti GO LIVE.

## Keputusan yang dipakai

Keputusan berikut dicatat sebagai keputusan pengembangan Rafi untuk WP-02:

- **D-01:** reschedule mobile yang valid menjadi efektif langsung. `MENUNGGU_ACC` tetap dibaca sebagai status legacy; Review & Validasi tetap tersedia untuk antrean lama dan koreksi Admin.
- **D-02:** kuota rutin memakai ledger append-only. Generator dan reschedule efektif memakai slot; pembatalan tidak menghapus histori slot. P0, reopen, penggantian target, dan WO manual berada di luar kuota rutin.
- **D-03:** WO manual Admin boleh melebihi enam. Monitor memisahkan `routine_total` dari `manual/outside_quota`; WO manual tidak mengambil slot generator.
- **D-04:** generator normal berjalan 15 menit setelah awal shift. Catch-up dibuka sampai tepat dua jam sebelum akhir shift; setelah cutoff tidak ada penerbitan otomatis.
- **D-10:** `SELESAI_DITERUSKAN` tetap dipertahankan untuk limpahan utama. Temuan/eskalasi independen tidak boleh menutup WO asal.

## Generator dan kuota

Hari operasional tetap 08:00–08:00 WIB dengan A 08:00–16:00, B 16:00–00:00, dan C 00:00–08:00. Jadwal generator normal adalah 08:15, 16:15, dan 00:15. Scheduler mendaftarkan polling tiap 15 menit; idempotensi dan unique allocation memastikan polling catch-up tidak membuat WO ganda.

Per Posko dan shift, target rutin adalah enam slot. Carry-over reschedule efektif mendapat prioritas kuota, lalu generator mengisi slot kosong dengan kandidat valid. Run yang tidak menghasilkan kandidat dicatat sebagai `EMPTY`; run ulang setelah alokasi selesai dicatat sebagai `ALREADY_DONE`. Status `NOT_YET` dan `CUTOFF` dicatat tanpa menerbitkan WO.

`apkuk_quota_ledger_entries` adalah migrasi aditif dan append-only. Event key unik membuat pencatatan retry aman. Kolom `counts_toward_routine` membedakan pemakaian enam slot dari pekerjaan manual/di luar kuota. Migration ini sudah diterapkan pada `ulp_sribhawono_dev`; ledger tetap kosong karena tidak ada backfill dan tidak ada ledger historis fiktif. Service tetap memakai allocation dan data WO legacy sebagai fallback baca untuk histori sebelum migration.

## Reschedule

Endpoint mobile yang ada tetap dipakai: `POST /api/v1/mobile/work-orders/{id}/reschedules`. Validasi alasan, catatan, tanggal, shift, dan `client_request_id` dilakukan server-side. Transaksi mengunci WO dan shift tujuan, memindahkan jadwal, mengubah status menjadi `DIJADWALKAN_ULANG`, lalu mencatat event `RESCHEDULE` pada ledger.

Status `RESCHEDULE_DIAJUKAN` dan `DISETUJUI` tidak dihapus agar data lama dapat dibaca. Approval Admin lama bersifat kompatibilitas; pengajuan baru tidak menunggu approval untuk menjadi efektif. Setiap reschedule efektif berikutnya tetap dicatat sebagai event terpisah.

## Gate PASILA

Opener, Web Admin, dan API mobile memakai `PasilaReadinessGate` yang sama. Satu Posko hanya dianggap siap bila:

1. ada run generator `COMPLETED`, `EMPTY`, atau `ALREADY_DONE` untuk Posko/shift tersebut;
2. tidak ada WO aktif `DITUGASKAN` atau `DIKERJAKAN`;
3. tidak ada pengajuan legacy `RESCHEDULE_DIAJUKAN` yang belum diputuskan;
4. WO `DIJADWALKAN_ULANG` dengan reschedule efektif dan WO terminal tidak memblokir.

Jika generator gagal, belum berjalan, atau cutoff tanpa run sukses untuk Posko, PASILA tetap tertahan. Sesi historis tidak ditutup otomatis; readiness hanya mengatur pembukaan/sajian status saat ini.

## Aktivasi dan batasan handover

- Migrasi ledger **sudah dijalankan** pada database development lokal `ulp_sribhawono_dev`; migration lain tidak dijalankan.
- Tidak ada backfill dan ledger tetap kosong setelah penerapan; histori WO lama tetap dibaca melalui fallback legacy.
- Flag generator dan opener tetap nonaktif di lingkungan lokal; scheduler tidak dijalankan selama pekerjaan ini.
- Tidak ada sync/apply SPS, generator produksi, perubahan data bisnis, atau perubahan Flutter.
- Sebelum aktivasi operasional/produksi: snapshot/checksum, uji restore environment target, smoke test, joint test Web Admin–Android, dan persetujuan aktivasi flag wajib selesai.

## Bukti pengujian lokal

Targeted closeout suite WP-02: **169 tests passed, 2.133 assertions**. Smoke/render contract suite terisolasi: **103 tests passed, 1.381 assertions**. Full backend regression: **982 tests passed, 9.438 assertions**. Cakupan meliputi generator, idempotensi, lock, cutoff, kuota manual, reschedule efektif, gate PASILA, opener, snapshot penutupan, halaman Admin, dan kontrak API mobile. Tidak ada klaim concurrency PostgreSQL penuh atau kompatibilitas Android sebelum joint test.

Post-migration PostgreSQL: migration tercatat pada batch 12, tidak ada migration pending, ledger memiliki 0 entry, dan checksum/jumlah tabel bisnis tidak berubah. Status WO tetap `DIBATALKAN=1`, `DITUGASKAN=3`; status PASILA tetap `DIBUKA=6`.

### Smoke render langsung PostgreSQL (14 Desember 2026)

Dijalankan in-process terhadap `ulp_sribhawono_dev` (PostgreSQL 18.7, schema `public`).

Cara menjalankan:

- Tidak memakai server atau port baru.
- Setiap request dijalankan di dalam transaksi `READ ONLY`.
- Sesi dan cache memakai driver `array`.
- Admin diwakili `ADMIN_LOCAL`.
- Akun lapangan memakai `Sanctum::actingAs` in-process, sehingga tidak ada token yang dibuat.

**Web Admin: HTTP 200 dan tidak ada SQL error untuk semua halaman berikut:**

- Dashboard
- POSKO (`admin/work-orders`)
- Kuota Shift
- Detail WO APKUK aktif dan WO APKUK dibatalkan
- Detail WO ROW
- Detail WO HARSUS
- PASILA Monitor
- Review & Validasi

**Hasil pemeriksaan Web Admin:**

- Sidebar detail WO ROW mengarah ke `admin/row`, dan detail WO HARSUS ke `admin/harsus`.
- Kuota Shift A 14/12/2026 menampilkan 0 WO nyata, generator 08:15 WIB, cutoff catch-up 14:00 WIB, dan status generator nonaktif. Tidak ada angka kuota fiktif.
- PASILA Monitor menampilkan "PASILA belum tersedia, menunggu penerbitan WO" untuk keenam POSKO. Tanpa run generator, gate tidak membuka sesi.

**API mobile:**

| Endpoint | Hasil |
|---|---|
| `GET dashboard` | POSKO: 200, memuat `current_shift`, `apkuk.quota`, `pasila`, `p0`. HARSUS, ROW, INSPEKSI: 403 sesuai kontrak dashboard khusus POSKO. |
| `GET work-feed` | 200 untuk keempat peran. HARSUS dan ROW hanya melihat WO uji timnya masing-masing. Akun POSKO sampel (JABUNG) kosong karena WO APKUK aktif milik PUGUNG. |
| `GET pasila` | POSKO: 200. Sesi historis 7 Nov tetap terbaca dengan status `DIBUKA`, dengan `readiness` = `WAITING_GENERATOR` dan status generator `NOT_RUN`. |

**Postcheck:** snapshot jumlah baris dan md5 seluruh 63 tabel sebelum dan sesudah smoke test identik.

**Batasan:**

- Concurrency PostgreSQL aktual belum diuji.
- Kompatibilitas aplikasi Android menunggu joint test.
