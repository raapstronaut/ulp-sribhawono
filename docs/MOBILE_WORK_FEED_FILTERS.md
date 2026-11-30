# Mobile API V1C — Work feed filters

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
