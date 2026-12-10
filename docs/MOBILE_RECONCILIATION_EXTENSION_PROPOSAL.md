# Usulan Perluasan Rekonsiliasi `client_request_id` (Sprint 03)

Status: tahap 1 (laporan WO dan temuan PASILA) **disetujui Rafi 11 Des 2026** dan diimplementasikan di Sprint 04, menunggu review (`MOBILE_WO_PASILA_RECONCILIATION_HANDOVER.md`). Endpoint generik lintas modul tidak dibuat. Status awal usulan: Hanya INSPEKSI yang sudah punya endpoint rekonsiliasi (`MOBILE_INSPEKSI_HANDOVER.md` §2.3). Modul lain menunggu keputusan scope dan kontrak.

## Kondisi saat ini

- Semua POST lapangan di bawah ini sudah memakai `client_request_id` yang **unik per tabel** dan mekanisme replay yang sama (`IdempotentSubmission`).
- Tidak ada GET existing yang mengembalikan `client_request_id`.
- Akibatnya, satu-satunya cara rekonsiliasi hari ini adalah **mengirim ulang payload identik**.

| Aksi | Tabel | Multipart/foto | Kirim ulang identik tanpa foto lokal? | Prioritas |
|---|---|---|---|---|
| Laporan WO (APKUK, ROW, HARSUS, P0): `POST /work-orders/{id}/reports` | `work_order_reports` | ya (before/after/evidence) | **tidak** | **Tinggi** |
| Temuan PASILA: `POST /pasila/{id}/findings` | `pasila_findings` | ya | **tidak** | **Tinggi** |
| Laporan nihil PASILA: `POST /pasila/{id}/nil-report` | `pasila_nil_reports` | tidak | ya | Rendah |
| Penutupan sesi PASILA: `POST /pasila/{id}/close` | `pasila_closures` | tidak | ya | Rendah |
| Reschedule: `POST /work-orders/{id}/reschedules` | `work_order_reschedules` | tidak | ya | Rendah |
| Eskalasi/limpahan: `POST /work-orders/{id}/escalations` | `work_escalations` | tidak | ya | Rendah |
| Kendala: `POST /work-orders/{id}/issues` | `work_order_issues` | tidak | ya | Rendah |

P0 tidak punya POST sendiri: pelaksanaannya lewat laporan WO, jadi tercakup oleh baris pertama.

Aksi JSON tanpa foto dapat direkonsiliasi aman dengan mengirim ulang payload yang dibekukan di outbox (replay 2xx). Endpoint baru untuk aksi itu hanya mempermudah UI, bukan kebutuhan integritas.

## Usulan tahap 1 (bila disetujui)

Dua endpoint read-only dengan pola yang sama seperti INSPEKSI:

- `GET /work-orders/{workOrder}/reports/by-client-request-id/{client_request_id}`
  - Cakupan: WO yang terlihat oleh tim di `GET /work-orders/{id}`. Selain itu 404 yang identik.
  - 200: `client_request_id`, `report_id`, `report_type`, `received_at`, jumlah foto per kategori, `work_order.status`.
  - Dokumentasikan bahwa `MENUNGGU_VERIFIKASI` atau `SELESAI` adalah status WO, bukan status kiriman.
- `GET /pasila/{pasilaSession}/findings/by-client-request-id/{client_request_id}`
  - Cakupan: sesi Posko tim (sama dengan `GET /pasila/{id}`).
  - 200: `client_request_id`, `finding_id`, `received_at`, `photo_count`, status tindak lanjut.

Aturan bersama:
- Format ID dan galat 401/403/404/422 sama dengan INSPEKSI.
- Tidak menulis apa pun.
- 404 bukan bukti gagal: pakai bounded retry yang sama.

## Keputusan yang dibutuhkan

1. Setuju tahap 1 hanya untuk laporan WO dan temuan PASILA?
2. Untuk laporan WO, apakah respons 200 boleh menyertakan status WO terkini, atau hanya identitas kiriman?
3. Apakah endpoint generik `GET /submissions/{client_request_id}` lintas modul diinginkan?
   - Tidak disarankan sekarang: setiap modul punya aturan cakupan berbeda, dan kunci hanya unik per tabel.
