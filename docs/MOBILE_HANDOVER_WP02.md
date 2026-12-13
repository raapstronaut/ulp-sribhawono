# Mobile Handover — WP-02

Dokumen ini untuk koordinasi backend dengan pemilik Android. Tidak ada perubahan Flutter/Android pada WP-02.

## Reschedule

Endpoint tidak berubah:

`POST /api/v1/mobile/work-orders/{id}/reschedules`

Payload tetap memerlukan `client_request_id`, `reason_code`, `note`, `proposed_work_date`, dan `proposed_shift_code`. Jika valid, response sekarang merepresentasikan jadwal baru yang sudah efektif: status WO `DIJADWALKAN_ULANG` dan status reschedule `EFEKTIF`. `client_request_id` yang sama harus idempoten dan tidak membuat reschedule kedua.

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

## Joint test minimum

Backend dan Android perlu menguji: pengajuan reschedule langsung efektif, retry idempoten, pengajuan legacy tetap terlihat di Review Admin, PASILA tertahan saat generator belum sukses, PASILA tertahan oleh WO aktif, PASILA siap setelah WO selesai/reschedule efektif, serta Shift C melewati tengah malam. Hasil joint test belum tersedia dalam handover ini.
