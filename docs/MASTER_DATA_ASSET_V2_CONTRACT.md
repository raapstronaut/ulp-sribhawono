# ASSET_RAW V2 — kontrak staging

Basis: snapshot Salinan dari MASTER_DATA.xlsx, ASSET_RAW_2026-11-29_V2.csv. Header A:J tetap persis kontrak lama; K:AN adalah 30 atribut mentah tambahan.

- Format 10 kolom tetap didukung untuk staging lama. Format V2 harus persis 40 header dalam urutan resmi, tidak menerima header baru sembarangan.
- K:AN disimpan sebagai objek JSON `source_metadata_raw` dengan kunci header asli; nilai kosong NULL. `RELASI_SUMBER_JSON` dipertahankan sebagai teks sumber di dalam objek, tidak ditafsirkan sebagai relasi resmi.
- ID_ASET V2 wajib terisi dan unik; baris nonkosong di luar 40 kolom ditolak. Jumlah baris nonkosong wajib cocok dengan hitungan snapshot independen melalui `--asset-expected-rows`. Snapshot V2 tidak boleh diganti dengan snapshot 10 kolom.
- Status, Penyulang, Section dan Posko yang kosong tetap NULL. Tidak ada pemetaan berdasarkan nama, koordinat, atau feeder terdekat. `SECTION_PIC_RAW` tetap sumber kepemilikan Section → Posko. Kandidat JAHIT_JTM belum dianggap aset terverifikasi.
- Migrasi bersifat additive. `down()` menghapus metadata; jangan rollback staging berisi metadata tanpa backup.
- Implementasi hanya staging; belum ada perubahan generator, ML, JTM_RAW, REF_VEGETASI atau sinkronisasi operasional.

## Aktivasi ditahan

Jangan menjalankan migrasi atau import pada database development/produksi selama pemetaan PLN belum selesai. PHPUnit harus menggunakan SQLite in-memory dan GoogleSheetValues palsu. Setelah persetujuan, verifikasi ID Salinan MASTER_DATA, header, jumlah baris, identitas, kondisi data, backup, serta database target terisolasi sebelum import. Jangan memakai spreadsheet asli.

Contoh sintaks untuk tahap setelah persetujuan (bukan perintah untuk dijalankan sekarang): `php artisan sources:import --only=ASSET_RAW --replace --asset-expected-rows=<jumlah-terverifikasi>`.

`docs/SOURCE_IMPORT_RUNBOOK.md` mendeskripsikan kontrak lama; gunakan dokumen ini sebagai tambahan khusus V2. JTM_RAW dan REF_VEGETASI membutuhkan kontrak tersendiri.
