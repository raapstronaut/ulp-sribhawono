# Handover Mobile — Rekonsiliasi Laporan WO dan Temuan PASILA

Untuk: pengembang Flutter (outbox POSKO, ROW, HARSUS).
Status: backend Sprint 04, commit `6a0df3b`. Perubahan ini additive: endpoint lama tidak berubah. Ringkasan lengkap untuk aplikasi: `MOBILE_HANDOVER_SPRINT05.md`.

Aturan umum rekonsiliasi sama dengan INSPEKSI (`MOBILE_INSPEKSI_HANDOVER.md` §2.3). Ringkasannya ada di §3 di bawah.

Base: `{BASE}/api/v1/mobile`. Header `Authorization: Bearer <token>` dan `Accept: application/json`. Endpoint ini tanpa body, tanpa multipart, dan tanpa foto.

Aturan `client_request_id` di URL **sama dengan POST** yang menyimpannya (`required|string|max:64`, spasi tepi dibuang), kecuali batas URL di bawah:
- aplikasi memakai UUID v4 (format yang disarankan);
- URL-encode nilainya; kunci berisi `/` tidak dapat dibawa di path;
- kosong atau lebih dari 64 karakter → 422 `errors.client_request_id`.

**Efek samping baca:** endpoint ini tidak mengubah data bisnis (laporan, temuan, media, status, audit). Middleware tetap memperbarui `last_used_at` token Sanctum dan menghitung kuota `throttle:120,1`; jadi polling rekonsiliasi ikut memakan kuota 120 permintaan/menit.

## 1. Laporan WO (APKUK POSKO, ROW, HARSUS, P0)

`GET /work-orders/{work_order_id}/reports/by-client-request-id/{client_request_id}`

**Cakupan:** sama persis dengan `GET /work-orders/{id}`.
- POSKO: WO POSKO milik Posko tim.
- ROW/HARSUS: WO jenis timnya yang belum ditunjuk, atau ditunjuk ke tim itu.
- Laporan harus milik WO pada URL. Kunci laporan WO lain tidak dapat dipakai.

**Respons 200 (aktual):**
```json
{
  "data": {
    "client_request_id": "3b1f2c4d-5e6f-4a7b-8c9d-0e1f2a3b4c5d",
    "submission_status": "DITERIMA",
    "report_id": "01a2xxxx-...",
    "report_type": "PEMASANGAN_SELESAI",
    "verification_status": "TIDAK_PERLU",
    "received_at": "2026-12-11T03:05:12+00:00",
    "photo_counts": {"before": 2, "after": 2, "total": 4},
    "work_order": {"id": "01a2yyyy-...", "code": "WO-APKUK-20261211-0001", "status": "SELESAI", "status_label": "Selesai"}
  },
  "meta": {"server_time": "2026-12-11T03:06:00+00:00"}
}
```

Catatan field:
- `submission_status = DITERIMA`: laporan sudah ter-commit di server. Ini **status penerimaan laporan**, bukan status WO.
- `verification_status`: status verifikasi laporan oleh Admin: `TIDAK_PERLU`, `MENUNGGU_VERIFIKASI`, `DISETUJUI`, atau `DITOLAK`.
- `work_order.status`: status WO **saat ini**, yang bisa sudah berubah sejak laporan dikirim (mis. `SELESAI`, `MENUNGGU_VERIFIKASI`, `DIBATALKAN`). Pekerjaan dihitung selesai hanya bila `work_order.status == "SELESAI"`.
- `photo_counts.after`: gabungan `photos_after[]` dan `photos_evidence[]`, karena server menyimpan keduanya sebagai AFTER. Bandingkan dengan jumlah `photos_after + photos_evidence` di draf.
- `photo_counts` menghitung **record** foto di database, bukan bukti integritas file fisik (lihat §3).

**Galat:**

| Status | Kapan |
|---|---|
| 401 | Tanpa token / token tidak valid |
| 403 | Akun atau tim nonaktif (`errors.auth`) |
| 404 `"WO tidak ditemukan."` | WO tidak ada, bukan cakupan tim, atau role tanpa WO (INSPEKSI). Ini konvensi yang sudah berlaku di semua endpoint WO. |
| 404 `"Laporan dengan client_request_id ini tidak ditemukan pada WO ini."` | WO terlihat, tetapi kunci belum ada, masih diproses, atau milik WO lain |
| 422 | `client_request_id` kosong atau > 64 karakter |

**Kasus khusus:**
- WO sudah `SELESAI` atau `DIBATALKAN`: lookup tetap bisa, karena WO masih dalam cakupan.
- WO dipindah ke tim lain setelah laporan dikirim: tim lama mendapat 404. Akses histori tidak diperluas. Hubungi Admin; laporan tetap ada di server.
- Limpahan (eskalasi) membuat WO baru untuk tim tujuan. Laporan di WO asal tetap dicari lewat WO asal.

## 2. Temuan PASILA (POSKO)

`GET /pasila/{pasila_session_id}/findings/by-client-request-id/{client_request_id}`

**Cakupan:** sesi Posko tim, sama dengan `GET /pasila/{id}`.
- Hanya akun POSKO. Role lain mendapat 403.
- Temuan harus milik sesi di URL. Kunci milik sesi lain, termasuk sesi lain Posko yang sama, dijawab 404.
- Sesi yang sudah ditutup tetap bisa dicek.

**Respons 200 (aktual):**
```json
{
  "data": {
    "client_request_id": "9a8b7c6d-5e4f-4a3b-8c2d-1e0f9a8b7c6d",
    "submission_status": "DITERIMA",
    "finding_id": "01a2zzzz-...",
    "sequence": 1,
    "finding_code": "POHON_DEKAT_JTM",
    "occurred_at": "2026-12-11T01:45:00+00:00",
    "received_at": "2026-12-11T01:47:30+00:00",
    "photo_count": 2,
    "status": "TERCATAT",
    "status_label": "Tercatat",
    "pasila_session": {"id": "01a2ssss-...", "code": "PSL-20261211-A-PUGUNG", "status": "DITUTUP"},
    "follow_ups": [{"p0_id": "01a2pppp-...", "p0_code": "P0-...", "stage": "AKTIF", "work_order_id": "01a2wwww-..."}]
  },
  "meta": {"server_time": "2026-12-11T02:00:00+00:00"}
}
```

Catatan field:
- `follow_ups` adalah **daftar** P0 dari temuan ini yang juga terlihat lewat `GET /p0`, urut `created_at` lalu `id`; `[]` bila belum ada. Skema tidak membatasi satu P0 per temuan (aturan sekarang hanya membatasi satu P0 yang sedang berjalan), jadi jangan mengasumsikan paling banyak satu elemen.
- P0 yang masih menunggu ACC atau ditolak **tidak** diungkap.
- `stage` memakai nilai yang sama dengan `GET /p0`.

**Galat:**

| Status | Kapan |
|---|---|
| 401 | Tanpa token / token tidak valid |
| 403 | Bukan akun POSKO, atau akun/tim nonaktif |
| 404 `"Sesi PASILA tidak ditemukan untuk Posko tim ini."` | Sesi tidak ada, ID bukan UUID, atau sesi milik Posko lain |
| 404 `"Temuan dengan client_request_id ini tidak ditemukan pada sesi ini."` | Kunci belum ada, masih diproses, milik sesi lain, atau milik Posko lain |
| 422 | `client_request_id` kosong atau > 64 karakter |

## 3. Penanganan kiriman yang hasilnya tidak pasti (WO dan PASILA)

1. Timeout, putus jaringan, atau aplikasi tertutup saat POST → tandai draf **"Belum pasti"**.
2. Bila payload dan semua foto asli masih utuh → kirim ulang POST dengan `client_request_id` dan isi **identik**. Server menjawab 201, termasuk replay (`meta.idempotent_replay=true`).
3. Bila foto atau payload rusak/hilang, atau upload ulang terlalu berat → panggil endpoint rekonsiliasi.
   - **200** → tandai Terkirim dan simpan `report_id`/`finding_id`. Muat ulang `GET /work-orders/{id}` atau `GET /pasila/{id}`.
   - **404** → ulangi dengan jeda bertahap, misalnya 0 s, 5 s, 15 s, 45 s, 2 menit, 5 menit, dengan jitter.
4. **404 berulang dan berakhirnya retry bukan bukti gagal.** Request lama bisa masih diproses dan commit belakangan. Tidak adanya POST yang berjalan di HP juga tidak membuktikan server sudah selesai.
5. Selama hasilnya belum pasti:
   - jangan membuat `client_request_id` baru otomatis;
   - jangan menghapus draf;
   - simpan kunci, waktu simpan, waktu kirim terakhir, dan hasil setiap pengecekan.
6. Payload rusak dan hasil tetap 404 → tandai **"Perlu pemeriksaan Admin"**. Tampilkan kode WO/sesi dan `client_request_id`. Kiriman baru dengan UUID baru hanya atas keputusan sadar petugas, setelah Admin memastikan kiriman lama tidak ada.
7. Jangan mengirim foto pengganti atau isi berbeda dengan kunci lama: server menolak 422.
8. 401 → login ulang dengan akun yang sama. 403 → hubungi Admin. Pada keduanya draf tetap disimpan.

**Penghapusan draf hanya setelah:**
- POST 201 (termasuk replay), atau
- rekonsiliasi 200 untuk kunci draf itu, pada akun yang sedang login.

Draf tidak dihapus setelah 404, 401, 403, 422, 5xx, timeout, retry habis, atau logout.

**Foto:** angka foto pada respons adalah jumlah record foto di database server (SHA-256 tercatat saat diterima). Bila 200, draf boleh dibersihkan walau foto lokal hilang. Angka itu bukan jaminan file fisik di storage masih utuh: itu urusan pemeriksaan storage oleh Admin.

**Akun vs tim:** lookup memakai cakupan tim/Posko. Draf di HP dipisah per akun, jadi rekonsiliasikan hanya draf milik akun yang sedang login.

## 4. Contoh (pseudo-Dart, tanpa data nyata)

```dart
final path = switch (d.kind) {
  Kind.woReport => '/work-orders/${d.workOrderId}/reports/by-client-request-id/${Uri.encodeComponent(d.key)}',
  Kind.pasilaFinding => '/pasila/${d.sessionId}/findings/by-client-request-id/${Uri.encodeComponent(d.key)}',
};
for (final s in const [0, 5, 15, 45, 120, 300]) {
  await Future.delayed(Duration(seconds: s));
  final r = await api.get(path);
  if (r.statusCode == 200) return drafts.markSent(d, r.data['data']);   // hapus draf boleh
  if (r.statusCode == 401) return SyncResult.needLogin;
  if (r.statusCode == 403 || r.statusCode == 422) return SyncResult.needAction;
  // 404/429/5xx/timeout: coba lagi, kunci TIDAK diganti
}
return d.payloadIntact ? SyncResult.retryPostSameKeySamePayload : SyncResult.needAdminCheck;  // draf tetap
```
