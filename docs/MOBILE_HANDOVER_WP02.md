# Mobile Handover — WP-02

Dokumen ini untuk koordinasi backend dengan pemilik Android. Tidak ada perubahan Flutter/Android pada WP-02.

## Endpoint terdampak

Endpoint API tetap berada di bawah `/api/v1/mobile` dan memakai envelope `{ data, meta }`.
Endpoint yang perlu diverifikasi oleh client WP-02 adalah:

- `GET /work-feed`, `GET /work-orders/{id}`, dan `GET /dashboard` untuk status, tanggal, shift, dan kesiapan kerja.
- `POST /work-orders/{id}/reschedules` untuk reschedule langsung efektif.
- `GET /work-orders/{id}/reports/by-client-request-id/{clientRequestId}` untuk rekonsiliasi laporan setelah timeout.
- `GET /pasila`, `GET /pasila/{id}`, `POST /pasila/{id}/findings`, `POST /pasila/{id}/nil-report`, dan `POST /pasila/{id}/close`.
- `GET /pasila/{id}/findings/by-client-request-id/{clientRequestId}` untuk rekonsiliasi temuan PASILA setelah timeout.

Endpoint detail tetap membatasi data ke tim/Posko pemilik. Sesi atau kiriman yang tidak tersedia dalam cakupan client menghasilkan `404` dengan pesan operasional yang jelas; itu tidak membuka akses ke data Posko lain.

## Reschedule

Endpoint tidak berubah:

`POST /api/v1/mobile/work-orders/{id}/reschedules`

Payload tetap memerlukan `client_request_id`, `reason_code`, `note`, `proposed_work_date`, dan `proposed_shift_code`. Jika valid, response sekarang merepresentasikan jadwal baru yang sudah efektif: status WO `DIJADWALKAN_ULANG` dan status reschedule `EFEKTIF`. `client_request_id` yang sama harus idempoten dan tidak membuat reschedule kedua.

Contoh response sukses:

```json
{
  "data": {
    "reschedule_id": "uuid-reschedule",
    "status": "EFEKTIF"
  },
  "meta": {
    "idempotent_replay": false
  }
}
```

Detail WO setelahnya adalah sumber kebenaran untuk `work_date`, `shift_code`, `scheduled_start_at`, dan `due_at` tujuan.

Status lama `RESCHEDULE_DIAJUKAN`, `DISETUJUI`, dan `DITOLAK` tetap dibaca untuk histori. `MENUNGGU_ACC` hanya berlaku untuk data legacy; jangan menganggapnya sebagai response normal dari pengajuan baru.

## Work feed

Work feed tetap menjadi sumber daftar WO berdasarkan tim dan cakupan shift. Client harus membaca status dari response server dan tidak menghitung sendiri apakah reschedule mengurangi kuota. WO yang efektif dijadwalkan ulang membawa tanggal/shift tujuan dari server.

## PASILA

Response PASILA tetap memakai endpoint yang ada. Field `data.readiness` bersifat aditif pada index, show, dan hasil close, dengan bentuk utama:

```json
{
  "ready": false,
  "status": "WAITING_GENERATOR",
  "label": "PASILA belum tersedia",
  "reason": "Menunggu penerbitan WO.",
  "code": "WAITING_GENERATOR",
  "generator": {
    "status": "NOT_RUN",
    "run_id": null,
    "normal_at": "2026-12-13T08:15:00+07:00",
    "cutoff_at": "2026-12-13T14:00:00+07:00"
  },
  "blocking_work_orders": [],
  "forwarded_count": 0
}
```

Status readiness yang perlu ditampilkan dengan aman: `READY`, `WAITING_GENERATOR`, `GENERATOR_FAILED`, `GENERATOR_CUTOFF`, `WORK_INCOMPLETE`, dan `INVALID_RESCHEDULE`. `reason` adalah pesan operasional; `code` adalah nilai stabil untuk UI/telemetri. Field baru tidak menghapus field sesi lama.

## Retry dan error handling

- Simpan `client_request_id` sebelum retry dan kirim nilai yang sama sampai menerima hasil definitif.
- Jangan retry otomatis dengan payload baru ketika timeout; gunakan endpoint rekonsiliasi yang sudah ada bila tersedia.
- Status 422 tetap berarti validasi bisnis (alasan/tanggal/shift/cakupan tidak sah); tampilkan pesan server.
- Status 409/423 dapat berarti konflik state atau lock shift; retry terbatas dengan backoff, lalu minta pengguna memuat ulang.
- Status readiness `GENERATOR_FAILED` atau `GENERATOR_CUTOFF` bukan izin untuk membuka PASILA secara paksa dari mobile.

## Kompatibilitas client lama

Perubahan readiness dan status `EFEKTIF` bersifat additive pada response server. Namun kompatibilitas Android lama **belum diverifikasi**: jangan menyatakan build mobile siap operasional hanya berdasarkan review backend. Client lama harus sekurang-kurangnya mengabaikan field tambahan, membaca status WO dari server, dan tidak menganggap semua reschedule selalu `MENUNGGU_ACC`. Verifikasi aktual dilakukan bersama Radit pada joint test.

## Rencana aktivasi bersama Radit

Aktivasi dilakukan bertahap setelah migration ledger disetujui dan diterapkan oleh Rafi:

1. Rafi memberi checkpoint migration status dan smoke test backend; flag generator, opener otomatis, dan scheduler tetap nonaktif.
2. Radit menguji response baru pada build Android yang ditentukan, termasuk retry dengan `client_request_id` yang sama dan rekonsiliasi setelah timeout.
3. Backend dan Android menjalankan joint test untuk reschedule langsung efektif, gate PASILA per Posko/shift, sesi historis, Shift C lintas tengah malam, dan akses `404` di luar cakupan.
4. Hasil, versi build, dan masalah yang ditemukan dicatat; tanpa hasil joint test, WP-02 tidak diklaim kompatibel atau siap aktivasi mobile.

## Joint test minimum

Backend dan Android perlu menguji: pengajuan reschedule langsung efektif, retry idempoten, pengajuan legacy tetap terlihat di Review Admin, PASILA tertahan saat generator belum sukses, PASILA tertahan oleh WO aktif, PASILA siap setelah WO selesai/reschedule efektif, serta Shift C melewati tengah malam. Hasil joint test belum tersedia dalam handover ini.
