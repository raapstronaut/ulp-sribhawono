# Arsitektur Aplikasi Mobile (Flutter)

**Tanggal:** 29 November 2026 · **Berlaku mulai:** refactor Tahap 1 di branch `Radit-jobs`
**Dasar:**
- `MOBILE_AUDIT.md` (M02)
- `MOBILE_UIUX_API_AUDIT.md` (M03)
- `MOBILE_API_GUIDE.md`
- `OFFLINE_SYNC_SPEC.md`

Satu aplikasi Android untuk empat tim lapangan PLN (POSKO, HARSUS, INSPEKSI, ROW). Dokumen ini menjelaskan struktur folder, aturan antar-lapisan, pilihan state management, dan rencana refactor bertahap.

---

## 1. Struktur folder

```
lib/
├── main.dart                     # titik masuk: runApp(UlpSribhawonoApp())
├── app/                          # perakitan aplikasi
│   ├── app.dart                  # MaterialApp + tema + AppScope
│   └── app_scope.dart            # AppServices (dependensi) + AppScope (penyedia)
├── core/                         # infrastruktur, tidak tahu apa-apa soal fitur
│   ├── api/
│   │   ├── api_client.dart       # HTTP bersama: alamat, header, token, timeout, galat jaringan
│   │   └── api_config.dart       # batas waktu permintaan
│   ├── storage/
│   │   ├── session_store.dart    # sesi (token) di secure storage
│   │   └── local_*.dart, *_repository.dart  # SQLite: cache, draf, outbox, media, sync (MOBILE_LOCAL_STORAGE.md)
│   ├── theme/                    # token desain: warna, tipografi, ukuran
│   └── time/
│       └── wib_format.dart       # format jam WIB
├── shared/
│   └── widgets/                  # komponen UI yang dipakai banyak fitur
│       ├── app_bottom_nav.dart, subpage_app_bar.dart
│       ├── load_state.dart       # LoadingCard, ErrorCard
│       ├── wo_status_chip.dart   # WoStatus + chip
│       └── not_ready.dart        # sementara, sampai semua stub dibuat
└── features/                     # satu folder per fitur/role
    ├── auth/
    │   ├── data/posko_auth.dart          # repository login + model PoskoSession
    │   └── screens/login_screen.dart, posko_session_screen.dart
    ├── work_orders/                      # WO generik: dipakai POSKO, HARSUS, ROW
    │   ├── data/work_order_read_api.dart # akses endpoint work-feed / work-orders
    │   ├── data/work_order_source.dart   # repository (interface + implementasi API)
    │   ├── models/work_order.dart        # WorkOrderItem, riwayat
    │   └── screens/daftar_wo_screen.dart, detail_wo_screen.dart, work_order_live_screen.dart
    └── posko/
        └── home/beranda_screen.dart, beranda_data.dart
```

Folder fitur yang akan ditambahkan memakai pola yang sama (`data/`, `models/`, `screens/`, dan bila perlu `widgets/` lokal):
- `features/pasila/`, `features/p0/`
- `features/reports/` (form laporan, reschedule)
- `features/inspection/`
- `features/harsus/home/`, `features/row/`
- `features/sync/` (outbox dan halaman Sinkron)

**Lokasi lama** (`lib/screens`, `lib/services`, `lib/models`, `lib/theme`, `lib/widgets`) sementara masih ada sebagai file `export` satu baris. Tujuannya agar import lama, termasuk di `test/`, tetap jalan. File-file ini dihapus di Tahap 2 setelah import tes dipindahkan. **Kode baru wajib memakai lokasi baru.**

## 2. Lapisan dan aturan dependensi

```
 screens  ──►  repository (data/)  ──►  api client (core/api)  ──►  Laravel
    │               │                         
    │               └──►  local storage (core/storage)            
    ▼
 shared/widgets, core/theme, core/time
```

| Lapisan | Tanggung jawab | Contoh | Tidak boleh |
|---|---|---|---|
| **core/api** | Transport HTTP: base URL dari `--dart-define`, header `Accept` dan `Authorization`, timeout 30 detik, HTTPS wajib di rilis, galat jaringan menjadi `ApiException` | `ApiClient`, `ApiResponse`, `ApiTimeoutException` | Tahu soal WO, PASILA, atau pesan untuk petugas |
| **core/storage** | Menyimpan data di perangkat | `SessionStore` (sekarang). Nanti outbox SQLite dan penyimpanan foto | Import dari `features/` |
| **features/*/data** (repository/service) | Memanggil endpoint, memetakan JSON ke model, menerjemahkan status HTTP menjadi pesan untuk petugas | `HttpPoskoAuth`, `WorkOrderReadApi`, `ApiWorkOrderSource` | Import widget atau layar |
| **features/*/models** | Data yang ditampilkan, aturan turunan (mis. `canAct`, `displayStatus`) | `WorkOrderItem`, `BerandaData` | Panggilan jaringan |
| **features/*/screens** | Tampilan dan state layar | `BerandaScreen`, `DetailWoScreen` | Membuat `http.Client` atau `ApiClient` sendiri. Ambil dari parameter atau `AppScope`. |
| **shared/widgets**, **core/theme** | Komponen dan gaya sesuai Panduan Gaya | `WoStatusChip`, `AppColors` | Logika bisnis fitur |

Aturan ringkas:
1. **Arah import hanya ke bawah.** `features → core/shared`, tidak pernah sebaliknya. Antar-fitur boleh memakai `work_orders` dan `auth`, karena keduanya fitur dasar bersama.
2. **Layar tidak tahu HTTP.** Layar hanya memanggil repository, misalnya `WorkOrderSource`. Dengan begitu layar bisa dites dengan sumber palsu, seperti `FakeWorkOrderSource` di `test/support/`.
3. **Pesan galat untuk petugas ditentukan repository fitur**, bukan `ApiClient`. Ini menjaga pesan yang sudah ada tetap sama, dan tiap fitur bisa memakai kalimat yang paling jelas untuk konteksnya.
4. **Isian dropdown selalu dari server** (`bootstrap.reference_codes`, `finding_codes`), tidak di-hardcode.

## 3. Satu aplikasi untuk empat role

- **Login sama untuk semua role** (`POST /auth/login`). API melayani keempat role.
- **Beranda dipilih berdasarkan role dari server**, lewat `app/role_router.dart` (`homeForSession`).
  - `HttpFieldAuth` (`features/auth/data/field_auth.dart`) melayani POSKO, HARSUS, INSPEKSI, dan ROW.
  - **Role tidak pernah dipilih atau dikirim aplikasi.** Body login hanya berisi username, password, dan nama perangkat.
  - Role dicek ulang dari `GET /me` dan tim dari `GET /bootstrap`. Kalau tidak cocok, token dicabut dan login dibatalkan.
  - **ADMIN ditolak.** Server membalas 422, dan aplikasi juga menolak kalau server ternyata mengizinkan. Role yang tidak dikenal juga ditolak.
  - POSKO wajib terhubung ke Posko.
  - Setelah login, semua role masuk ke `RoleShell` (`app/role_shell.dart`). Isi navigasi bawahnya berasal dari `menuFor(role)` di `app/role_menu.dart`, satu-satunya sumber hak menu:

    | Role | Menu |
    |---|---|
    | POSKO | Beranda, Work Order, PASILA, P0, Profil |
    | ROW | Beranda, Pekerjaan, Histori, Profil |
    | HARSUS | Beranda, Pekerjaan, Histori, Profil |
    | INSPEKSI | Beranda, Inspeksi, Histori temuan, Profil |

  - PASILA dan P0 hanya untuk POSKO.
  - Repository WO hanya dibuat untuk role yang menunya punya tab WO. INSPEKSI tidak pernah memanggil `work-feed`, dan `RoleShell.select` menolak tab di luar menu.
  - Isi tiap tab:
    - Beranda POSKO memakai `BerandaScreen`. Beranda HARSUS dan ROW memakai `TeamHomeScreen` (ringkasan pekerjaan aktif), INSPEKSI juga `TeamHomeScreen` (target harian, tanpa WO).
    - Work Order, Pekerjaan, dan Histori memakai `DaftarWoScreen` dengan `WoListScope` (semua / aktif / riwayat).
    - Fitur yang belum dibuat ditampilkan sebagai `FeaturePendingTab`.
  - Tab baru dibangun saat pertama dibuka, lalu mempertahankan keadaannya (`IndexedStack`).
  - Nama lama `PoskoAuth`/`PoskoSession`/`HttpPoskoAuth` tetap ada sebagai `typedef` di `posko_auth.dart` untuk kompatibilitas.
- **Fitur bersama dipakai ulang lintas role:**
  - `work_orders` (daftar, detail, laporan) untuk POSKO, HARSUS, ROW. Perbedaan per role cukup lewat data (`work_type`, `report_types`).
  - `shared/widgets` dan `core/theme` untuk semua.
  - Ke depan: pemilih petugas, pengambil foto, status sinkron.
- **Fitur khusus role** punya folder sendiri:
  - PASILA dan P0 hanya POSKO.
  - Kunjungan inspeksi hanya INSPEKSI.
  - Paket rute hanya ROW.
- **Menambah role** berarti:
  1. Tambah folder `features/<role>/home`.
  2. Tambah cabang di pemilih beranda.
  3. Bila perlu, tambah repository baru di `AppServices`.

## 4. State management: pilihan dan alasan

**Pilihan: bawaan Flutter, tanpa paket tambahan.**
- **State layar:** disimpan di `StatefulWidget` dengan `setState`. Ini pola yang sudah dipakai, misalnya `_loading`, `_error`, dan data di Beranda, Daftar, dan Detail.
- **Dependensi lintas layar:** dibagikan lewat `AppScope`, sebuah `InheritedWidget` yang menyimpan `AppServices`.
- **State yang dibagi beberapa layar** (Tahap 3, mis. jumlah antrean sinkron di badge navigasi): memakai `ChangeNotifier` atau `ValueNotifier` di `AppServices`, didengar dengan `ListenableBuilder`.

**Alasan:**
1. **Sesuai kebutuhan saat ini.** Data aplikasi kebanyakan milik satu layar: muat dari server, tampilkan, muat ulang. Satu-satunya data global adalah sesi dan nanti jumlah antrean sinkron. Keduanya cukup ditangani `InheritedWidget` dan `ChangeNotifier`.
2. **Tanpa ketergantungan dan tanpa code generation.** Tidak menambah paket yang harus dipelajari tim atau ikut di-upgrade. Ini juga cocok dengan kondisi laptop yang ruang disknya terbatas dan koneksinya sering lambat.
3. **Mudah dipelajari tim.** Polanya sama dengan dokumentasi resmi Flutter, dan anggota tim yang baru belajar Flutter bisa langsung membaca kodenya.
4. **Mudah dites.** Setiap layar menerima dependensi lewat parameter (`source:`, `auth:`), atau lewat `AppScope` dengan `AppServices` palsu. 34 tes lama tetap jalan tanpa diubah.
5. **Bisa dinaikkan kelas tanpa rewrite.** `AppServices` sudah memisahkan "apa yang dipakai" dari "cara membuatnya". Kalau nanti state bersama makin banyak (outbox, notifikasi, multi-role), `AppScope` bisa diganti **Riverpod** atau **Provider**. Cukup ubah cara layar mengambil layanan (`AppScope.of(context)` → `ref.read(...)`). Repository, model, dan widget tidak berubah.

**Kapan perlu pindah ke Riverpod/Provider.** Pindah kalau salah satu terjadi:
- Lebih dari 3 jenis state dipakai bersama banyak layar.
- Butuh membatalkan atau mengulang permintaan secara otomatis saat parameter berubah.
- Butuh cache data server lintas layar.

Pada Tahap 1 belum ada yang terpenuhi.

**Yang sengaja tidak dipilih:**
- **BLoC:** boilerplate besar (event, state, bloc per layar) untuk layar yang kebanyakan sederhana.
- **GetX:** menyembunyikan dependensi lewat global dan susah dites.
- **Riverpod sekarang:** bagus, tapi menambah konsep baru (provider, ref, codegen) sebelum dibutuhkan.

## 5. Rencana refactor bertahap

Setiap tahap harus lolos `flutter analyze` dan seluruh tes, tanpa mengubah tampilan.

| Tahap | Isi | Status |
|---|---|---|
| **1** | Struktur `app/ core/ shared/ features/` dengan `git mv`. File jembatan di lokasi lama. `ApiClient` bersama, dipakai `HttpPoskoAuth` dan `WorkOrderReadApi` (pesan galat dipertahankan persis). `SessionStore` (memori), sesi bisa diubah ke/dari JSON. `AppScope`/`AppServices`, dipakai Login, Beranda, Akun. 8 tes baru (`test/core`, `test/app`). | ✅ Selesai: 42 tes lulus |
| **2** | ✅ `ApiClient` bertipe dan multipart. ✅ Login 4 role. ✅ Sesi terenkripsi (`SecureSessionStore`, `flutter_secure_storage`): `SessionGate` memulihkan sesi saat dibuka (`me` + `bootstrap`); 401, akun nonaktif, dan akun berubah → Login dengan pesan; offline → akun tersimpan. Logout via `SessionManager` (dibatalkan saat offline, konfirmasi bila ada laporan tertunda; outbox tidak pernah dihapus). Backup Android dimatikan. Sisa: pindahkan import `test/` lalu hapus file jembatan, `close()` client. | Sebagian besar selesai |
| **3** | Fitur tulis POSKO: form Laporan Selesai, Sudah Lengkap, Reschedule (`features/reports`). Outbox SQLite dan halaman Sinkron (`features/sync`, `core/storage`), dengan state antrean lewat `ChangeNotifier` di `AppServices`. | |
| **4** | PASILA dan P0 (`features/pasila`, `features/p0`) setelah desain dibuat. Hapus `work_order_live_screen.dart` setelah paginasi dipindah ke Daftar WO. Satukan `_Card`/`_InfoField` ke `shared/widgets`. | |
| **5** | Multi-role: pemilih beranda per `account.role`, lalu INSPEKSI, HARSUS, ROW. Desain Akun pengganti `posko_session_screen.dart`. | |

## 6. Konvensi

- **Import:** pakai `package:mobile/...` (bukan relatif) agar jelas berasal dari lapisan mana.
- **Penamaan:**
  - Repository: `<Fitur>Source` / `<Fitur>Repository` (interface) dan `Api<Fitur>Source` (implementasi API).
  - Data palsu untuk tes: `Fake<Fitur>Source` di `test/support/`.
- **Struktur tes mengikuti `lib/`:** `test/core/...`, `test/app/...`, dan ke depan `test/features/...`.
- **Teks yang tampil ke pengguna:** Bahasa Indonesia. Komentar di kode juga Bahasa Indonesia, sesuai yang sudah dipakai.
- **Tidak ada data demo di `lib/`.** Data contoh hanya di `test/support/`.
