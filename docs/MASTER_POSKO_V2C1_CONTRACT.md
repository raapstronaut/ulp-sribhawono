# Kontrak MASTER_POSKO V2C.1

**Status:** implementasi lokal; belum dimigrasikan, diuji, atau diaktifkan pada database operasional.

## Kontrak sumber dan identitas

Tab `MASTER_POSKO` wajib memiliki tepat tiga header, berurutan dan case-sensitive:

| Kolom | Header | Staging |
|---|---|---|
| A | `POSKO_ID` | `posko_id_raw` |
| B | `POSKO` | `posko_raw` |
| C | `STATUS` | `status_raw` |

Bukti kontrak sumber tersimpan di `docs/WEB_ADMIN_DATA_FIELD_AUDIT.md` pada inventaris tab MASTER_DATA: audit read-only tersebut mencatat `MASTER_POSKO` berisi 6 baris dan tepat 3 header `POSKO_ID`, `POSKO`, `STATUS`. Mapping enam pasangan di bawah kemudian disetujui eksplisit dalam keputusan implementasi V2C.1; implementasi tidak menebak header atau pasangan baru.

Snapshot harus berisi tepat enam pasangan berikut. Kode PSK hanya identifier eksternal; UUID, kode legacy, nama operasional, status, foreign key, dan histori Posko existing tidak diganti.

| External code | Nama SPS | Kode/nama internal |
|---|---|---|
| `PSK001` | `SRIBAWONO` | `SRIBHAWONO` |
| `PSK002` | `PUGUNG` | `PUGUNG` |
| `PSK003` | `JABUNG` | `JABUNG` |
| `PSK004` | `PASIR SAKTI` | `PASIR SAKTI` |
| `PSK005` | `WAY JEPARA` | `WAY JEPARA` |
| `PSK006` | `TRIDATU` | `TRIDATU` |

Tidak ada fuzzy/nearest matching. Resolver hanya menerima nama/kode legacy, nama SPS yang eksplisit, alias `SRIBAWONO` ke `SRIBHAWONO`, dan external code setelah mapping tersimpan serta terverifikasi.

## Schema dan authority

- `master_posko_source_rows` adalah snapshot mentah. `status_raw` dipertahankan apa adanya.
- `posko_external_identifiers` menghubungkan `(source_system, external_code)` ke satu UUID Posko. Foreign key memakai `restrictOnDelete`; kombinasi source+code dan source+Posko sama-sama unik.
- `poskos` tetap authority untuk UUID, kode/nama operasional, dan `is_active`. Status SPS tidak mengubah `is_active`.
- `SECTION_PIC_RAW` tetap satu-satunya authority kepemilikan Section ke Posko. ASSET_RAW dan VEGETASI_RAW tidak boleh mengubah ownership.

## Urutan bootstrap dan verifikasi

Semua command berikut hanya dijalankan setelah target database, backup, dan izin operasional diverifikasi. Implementasi lokal ini tidak menjalankannya pada database existing.

```text
php artisan sources:import --only=MASTER_POSKO --replace
php artisan topology:reconcile-posko-identities
php artisan topology:reconcile-posko-identities --apply
php artisan sources:import --only=SECTION_PIC_RAW --replace
php artisan topology:sync-core-masters
php artisan pasila:section-references
```

Dry-run benar-benar read-only dan menampilkan state/diff. Apply membedakan:

1. Database Posko kosong: membuat enam Posko legacy, lalu mapping, dalam satu transaksi.
2. Tepat enam Posko resmi existing: mempertahankan seluruh field/UUID/status, lalu menambah atau memperbarui metadata mapping.
3. Posko parsial/ekstra/ambigu atau mapping konflik: abort tanpa partial write.

Apply PostgreSQL memakai transaction advisory lock, row lock, unique constraints, dan transaction retry. External code yang sudah menunjuk UUID lain tidak pernah di-remap otomatis. SQLite dipakai hanya untuk test lokal, bukan bukti concurrency PostgreSQL.

## Pengaman import dan rollback

Importer menolak sebelum menulis bila header salah, snapshot kosong/parsial, kode atau nama duplikat, kode tidak dikenal, atau pasangan kode/nama tertukar. Replacement staging adalah satu transaksi dan import ulang dengan `--replace` idempoten.

Migration V2C.1 bersifat additive dan reversible: tabel mapping di-drop lebih dahulu, lalu staging. Rollback schema bukan rollback data operasional; backup dan rencana deploy tetap wajib.

## Status verifikasi Section

`pasila:section-references` melaporkan salah satu:

- `DEFERRED_MASTER_MISSING`: master aktif belum cukup untuk verifikasi; bukan sukses 0 ke 0.
- `VERIFIED`: seluruh entri yang dibaca terverifikasi.
- `HELD`: ada referensi kosong/tidak dikenal yang ditahan.
- `CONFLICT`: ada ownership/Section/Posko ambigu atau bertentangan.

Importer Section tetap mencetak jumlah sebelum/sesudah serta ownership yang hilang atau berpindah. Histori WO, PASILA, dan P0 tidak ditulis ulang; sesi PASILA existing tetap menyimpan snapshot dan menampilkan konflik terhadap referensi terbaru.

## Pengujian lanjutan

Harness tunggal tersedia di `backend/scripts/test_master_posko_v2c1_postgres.php`. Script default hanya mencetak prosedur dan baru terhubung bila diberi `--execute`; target dibatasi ke loopback, database baru dengan prefix `ulp_sribhawono_v2c1_test_`, serta konfirmasi nama database yang sama persis. Script menolak database yang sudah ada, tidak membaca repository `.env`, memakai sumber `SECTION_PIC_RAW` sintetis, memaksa generator WO dan PASILA opener tetap mati, lalu menghapus database test pada cleanup.

Sebelum klaim siap production, operator wajib lebih dahulu memverifikasi server/port/user lokal dan nama database test, memperoleh persetujuan eksplisit, kemudian menjalankan harness. Harness mencakup migration up/down, bootstrap dan mapping, preservation, FK restrict, kedua unique constraint mapping, dry-run, dua apply konkuren/advisory lock, idempotensi, rollback konflik, serta import dan post-sync Section. Script ini tidak boleh diarahkan ke Neon, shared dev, database operasional, atau kredensial dari `.env`.
