# Mobile Final Integration — WP-09A (Flutter menyelesaikan B1–B5 dan gap tersisa)

Tanggal: 16 Desember 2026. Penulis: Flutter (Radit). Target bersama: **WORKFLOW COMPLETE & UAT READY pada 20 Desember 2026**.

Dokumen ini menyambung `MOBILE_FINAL_INTEGRATION_WP09.md` dan menjawab kontrak `MOBILE_API_CONTRACT_ALIGNMENT_WP09A.md` §6. Sama seperti dokumen sebelumnya, tiga hal dipisah dan tidak boleh dicampur:

| Tingkat bukti | Status per 16 Des 2026 |
|---|---|
| Mock / server tiruan di mesin pengembang | **Dilakukan** (583 tes lulus) |
| HP Android fisik | **Belum.** Tidak ada perangkat terhubung (`flutter devices`: Windows, Chrome, Edge) |
| Live dengan backend Rafi | **Belum.** Alamat server belum disepakati; tidak ada transaksi dibuat |

## 1. Git checkpoint

| Item | Sebelum | Sesudah |
|---|---|---|
| Repository | `raapstronaut/ulp-sribhawono`, branch `main` | sama |
| HEAD | `3cdc6df` (Flutter WP-09), working tree bersih | `4b441b9` (source Flutter WP-09A) + komit dokumen |
| Backend | `3cdc6df` belum memuat WP-09A | `097061d` (fast-forward dari `origin/main`, tanpa konflik, tanpa merge commit) |
| Perubahan backend oleh Flutter | — | **Tidak ada.** Hanya `mobile/` dan `docs/MOBILE_FINAL_INTEGRATION_WP09*.md` yang diubah |
| Push | — | **Belum.** Menunggu review Radit |

Komit dibuat dengan path eksplisit (`git add mobile/lib mobile/test/features/wp09a`), tanpa `git add .`, tanpa reset/stash/clean/force push.

## 2. Status B1–B5

| # | Kontrak | Implementasi Flutter | Berkas utama | Tes |
|---|---|---|---|---|
| B1 | `escalation_kind`, `child_work_order(_id)`, `parent_work_order`, `accessible` | Kartu "Pengajuan" menampilkan jenis (UTAMA/INDEPENDEN) dan baris "WO tindak lanjut". WO anak menampilkan kartu "Limpahan dari …". `null` = "Belum diklasifikasi (legacy)", tidak ditebak. Tombol buka **hanya** bila `accessible == true` (nilai bukan boolean `true` dianggap tertutup); WO tim lain hanya teks dan tanpa foto. Status `SELESAI_DITERUSKAN` diberi catatan "bukan penyelesaian fisik" | `models/wo_relations.dart`, `detail_wo_screen.dart`, `wo_request.dart` | `contract_parsing_test`, `screens_test` (3 skenario) |
| B2 | `target.type`, `id_pohon`, `tree_origin`, `report_requires_id_pohon` | `false` + `POHON`: ID dikunci read-only dari server dan **tidak dikirim** (server mengisi). `true`: wajib diisi sebelum dibekukan ke outbox (error lokal). `null`/server lama: perilaku lama (opsional, server memutuskan 422). ID tidak pernah diambil dari label. `target_revision` dan `work_cycle` tetap dibekukan | `work_order_read_api.dart`, `work_order.dart`, `vegetation_report.dart`, `work_report_screen.dart` | `contract_parsing_test`, `row_identity_form_test` (revisi 3/siklus 2 terbukti di payload outbox) |
| B3 | Status histori + `GET /inspections/{id}` | Layar baru **Histori inspeksi**: status penerimaan ("Diterima server"), badge validasi (Perlu koreksi paling menonjol), hitungan per status, tindak lanjut — tiga hal ditampilkan terpisah. Detail per temuan: status, **catatan TL**, foto (jumlah), ada/tidak WO tindak lanjut. `SELESAI_DIVALIDASI` diberi penjelasan "tidak berarti semua disetujui". Server lama tanpa field: "Status validasi belum tersedia", tidak dikarang. Rekonsiliasi INSPEKSI tidak diubah | `inspection_history_screen.dart`, `inspection_models.dart`, `inspection_api.dart` | `contract_parsing_test`, `screens_test` (daftar, detail, server lama, kosong, 320 px) |
| B4 | `data.features` | `FieldSession.features` membaca lima kemampuan; `flag_enabled` boleh `null`. Tombol/pilihan dinonaktifkan dengan **alasan** (role / skema / flag): Lapor gangguan, pemulihan, koreksi, Buat P0 dari WO/PASILA, jadikan temuan, pilihan jenis limpahan, observasi vegetasi INSPEKSI. Histori tetap terbaca; draf dan outbox tidak disentuh. Tanpa blok `features` (server lama) semua fitur boleh dicoba. Bootstrap diperbarui saat berpindah tab (dibatasi 1 menit) selain saat aplikasi aktif dan tiap 15 menit. 403/409/422/503 tetap ditangani seperti sebelumnya | `core/features/feature_capabilities.dart`, `feature_notice.dart`, `role_shell.dart` | `contract_parsing_test`, `screens_test` |
| B5 | `submission_status`, `reconciled_client_request_id`, `matched_event_type` | Rekonsiliasi gangguan memverifikasi: `submission_status == DITERIMA`, kunci terekonsiliasi = kunci kiriman, jenis peristiwa sesuai kiriman (`CREATED` / `RECOVERY_UPDATED` / `CORRECTED`), identitas laporan, dan untuk CREATE kunci laporan asal. Server lama (hanya `matched_event`) tetap diterima. `DITERIMA` tidak ditampilkan sebagai disetujui; 404 tetap "belum pasti" | `submission_reconciliation.dart` | `reconciliation_and_vegetation_test` (11 skenario) |

## 3. Gap tambahan (§E perintah)

| # | Gap | Status | Catatan |
|---|---|---|---|
| 1 | Vegetasi per temuan INSPEKSI | **Selesai (mock)** | Saklar per temuan; ID POHON, kondisi, jarak, satuan M/CM wajib bila dicatat. Field `findings[N][vegetation_*]`, tanpa `vegetation_contract`. Tersimpan di draf. Bila server menyatakan fitur belum tersedia, draf yang memuat vegetasi **tidak dikirim diam-diam dan tidak dibuang** (pesan jelas). Tes `inspection_vegetation_form_test` |
| 2 | Akses histori vegetasi dari INSPEKSI | **Selesai** | Tombol di Histori inspeksi dan "Lihat riwayat pohon ini" di tiap temuan |
| 3 | Foto bukti dari server | **Sebagian** | Diambil dengan Bearer lewat `ApiClient.getBytes` ke endpoint sah, dibangun dari ID (URL di respons **tidak** dipakai); 404/non-gambar tidak menjatuhkan layar. **WO**: foto laporan di riwayat. **Gangguan**: `media[]`. **P0**: foto temuan sumber dari `GET /p0/{id}` → `finding.photos`. Lihat §10 untuk foto yang tidak ada endpoint bacanya |
| 4 | Cache offline daftar gangguan | **Selesai (mock)** | Disimpan per akun (`sync_meta`), dibaca hanya bila ID tim sama; waktu unduh WIB ditampilkan. Tanpa migrasi skema. Tim lain dan akun lain tidak melihatnya (tes) |
| 5 | Status validasi + catatan koreksi INSPEKSI | **Selesai** | Lihat B3. Pengiriman koreksi oleh petugas: **tidak ada API** (§10) |
| 6 | Relasi induk-anak | **Selesai** | Lihat B1 |
| 7 | Audit navigasi/loading/empty/error/form 4 role | **Dilakukan sebagian, di mock** | Menu per role dicek (`role_navigation_test` lulus). Ditemukan dan **diperbaiki** luapan layout pada tiga dropdown form INSPEKSI (`isExpanded`), terdeteksi tes. Layar baru diuji 320 px. Belum diuji di HP fisik |

## 4. Matriks workflow empat role

Kolom "Mock" = diuji dengan server tiruan. "Fisik" dan "Live" = **belum** untuk semua baris.

| Role | Workflow | Mock | Catatan |
|---|---|---|---|
| POSKO | APKUK (terima, mulai, foto, laporan) | Ya | tes WP-09 |
| POSKO | Reschedule langsung efektif | Ya | |
| POSKO | PASILA dan readiness | Ya | |
| POSKO | P0 dari WO / PASILA | Ya | dinonaktifkan dengan alasan bila `field_p0` tidak tersedia |
| POSKO | P0 → temuan | Ya | |
| POSKO | Limpahan UTAMA/INDEPENDEN + relasi | Ya | relasi baru WP-09A; pilihan jenis dinonaktifkan bila `escalation_kind` tidak tersedia |
| POSKO | Gangguan: buat, pulih, koreksi, rekonsiliasi, cache offline | Ya | |
| INSPEKSI | Kunjungan, beberapa temuan, foto, koordinat, draf offline | Ya | |
| INSPEKSI | Observasi vegetasi per temuan | Ya | baru |
| INSPEKSI | Pengiriman dan rekonsiliasi | Ya | rekonsiliasi tidak diubah |
| INSPEKSI | Histori + status validasi + catatan TL | Ya | baru; **koreksi oleh petugas tidak didukung API** |
| ROW | WO vegetasi SPS / internal / lokasi | Ya | identitas target dari server |
| ROW | RABAS/PANGKAS/TEBANG, bukti sebelum-sesudah, kondisi, jarak M/CM | Ya | |
| ROW | Histori observasi | Ya | dari detail WO dan dari INSPEKSI |
| HARSUS | WO manual, limpahan (induk/anak), aset internal/keypoint, pelaksanaan, laporan | Ya | target dibaca generik; relasi baru |
| Bersama | `target_revision`, `work_cycle`, riwayat koreksi laporan, buka kembali | Ya | 409 WP-04 ditahan tanpa kunci baru |
| Bersama | Isolasi role / akun / tim | Ya | menu per role; cache gangguan per akun+tim |
| Bersama | Keandalan offline | Ya | |

## 5. Keandalan (Reliability V1/V2) yang dipertahankan

Tidak ada perubahan pada mesin outbox, kunci `client_request_id`, penyimpanan foto/draf, atau penanganan 401/403/409/413/422/429/503. Perubahan menyentuh mesin hanya di `submission_reconciliation.dart` (verifikasi lebih ketat; tidak pernah mengganti kunci). Draf dan foto yang belum terselesaikan tidak dihapus oleh fitur apa pun di dokumen ini; kegagalan memuat foto server atau cache tidak berpengaruh pada outbox.

## 6. Hasil pengujian (mock)

| Pemeriksaan | Hasil |
|---|---|
| `dart format` (berkas yang diubah) | 0 perubahan tambahan |
| `flutter analyze` | **No issues found** |
| `flutter test` (penuh) | **583 lulus, 0 gagal** (sebelumnya 532; +51 tes baru di `test/features/wp09a/`) |
| `flutter doctor` | Flutter 3.47.8, Android toolchain OK. Peringatan: dua `adb.exe` (SDK dan scrcpy); Visual Studio Build Tools tidak lengkap (hanya untuk target Windows desktop, tidak memengaruhi APK) |
| `flutter devices` | Windows, Chrome, Edge. **Tidak ada HP Android** |

Catatan: pada run penuh pertama, satu tes (`wo_execution_flow_test` "offline penuh") gagal sekali dan lulus saat dijalankan sendiri serta pada run penuh berikutnya. Pola ini sama dengan tes yang pernah dicatat *flaky* di dokumen WP-09 (bergantung waktu nyata SQLite); tidak terkait perubahan WP-09A, tetapi belum diperbaiki.

## 7. Build APK

| Item | Nilai |
|---|---|
| Perintah | `flutter build apk --debug` (tanpa `ULP_API_BASE_URL`) |
| Source | working tree = komit `4b441b9` (tidak ada perubahan source setelah build; build tidak diganggu edit) |
| Berkas | `mobile/build/app/outputs/flutter-apk/app-debug.apk` |
| Ukuran | 172.544.402 byte |
| Waktu | 16 Des 2026 15:53 |
| SHA-256 | `737c310301730f64107e023495f44d0a3c21e704bb15159dc0d640b45068b4cd` |
| Status | **Build verification saja.** Alamat server belum disepakati, jadi ini **bukan** APK live integration final. Tanpa `ULP_API_BASE_URL` aplikasi menampilkan "Alamat API belum diatur" |

Penyimpanan: disk C: nyaris penuh (2,4 GB bebas di awal). Yang dibersihkan hanya cache yang bisa dibuat ulang: cache npm dan pip (±0,4 GB; sisa bebas 2,9 GB). `mobile/build` sudah dibersihkan pada sesi sebelumnya dan dibuat ulang oleh build ini. **Tidak** dihapus: source, kredensial, foto, draf, SQLite outbox, cache Gradle (3,8 GB; dibutuhkan build dan jaringan IPv6 bermasalah untuk mengunduh ulang), `Downloads` pengguna (2 GB, milik pengguna).

## 8. Pengujian Android fisik dan live

| Pengujian | Status |
|---|---|
| Instalasi APK di HP | **Belum** (tidak ada perangkat) |
| Kamera, GPS, siklus hidup draf, mode pesawat, stabilitas | **Belum** |
| Tampilan foto server pada jaringan sebenarnya | **Belum** |
| Live Tahap 1 (health, login 4 role, bootstrap, feed, detail, histori) | **Belum**; menunggu alamat server |
| Live Tahap 2 (transaksi bertanda UJI INTEGRASI) | **Belum**; hanya setelah izin Rafi |

Tidak ada transaksi live dibuat, tidak ada akses ke Neon/produksi, dan tidak ada flag yang diaktifkan atau diminta.

## 9. Perubahan perilaku yang perlu diketahui

1. Kontrak `GET /bootstrap` kini dibaca; selama tiga flag masih OFF, tombol P0, Lapor gangguan, dan pilihan jenis limpahan **tampil nonaktif dengan alasan** (sebelumnya terbuka dan ditahan di outbox oleh 403). Ini sesuai instruksi B4. Bila bootstrap offline sudah lama, nilai terakhir dipakai sampai bootstrap berhasil diperbarui.
2. Laporan ROW untuk target pohon dari server tidak lagi mengirim `vegetation_id_pohon` (server mengisi). Untuk target lokasi, ID POHON wajib.
3. Layar Histori inspeksi diganti layar baru. Cabang riwayat lama di `InspectionScreen(history: true)` masih ada di kode tetapi tidak dipakai menu mana pun.

## 10. Temuan untuk backend (tidak mengubah backend)

Dibaca dari source `097061d`; belum diuji live. Tidak ada yang memblokir UAT.

| # | Temuan | Dampak |
|---|---|---|
| T1 | Tidak ada endpoint bagi petugas INSPEKSI untuk mengirim koreksi atas temuan berstatus `PERLU_KOREKSI` (rute `/inspections` hanya `GET`, `POST`, `GET by-client-request-id`, `GET {id}`) | Aplikasi menampilkan catatan TL dan menjelaskan bahwa koreksi belum dapat dikirim. **Gap, bukan endpoint fiktif.** Perlu keputusan: koreksi lewat kunjungan baru atau endpoint koreksi |
| T2 | Tidak ada endpoint media temuan INSPEKSI; respons hanya `photo_count` | Foto temuan INSPEKSI tidak dapat ditampilkan di histori |
| T3 | Foto temuan lapangan P0 ("jadikan temuan") hanya muncul sebagai `photo_counts` pada respons buat/rekonsiliasi; `GET /p0/{id}` memakai `field_finding` tanpa daftar foto, dan `GET /p0/{id}/media/{media}` melayani foto temuan **sumber** (PASILA/INSPEKSI) | Foto temuan lapangan P0 tidak dapat ditampilkan; foto temuan sumber dapat. Mohon Rafi konfirmasi |
| T4 | Daftar jenis limpahan masih konstanta klien | Tidak dibutuhkan UAT |

## 11. Checklist joint integration testing (Rafi + Radit)

Prasyarat: jaringan privat disepakati (Wi-Fi sama atau tunnel privat); API dan PostgreSQL **tidak** dibuka publik; server dijalankan dengan `backend/scripts/serve-lan.ps1`.

**Tahap 1 — hanya baca**
- [ ] `GET {BASE}/up` dari browser HP → 200.
- [ ] Login POSKO, HARSUS, INSPEKSI, ROW; menu sesuai role; tidak ada menu AI.
- [ ] Bootstrap: `features` terbaca; tiga flag OFF menampilkan alasan "belum diaktifkan" (bukan error).
- [ ] POSKO: Beranda, daftar WO, detail WO (jenis limpahan, WO anak/induk bila ada, foto laporan), PASILA, P0, tab Gangguan (daftar; matikan jaringan → daftar tersimpan + waktu unduh).
- [ ] ROW/HARSUS: pekerjaan, histori, identitas target (ID POHON terkunci / label sumber).
- [ ] INSPEKSI: Histori inspeksi (badge, detail, catatan TL) dan riwayat vegetasi.
- [ ] Catat setiap beda antara layar dan data server tanpa mengubah data.

**Tahap 2 — hanya setelah izin Rafi; semua transaksi bertanda `UJI INTEGRASI` dan dicatat ID-nya**
- [ ] APKUK end-to-end dan verifikasi TL lintas role; reschedule efektif.
- [ ] Aktivasi `P0_FIELD_WORKFLOW_ENABLED` di lingkungan uji: P0 dari WO dan PASILA, P0 → temuan, limpahan UTAMA lalu INDEPENDEN; cek relasi induk-anak di kedua sisi dan bahwa WO tim lain tidak terbuka (404).
- [ ] Aktivasi `INCIDENT_REPORTING_ENABLED`: gangguan → pemulihan → minta koreksi TL → koreksi; cek `matched_event_type` per rekonsiliasi.
- [ ] ROW: target pohon (ID terkunci, tanpa kirim) dan target lokasi (ID wajib); jarak M dan CM; riwayat observasi.
- [ ] INSPEKSI: beberapa temuan dengan vegetasi; TL meminta koreksi → catatan tampil.
- [ ] WP-04: ganti target setelah HP mengunduh → laporan offline lama → 409; buka kembali → 409 siklus.
- [ ] Timeout/mode pesawat saat kirim → rekonsiliasi, **tidak ada duplikat** (cek Admin Rekonsiliasi Kiriman).
- [ ] Foto besar → 413 tanpa kunci baru.
- [ ] Foto server (WO, gangguan, P0 sumber) tampil dengan Bearer; foto WO tim lain 404.

## 12. Build dengan alamat server yang disepakati

```powershell
cd mobile
flutter pub get
flutter analyze
flutter test
flutter build apk --debug --dart-define=ULP_API_BASE_URL=http://<alamat-server-disepakati>:8000/api/v1/mobile
Get-FileHash build\app\outputs\flutter-apk\app-debug.apk -Algorithm SHA256
# Instal ke HP (USB debugging aktif):
flutter install -d <id-perangkat>
```

- Alamat tidak di-hardcode; hanya lewat `--dart-define=ULP_API_BASE_URL`. Build rilis mewajibkan HTTPS.
- Jangan mengedit source selama build; catat SHA-256 dan komit sumbernya.
- Peringatan Gradle 8.14.3 / AGP 8.13.1 "akan segera tidak didukung" bukan kegagalan.
