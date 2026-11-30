# PLN ULP Sribawono — Mobile API handover V1D

**Tanggal:** 30 November 2026
**Backend checkpoint lokal:** `ea73d95` (`checkpoint/pln-local-cbf6feb2`)
**Status:** V1A–V1C lulus full regression SQLite in-memory; 584 tests, 5464 assertions. Belum deployment, belum smoke test Flutter terhadap server bersama, belum validasi PostgreSQL untuk perubahan API ini.

Dokumen ini mengonsolidasikan perubahan V1A–V1C untuk integrasi Flutter. Kontrak login, detail WO, laporan, foto, offline/retry dan action endpoint yang tidak diubah tetap mengikuti `MOBILE_API_GUIDE.md`. Seluruh contoh data di bawah bersifat ilustratif, bukan data operasional PLN.

## 1. Akses dan versi

Base path: `/api/v1/mobile`. Gunakan base URL backend pengujian yang disepakati kedua pengembang (tidak diasumsikan dalam dokumen ini). Kirim `Authorization: Bearer <token>` dan `Accept: application/json` pada request terautentikasi. Login tetap menggunakan endpoint yang ada. Jangan log atau menaruh token asli di dokumentasi.

| Endpoint | Perubahan | Role |
|---|---|---|
| `GET /bootstrap` | Tambahan target APKUK | Akun lapangan aktif |
| `GET /dashboard` | Ringkasan shift berjalan | POSKO dengan Posko terikat |
| `GET /work-feed` | Filter status dan tanggal di server | Akun lapangan aktif; cakupan WO tetap sesuai role/tim |
| `GET /p0` | Tidak ada perubahan endpoint; koreksi makna target | POSKO |

Endpoint lama tetap dipakai untuk detail, aksi, laporan, dan riwayat WO. Tidak ada endpoint notifikasi baru.

## 2. V1A — Bootstrap dan P0

`GET /api/v1/mobile/bootstrap`

Tambahan field pada `data.current_shift` (potongan respons):

```json
{
  "code": "A",
  "name": "Pagi",
  "time": "08:00–16:00 WIB",
  "index": "1/3",
  "operational_date": "2026-11-30",
  "apkuk_target_per_shift": 6
}
```

- `apkuk_target_per_shift` adalah integer nullable. POSKO dengan Posko terikat: 6 (sumber `InspectionFullGeneratorPilot::TARGET`); selain itu: null. Jangan hardcode 6 pada aplikasi.
- Target berarti produksi WO APKUK SYSTEM baru per Posko per shift asal, bukan jaminan jumlah tugas atau jumlah selesai. Manual dan carry-over bukan pemenuhan target produksi SYSTEM.
- WIB: A 08.00–16.00, B 16.00–00.00, C 00.00–08.00. Shift C pada 1 Desember pukul 02.00 menggunakan `operational_date=2026-11-30`.
- P0 tidak punya target minimal per Posko per shift dan tidak masuk kuota APKUK. Hanya status WO `SELESAI` dihitung selesai; `MENUNGGU_VERIFIKASI` belum selesai. Tidak ada lagi warning `P0_TARGET_BELUM_TERPENUHI` pada penutupan PASILA. P0 yang menunggu ACC atau ditolak belum merupakan WO untuk ditampilkan pada `/p0`.

## 3. V1B — Ringkasan dashboard POSKO

`GET /api/v1/mobile/dashboard`

Tidak memerlukan parameter tanggal/shift/Posko/page. Server menentukan shift berjalan dan Posko dari akun. Endpoint khusus POSKO; untuk role lain gunakan UI/API yang sudah sesuai role. Tidak menjalankan generator dan tidak membuat shift, sesi, alokasi, atau WO.

```json
{
  "data": {
    "current_shift": {"code":"A","name":"Pagi","time":"08:00–16:00 WIB","index":"1/3","operational_date":"2026-11-30"},
    "apkuk": {
      "quota": {"target":6,"system_created_original_shift":4,"allocation_status":"RECORDED","shortfall":2},
      "execution": {
        "scheduled":7,"completed":3,"forwarded":0,"cancelled":0,"remaining":4,
        "by_status":{"DITUGASKAN":3,"DIKERJAKAN":1,"MENUNGGU_VERIFIKASI":0,"RESCHEDULE_DIAJUKAN":0,"DIJADWALKAN_ULANG":0,"SELESAI":3,"SELESAI_DITERUSKAN":0,"DIBATALKAN":0},
        "carry_over":2,"system_scheduled":4,"manual_scheduled":1,"other_scheduled":0
      }
    },
    "pasila":{"session_id":null,"status":null,"section_status":null,"patrol_status":null,"finding_count":null},
    "p0":{"target":null,"scheduled":0,"completed":0,"forwarded":0,"cancelled":0,"remaining":0,"by_status":{"DITUGASKAN":0,"DIKERJAKAN":0,"MENUNGGU_VERIFIKASI":0,"RESCHEDULE_DIAJUKAN":0,"DIJADWALKAN_ULANG":0,"SELESAI":0,"SELESAI_DITERUSKAN":0,"DIBATALKAN":0}}
  },
  "meta":{"server_time":"2026-11-30T09:00:00+07:00"}
}
```


### Kuota dan progres: dua hal berbeda

| Field | Arti |
|---|---|
| `apkuk.quota.target` | Target produksi SYSTEM per Posko per shift asal |
| `apkuk.quota.system_created_original_shift` | Seluruh WO SYSTEM APKUK yang mempunyai provenance generation run pada shift asal tersebut (termasuk dibatalkan/dipindah; termasuk legacy bila ada) |
| `apkuk.quota.allocation_status` | `RECORDED` (strategi pilot INSPEKSI), `LEGACY` (strategi lain), `NOT_RECORDED` (tidak ada alokasi) |
| `apkuk.quota.shortfall` | Kekurangan yang tercatat pada alokasi pilot; null pada LEGACY/NOT_RECORDED. Bukan hitungan ulang kandidat saat ini |
| `apkuk.execution.scheduled` | WO jadwal aktual shift berjalan sesuai FieldWorkScope; tidak termasuk DIBATALKAN |
| `completed` | Hanya SELESAI |
| `forwarded` | SELESAI_DITERUSKAN, terpisah dari completed |
| `cancelled` | DIBATALKAN |
| `remaining` | scheduled − completed − forwarded |
| `by_status` | Semua delapan status termasuk DIBATALKAN, dengan nilai 0 jika tidak ada |
| `carry_over` | WO nonbatal dengan riwayat reschedule lintas shift yang disetujui menuju jadwal ini, sekali per WO |
| `system_scheduled`, `manual_scheduled`, `other_scheduled` | Pembagian WO nonbatal yang bukan carry-over berdasarkan source |

Empat kategori `carry_over + system_scheduled + manual_scheduled + other_scheduled` sama dengan `scheduled`. Perubahan jadwal admin tanpa reschedule yang disetujui tidak dilabeli carry-over. Kuota mencakup agregat seluruh Posko, sedangkan execution mengikuti role, Posko, dan penugasan akun. Jangan samakan kedua scope. `system_created_original_shift` tidak otomatis berarti berasal dari INSPEKSI jika ada legacy. Jangan tampilkan `shortfall=null` sebagai 0 atau 6; gunakan label belum ada alokasi/legacy sesuai status. Endpoint tidak menentukan kekurangan kandidat apabila generator belum berjalan.

Contoh tampilan: target 6, SYSTEM dibuat 4, shortfall 2; WO dijadwalkan 7, selesai 3. Progres pelaksanaan = 3/7, bukan 3/6. Bila scheduled=0, tampilkan belum ada pekerjaan, bukan 100%. Tampilkan forwarded secara terpisah.

### PASILA dan P0

- `pasila.session_id`, `status`, `section_status`, `patrol_status`, `finding_count` semuanya null bila sesi shift berjalan belum ada. Ini bukan patroli nihil/selesai. Sesi tidak dibuat oleh dashboard.
- Status sesi: `DIBUKA` atau `DITUTUP`. Status patroli: `BELUM_ADA_LAPORAN`, `ADA_TEMUAN`, `NIHIL`. Jangan menyamakan status laporan dengan status penutupan.
- `p0.target` selalu null. `p0` menghitung WO terbit pada shift berjalan dalam scope pelaksanaan yang sama, bukan usulan. Field `scheduled`, `completed`, `forwarded`, `cancelled`, `remaining`, `by_status` mengikuti makna di atas.
- Dashboard bukan snapshot transaksi lintas query atau lintas request; refresh dapat menampilkan hitungan yang berubah. Detail dan tindakan tetap melalui endpoint yang sudah ada.

## 4. V1C — Filter work-feed di server

`GET /api/v1/mobile/work-feed` (Bearer token, akun lapangan aktif).
Kontrak respons `data` dan `meta` tetap sama; semua filter dilakukan sebelum pagination 50 WO.
Filter tidak memperluas `FieldWorkScope` (role, Posko, penugasan tim).

| Parameter | Aturan |
| --- | --- |
| `scope` | `active` (default), `history` (status terminal), `all` (keduanya). |
| `status` | Satu kode status atau daftar kode dipisahkan koma. Beririsan dengan scope, bukan menggantikannya. |
| `work_date` | Tanggal jadwal WO yang tepat, `YYYY-MM-DD`. |
| `date_from`, `date_to` | Rentang inklusif, keduanya wajib diberikan jika menggunakan rentang. Tidak digabung dengan `work_date`. |
| `page` | Halaman (tetap 50 WO per halaman). |

Kode status: `DITUGASKAN`, `DIKERJAKAN`, `MENUNGGU_VERIFIKASI`, `RESCHEDULE_DIAJUKAN`, `DIJADWALKAN_ULANG`, `SELESAI`, `SELESAI_DITERUSKAN`, `DIBATALKAN`.
`TERLAMBAT` bukan status tersimpan; gunakan `is_overdue` pada respons. Parameter filter salah menghasilkan 422 dengan `errors` per field. Kirim parameter opsional hanya bila terisi; nilai kosong bukan filter yang sah. Scope tidak dikenal sekarang ditolak (422), bukan diam-diam dianggap active.

Contoh:

- `/work-feed?status=DIKERJAKAN`
- `/work-feed?scope=all&status=DITUGASKAN,SELESAI`
- `/work-feed?work_date=2026-11-30`
- `/work-feed?scope=history&status=SELESAI&date_from=2026-11-01&date_to=2026-11-30&page=2`

`work_date` adalah tanggal jadwal saat ini, bukan tanggal dibuat/selesai; reschedule yang disetujui mengubah jadwal. POSKO Shift C pukul 00.00–08.00 WIB memakai tanggal operasional sebelumnya. Bila UI ingin tanggal shift aktif, gunakan `bootstrap.current_shift.operational_date` (bukan tanggal kalender HP). Filter tanggal mencakup seluruh shift pada tanggal tersebut.

`meta.total` dan `meta.last_page` dihitung setelah filter; reset ke halaman 1 saat filter berubah. Untuk filter status terminal gunakan scope history atau all. Tanpa parameter, feed tetap active; status yang tidak beririsan dengan scope menghasilkan daftar kosong, bukan error. Urutan active: due_at lalu code; history/all: updated_at menurun lalu code. Pagination bukan snapshot lintas request; perubahan WO di antara request dapat mengubah halaman. Endpoint ini tidak membuat/mengubah WO dan tidak mengaktifkan generator.

### Contoh envelope hasil filter

```json
{
  "data": [],
  "meta": {
    "scope": "all",
    "page": 1,
    "last_page": 1,
    "total": 0,
    "server_time": "2026-11-30T09:00:00+07:00"
  }
}
```

Item `data` memakai bentuk WO summary yang sudah ada di `MOBILE_API_GUIDE.md`; filter tidak mengganti model item. Contoh di atas menunjukkan hasil kosong yang sah, bukan kegagalan request.

### Pemetaan filter UI yang disarankan

| UI | Query |
|---|---|
| Semua pekerjaan | `scope=all` |
| Aktif | `scope=active` atau tanpa scope |
| Riwayat | `scope=history` |
| Selesai | `scope=history&status=SELESAI` |
| Campuran aktif dan selesai | `scope=all&status=DITUGASKAN,DIKERJAKAN,SELESAI` |
| Tanggal operasional hari ini | `work_date=<bootstrap.current_shift.operational_date>` |
| Rentang tanggal | `date_from=2026-11-01&date_to=2026-11-30` |

Tanggal mencakup seluruh shift tanggal itu; filter `shift_code`, `work_type`, dan filter server khusus `is_overdue` belum ditambahkan V1C. Jangan menganggap filter work-feed tanggal otomatis menjadi filter shift berjalan. Untuk ringkasan shift, pakai dashboard.

Gunakan query parameter builder Flutter/Dart dengan `status` berupa string dipisah koma (bukan array `status[]`). Reset page=1 saat filter berubah, gunakan `meta.total` untuk total hasil, dan load halaman berikutnya sampai `meta.last_page`. Jangan filter ulang hanya halaman pertama untuk menyatakan total semua data. Respons scope yang valid tetapi tidak cocok dengan status menghasilkan daftar kosong. Abaikan respons request lama jika pilihan filter berubah selama request berlangsung (saran implementasi UI, bukan perubahan backend).

## 5. Penanganan error dan integrasi

| HTTP | Perlakuan aplikasi |
|---|---|
| 200 | Data berhasil; daftar kosong/null tertentu sah sesuai kontrak |
| 401 | Token tidak sah/tidak tersedia; gunakan alur login ulang yang ada |
| 403 | Role/akun/tim tidak berhak; jangan akses dashboard POSKO dari role lain |
| 404 | Detail WO di luar scope atau tidak ditemukan; perlakukan sama |
| 409 | Konflik workflow dari endpoint tindakan; refresh state sebelum tindakan berikutnya |
| 422 | Validasi parameter atau tindakan; tampilkan `errors` per field bila tersedia |

Jangan ubah alur retry idempotent, upload bukti, otorisasi atau verifikasi WO yang sudah ada. Notifikasi tetap belum tersedia; tidak ada endpoint baru untuk notifikasi/push pada paket ini.

## 6. Checklist acceptance Flutter (belum dieksekusi)

- [ ] Backend pengujian benar-benar memuat checkpoint ea73d95; versi lama tidak dianggap sudah memiliki endpoint baru.
- [ ] POSKO: bootstrap menampilkan target nullable dengan benar; non-POSKO tidak menampilkan target APKUK.
- [ ] Dashboard: planned/scheduled, completed, forwarded dan original SYSTEM dipisah; shortfall null tidak diubah menjadi angka.
- [ ] Dashboard: PASILA tanpa sesi berbeda dari nihil; P0 tanpa target minimal.
- [ ] Work-feed: status tunggal, multi-status, tanggal tunggal dan rentang tanggal dikirim ke server.
- [ ] Work-feed: terminal memakai history/all, pergantian filter reset halaman, total mengikuti meta.
- [ ] Shift C: tanggal operasional kemarin benar; bukan tanggal kalender HP.
- [ ] Akun lain tidak memperoleh WO di luar scope; non-POSKO tidak memanggil dashboard POSKO.
- [ ] Error 401/403/422 ditangani; respons kosong tidak dianggap error.
- [ ] Alur WO dan offline/retry lama tetap berfungsi pada aplikasi nyata.

## 7. Sumber dan batas handover

- Commit V1A `c8ddb4b`, V1B `bca2ff1`, V1C `ea73d95` berdasarkan log lokal pengguna. Referensi origin yang ditampilkan masih `3742ef5`.
- Kontrak diperiksa dari patch terpasang `pln-mobile-api-v1a-fix1.patch`, `pln-mobile-api-v1b.patch`, dan `pln-mobile-api-v1c.patch`, termasuk dokumen dan kode di dalamnya. SHA-256 ketiganya cocok dengan installer yang digunakan. Dokumen ini bukan hasil akses langsung ke working tree lokal terbaru.
- Full regression 584 tests / 5464 assertions berasal dari output PHPUnit lokal pengguna; bukan pengujian yang dijalankan ulang untuk dokumen ini.
- Tidak ada perubahan kode runtime, migrasi, sinkronisasi SPS/Neon, atau aktivasi generator pada V1D. Salinan MASTER_DATA masih menunggu pemetaan PLN. Tidak ada klaim production-ready.
