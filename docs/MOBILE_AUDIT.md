# Audit Source Code Mobile (M02)

**Tanggal:** 29 November 2026 · **Branch:** `Radit-jobs` · **Cakupan:** `mobile/lib`, `mobile/test`, konfigurasi Android

> **Catatan:** setelah audit ini, file dipindah ke struktur `app/ core/ shared/ features/` (lihat `MOBILE_ARCHITECTURE.md`). Path di bawah adalah lokasi lama. File jembatan di lokasi lama masih ada sementara.

**Kondisi saat audit:** `flutter analyze` bersih · `flutter test` 34/34 lulus · Flutter 3.47.8 / Dart 3.13.7.
Diuji di HP Android lewat `adb reverse` ke Laravel lokal dengan Neon (akun uji `POSKO_UJI`).

---

## 1. Ringkasan

- **Peran yang didukung:** aplikasi baru mendukung **POSKO**, dan **baru sebatas membaca data**.
- **Yang sudah memakai API nyata:**
  - Login, data awal (`bootstrap`), dan logout.
  - Daftar WO dan detail WO.
- **Belum ada sama sekali:**
  - Semua aksi tulis: mulai kerja, laporan, reschedule, limpahan, kendala.
  - PASILA dan P0.
  - Antrean offline dan sinkronisasi.
  - GPS dan kamera.
  - Penyimpanan sesi.
  - Peran HARSUS, INSPEKSI, dan ROW.
- **Data mock:** tidak ada lagi di `lib/`. Data contoh hanya ada di `test/support/`.
- **Dua jalur tampilan WO** masih hidup berdampingan:
  - Layar desain: Beranda, Daftar WO, Detail WO.
  - Layar pilot `WorkOrderLiveScreen`, yang isinya sekarang tumpang tindih dengan layar desain.

## 2. Peta file

### Layar (`lib/screens`)
| File | Baris | Status | Isi |
|---|---|---|---|
| `login_screen.dart` | 331 | API nyata | Artboard "1 · Login Tim". Validasi form, galat dari server, lalu membuka Beranda. |
| `beranda_screen.dart` | 641 | API nyata, sebagian stub | Artboard "2 · Beranda Shift". Tim dan shift dari `bootstrap`, progres dan tugas berikutnya dari `work-feed`, pull-to-refresh. Tombol Notifikasi, Sinkron, dan PASILA & P0 masih stub. |
| `daftar_wo_screen.dart` | 378 | API nyata, sebagian stub | Artboard "3 · Daftar WO". WO aktif (urut batas waktu) dan riwayat, dengan filter Semua/Aktif/Selesai. Tombol "Ajukan reschedule sisa WO" masih stub. |
| `detail_wo_screen.dart` | 647 | API nyata, sebagian stub | Artboard "4 · Detail WO". Ringkasan, lokasi (Google Maps dan salin koordinat), riwayat dari `GET /work-orders/{id}`. Ketiga tombol aksi masih stub. |
| `posko_session_screen.dart` | 145 | API nyata | Layar pilot buatan tim, dipakai sebagai tab **Akun**: identitas, roster kru, logout. **Belum mengikuti desain** (gaya Material standar). |
| `work_order_live_screen.dart` | 483 | API nyata | Layar pilot "WO dari Laravel" plus detailnya. **Duplikat** fungsi Daftar/Detail WO. Satu-satunya yang punya paginasi "muat halaman berikutnya". |

### Model (`lib/models`)
| File | Isi |
|---|---|
| `work_order.dart` | `WorkOrderItem` (model tampilan WO), `WoHistoryEntry`, `buildHistory()` (riwayat dari detail API). |
| `beranda_data.dart` | `CurrentShift` (dari `bootstrap.current_shift`), `BerandaData.fromWorkOrders()` (hitung progres shift), `NextTask`. |
| `wib_format.dart` | Waktu API diubah ke jam WIB, plus format tanggal Indonesia tanpa paket `intl`. |

### Service (`lib/services`)
| File | Isi |
|---|---|
| `posko_auth.dart` | `PoskoAuth` (interface), `HttpPoskoAuth`: login, lalu `/me` dan `/bootstrap`, lalu `PoskoSession`. Token hanya di memori. Hanya role POSKO yang diterima. |
| `work_order_read_api.dart` | `WorkOrderReadApi` (GET `work-feed`, GET `work-orders/{id}`), `LiveWorkOrder`, `LiveWorkOrderDetail`. **Hanya GET.** |
| `work_order_source.dart` | `WorkOrderSource` (interface untuk layar) dan `ApiWorkOrderSource`. Tes memakai sumber palsu. |
| `api_config.dart` | `apiTimeout` 30 detik untuk semua permintaan. |

### Widget dan tema (`lib/widgets`, `lib/theme`)
| File | Isi | Bisa dipakai ulang |
|---|---|---|
| `app_theme.dart`, `app_colors.dart`, `app_text.dart` | Token desain (warna, tipografi, ukuran) sesuai board "Panduan Gaya". | Ya, untuk semua layar dan semua peran. |
| `app_bottom_nav.dart` | Navigasi bawah 4 tab (Beranda, Pekerjaan, Sinkron, Akun) dengan badge sinkron. | Ya |
| `subpage_app_bar.dart` | App bar putih untuk layar turunan (judul dan keterangan). | Ya |
| `wo_status_chip.dart` | `WoStatus` (8 status backend plus Terlambat) beserta warnanya, dan `WoStatusChip`. | Ya |
| `load_state.dart` | `LoadingCard`, `ErrorCard` (dengan tombol Coba lagi). | Ya |
| `not_ready.dart` | `showNotReady()`, snackbar "… belum tersedia". | Sementara. Dihapus kalau semua stub sudah dibuat. |

### Tes (`mobile/test`): 34 tes
| File | Jumlah | Cakupan |
|---|---|---|
| `widget_test.dart` | 4 | App terbuka di Login, validasi isian kosong, login berhasil membuka Beranda, tombol mata kata sandi |
| `posko_login_test.dart` | 2 | Login palsu lalu Beranda lalu tab Akun; kredensial salah |
| `posko_http_auth_test.dart` | 1 | HTTP 401 menjadi pesan "Username atau kata sandi salah." |
| `work_order_read_api_test.dart` | 2 | Pemetaan `work-feed` dan token kedaluwarsa |
| `beranda_screen_test.dart` | 7 | Progres, kosong, galat, buka detail, tab Akun, stub notifikasi, HP kecil |
| `daftar_wo_screen_test.dart` | 7 | Jumlah per filter, filter, kosong, galat, buka detail, navigasi tab, HP kecil |
| `detail_wo_screen_test.dart` | 11 | Data dan riwayat, galat riwayat, Terlambat tanpa koordinat, Google Maps (3 kasus), salin koordinat, aksi WO aktif/selesai, HP kecil, pemetaan JSON detail |
| `support/` | – | `FakePoskoAuth`, `fakeSession()`, `FakeWorkOrderSource`, data contoh |

## 3. Alur login sampai Detail WO

```
LoginScreen
  └─ HttpPoskoAuth.login()  POST auth/login → GET me → GET bootstrap  (token dicabut bila salah satu gagal)
      └─ BerandaScreen(session)          GET work-feed?scope=active + scope=history
          ├─ "Lanjutkan pekerjaan" ─→ DetailWoScreen   GET work-orders/{id}
          ├─ tab Pekerjaan / WO APKUK ─→ DaftarWoScreen ─→ DetailWoScreen
          └─ tab Akun ─→ PoskoSessionScreen ─→ Logout (POST auth/logout) → LoginScreen
                          └─ "Lihat WO asli dari Laravel" ─→ WorkOrderLiveScreen (pilot, duplikat)
```

Catatan alur:
- **Alamat API** diatur saat build: `--dart-define=ULP_API_BASE_URL=…/api/v1/mobile`. Build rilis wajib HTTPS, sedangkan HTTP hanya diizinkan di debug (`usesCleartextTraffic` di manifest debug).
- **Shift berjalan** dibaca sekali saat login. Kalau shift berganti, perlu login ulang.
- **Setelah kembali dari Daftar atau Detail**, Beranda memuat ulang datanya.

## 4. Fitur: sudah jalan vs belum

| Fitur | Status | Endpoint API | Catatan |
|---|---|---|---|
| Login, logout, identitas tim, roster kru | ✅ Jalan | `auth/login`, `me`, `bootstrap`, `auth/logout` | |
| Beranda (shift, progres, tugas berikutnya) | ✅ Jalan | `work-feed` | |
| Daftar WO dan filter | ✅ Jalan | `work-feed` | Hanya halaman pertama (50 WO) |
| Detail WO, riwayat, Google Maps | ✅ Jalan | `work-orders/{id}` | |
| Mulai kerja | ❌ Belum | `POST work-orders/{id}/start` | Tidak ada tombolnya di desain |
| Laporan Selesai (foto, GPS, petugas, jumlah terpasang) | ❌ Stub | `POST work-orders/{id}/reports` | Butuh kamera, GPS, multipart, `client_request_id` |
| Laporan "APKUK sudah lengkap" | ❌ Stub | `POST …/reports` (`TEMUAN_SUDAH_LENGKAP`) | |
| Reschedule (per WO dan sisa WO) | ❌ Stub | `POST work-orders/{id}/reschedules` | Alasan dari `bootstrap.reference_codes.RESCHEDULE_REASON` |
| Kendala, limpahan | ❌ Belum | `POST …/issues`, `POST …/escalations` | Tidak ada di desain POSKO |
| PASILA dan P0 | ❌ Stub | `pasila*`, `p0` | Belum didesain |
| Antrean offline dan halaman Sinkron | ❌ Stub | – | Status di desain: Tersimpan, Menunggu, Terkirim, Perlu Kirim Ulang (lihat `docs/OFFLINE_SYNC_SPEC.md`) |
| Notifikasi | ❌ Stub | – | Belum ada endpoint |
| Sesi tersimpan (tidak perlu login ulang) | ❌ Belum | – | Token hanya di memori |
| HARSUS, INSPEKSI, ROW | ❌ Belum | sebagian ada (`inspections`) | Login menolak selain POSKO. Desainnya masih draf. |

## 5. Kode yang belum berfungsi atau perlu perhatian

1. **Tombol stub (`showNotReady`):**
   - `beranda_screen.dart`: Notifikasi, banner Sinkron, PASILA & P0, tab Sinkron.
   - `daftar_wo_screen.dart`: "Ajukan reschedule sisa WO", tab Sinkron dan Akun.
   - `detail_wo_screen.dart`: Laporkan selesai, Reschedule, Sudah lengkap.
2. **Tab Akun dan tab Sinkron tidak konsisten antar layar.** Di Daftar WO, tab Akun masih stub, padahal di Beranda tab itu membuka halaman Akun.
3. **Status tak dikenal dianggap "Ditugaskan".** `WoStatus.fromApi()` memetakan nilai yang tidak dikenal ke `ditugaskan` tanpa peringatan. Tes `work_order_read_api_test.dart` bahkan memakai status `ASSIGNED`, yang tidak ada di backend.
4. **`http.Client` tidak pernah ditutup.** `ApiWorkOrderSource` membuat `WorkOrderReadApi` sendiri dan tidak menutupnya.
5. **Sesi kedaluwarsa (401) hanya tampil sebagai pesan.** Pengguna tidak diarahkan kembali ke Login.
6. **Progres Beranda bisa kurang hitung.** Data riwayat hanya halaman pertama, jadi kalau WO tutup per Posko lebih dari 50, hitungannya tidak lengkap.
7. **Tampilan berbeda dari desain** karena data API belum ada:
   - "Naik dari" diganti "Tanggal kerja".
   - Jumlah "terpasang/kurang" hanya muncul kalau sudah ada laporan.
   - Kolom urutan rute dibuat dari urutan batas waktu, bukan kolom urutan di database.
8. **Identitas Android masih bawaan template:** `applicationId com.example.mobile`, label `mobile`, ikon Flutter bawaan, rilis ditandatangani dengan kunci debug.
9. **Teks yang di-hardcode:**
   - Versi "1.0.0" di Login.
   - Salah ketik `device_name: 'ULP-Sribawono-Flutter-Pilot'` (seharusnya Sribhawono).
   - Pesan galat yang menyebut "CORS/Edge" (sisa uji di browser).

## 6. Technical debt

| # | Utang | Dampak | Usulan |
|---|---|---|---|
| T1 | Dua jalur layar WO (`work_order_live_screen.dart` vs layar desain) | Kode ganda, membingungkan | Hapus layar pilot setelah paginasi dipindah ke Daftar WO |
| T2 | `posko_session_screen.dart` tidak mengikuti desain | Tampilan tidak seragam | Desain layar Akun, lalu tulis ulang dengan komponen tema |
| T3 | Data diteruskan lewat konstruktor (`session`, `auth`, `source`) | Makin repot saat fitur bertambah (outbox, PASILA, peran lain) | Sebelum fitur tulis, tentukan satu cara berbagi data (mis. `InheritedWidget` sederhana atau paket seperti Riverpod/Provider) |
| T4 | Belum ada lapisan HTTP bersama | `HttpPoskoAuth` dan `WorkOrderReadApi` punya logika URL, header, timeout, dan galat masing-masing | Buat satu `ApiClient` (GET/POST/multipart, token, pemetaan 401/403/404/409/422) sebelum endpoint tulis |
| T5 | Kartu dan field info diduplikasi (`_Card`, `_InfoField`, `_LargeChip` privat di tiap layar) | Gaya bisa berbeda-beda | Pindahkan ke `lib/widgets/` |
| T6 | Token tidak disimpan, dan tidak ada data lokal | Tidak bisa offline, login ulang setiap aplikasi dibuka | `flutter_secure_storage` untuk token, database lokal (mis. `sqflite`/`drift`) untuk outbox |
| T7 | Format waktu ganda | Pilot memakai `toLocal()` (zona HP), layar desain memakai WIB tetap | Pakai `wib_format.dart` di semua tempat |
| T8 | Tes belum mencakup login HTTP sukses, `ApiWorkOrderSource`, dan `BerandaData` untuk shift C (lewat tengah malam) | Bug di jalur ini tidak terdeteksi | Tambah tes unit |

## 7. Daftar file yang perlu dikembangkan

| Prioritas | File | Pekerjaan |
|---|---|---|
| 1 | `lib/services/api_client.dart` (baru) | Lapisan HTTP bersama (T4), termasuk POST JSON dan multipart |
| 1 | `lib/screens/laporan_selesai_screen.dart` (baru) | Form Laporan Selesai sesuai desain: foto sebelum/sesudah, GPS, petugas dari `bootstrap.personnel`, jumlah terpasang |
| 1 | `pubspec.yaml`, `AndroidManifest.xml` | Paket kamera/galeri, lokasi, izin Android (kamera, lokasi) |
| 2 | `lib/screens/reschedule_screen.dart` (baru) | Form reschedule (alasan, catatan, tanggal dan shift usulan) |
| 2 | `lib/screens/detail_wo_screen.dart`, `daftar_wo_screen.dart` | Sambungkan tombol aksi ke form baru, tambah paginasi |
| 2 | `lib/services/session_store.dart` (baru) | Simpan token, auto-login, arahkan ke Login saat 401 |
| 3 | `lib/services/outbox/` (baru), `lib/screens/sinkron_screen.dart` (baru) | Antrean offline dan halaman Sinkron |
| 3 | `lib/screens/pasila_screen.dart`, `p0_screen.dart` (baru) | Setelah desain PASILA & P0 dibuat |
| 3 | `lib/screens/akun_screen.dart` (pengganti `posko_session_screen.dart`) | Setelah desain Akun dibuat |
| 4 | `lib/screens/work_order_live_screen.dart` | Hapus (T1) |
| 4 | `android/app/build.gradle.kts`, manifest, ikon | `applicationId`, nama aplikasi, ikon, signing rilis |
