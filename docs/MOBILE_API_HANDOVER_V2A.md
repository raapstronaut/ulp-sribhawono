# Mobile API Handover V2A

## Work Order Report Media

Base API: /api/v1/mobile

### Detail Work Order

GET /api/v1/mobile/work-orders/{workOrder}

Setiap item data.reports memiliki tambahan array photos.
Seluruh field API sebelumnya dipertahankan.

Field metadata foto:

- id: UUID foto.
- type: BEFORE atau AFTER.
- mime_type: MIME type, nullable.
- size_bytes: ukuran byte, nullable.
- captured_at: ISO 8601, nullable.
- uploaded_at: ISO 8601, nullable.
- url: path relatif terhadap origin backend.

Contoh metadata:

    {
      "id": "photo-uuid",
      "type": "BEFORE",
      "mime_type": "image/jpeg",
      "size_bytes": 125000,
      "captured_at": null,
      "uploaded_at": "2026-11-30T20:00:00+07:00",
      "url": "/api/v1/mobile/work-orders/wo-uuid/media/photo-uuid"
    }

Jika laporan tidak memiliki foto, photos adalah array kosong.

Foto evidence pada sistem lama disimpan sebagai AFTER.

### Mengambil foto

GET /api/v1/mobile/work-orders/{workOrder}/media/{media}

Header:

- Authorization: Bearer token
- Accept: application/json, image/*

Response sukses 200 berupa file biner, bukan JSON.

Header keamanan:

- Cache-Control: private, no-store
- X-Content-Type-Options: nosniff

Gunakan URL relatif dan origin backend yang sama.
Jangan menambahkan prefix API dua kali.
Jangan mengirim token ke host lain.
Jangan memasukkan token ke query string.

### Hak akses dan error

- 401: autentikasi tidak valid.
- 403: akun atau tim tidak diizinkan middleware.
- 404: WO di luar scope, foto tidak ditemukan,
  foto bukan milik WO tersebut, atau file storage hilang.
- 429: rate limit.

Hak akses mengikuti FieldWorkScope.
Foto harus terhubung dengan laporan WO yang sah.

Metadata tidak membuka disk, storage_path, atau sha256.

### Integrasi Flutter

- Berlaku untuk semua tipe WO sesuai hak akses.
- Pertahankan kompatibilitas server versi lama.
- Parser harus toleran terhadap photos yang belum tersedia.
- Kelompokkan foto berdasarkan type.
- Gunakan autentikasi ketika mengambil file foto.
- Tangani error autentikasi, akses, storage, dan jaringan.
- Jangan menampilkan foto dummy sebagai foto operasional.
- Jangan menyimpan foto secara persisten untuk V2A.
- Bersihkan tampilan dan cache foto ketika akun berganti.
- Jangan mengubah alur upload, draft, dan outbox.

### Verification

PHP 8.4.25
PHPUnit 12.5.36

Targeted regression:
25 tests, 568 assertions, PASS.

Full backend regression:
616 tests, 5644 assertions, PASS.

Database test: SQLite :memory:.

Tidak ada migration baru.
Tidak ada perubahan aturan bisnis WO.
Tidak ada perubahan Google Sheets atau Neon.

Integrasi Flutter dan ketersediaan foto historis
pada server operasional belum diverifikasi.
