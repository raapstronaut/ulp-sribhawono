<?php

/*
| Katalog kode referensi operasional (dibaca `reference-codes:provision`).
|
| Status:
| - CONTOH_DOKUMEN: muncul sebagai contoh kontrak di docs/MOBILE_API_GUIDE.md; BELUM ditetapkan PLN.
| - USULAN: disusun tim pengembang untuk konfirmasi PLN.
| Tidak ada kode berstatus resmi PLN di repo per 10 Des 2026. Command tidak pernah menulis kode
| yang tidak disebut eksplisit lewat --approve, dan tidak pernah mengubah kode yang sudah ada.
|
| Kode alasan hanya mencatat ALASAN administrasi WO. Kode ini BUKAN izin kerja, bukan otorisasi
| K3, dan tidak menetapkan apakah pekerjaan dilakukan padam atau bertegangan: keputusan itu tetap
| melalui SOP/izin kerja PLN. Satu kode = satu kondisi (tidak menggabungkan kondisi berbeda).
|
| role_scope mengikuti peran yang divalidasi service: reschedule/limpahan = team_type WO
| (null = semua tim), INSPECTION_FINDING = INSPEKSI, PASILA_FINDING = POSKO.
*/

return [
    'RESCHEDULE_REASON' => [
        ['code' => 'CUACA', 'label' => 'Cuaca buruk', 'role_scope' => null, 'status' => 'CONTOH_DOKUMEN', 'source' => 'docs/MOBILE_API_GUIDE.md §bootstrap'],
        ['code' => 'AKSES_TERHALANG', 'label' => 'Akses jalan/lokasi terhalang', 'role_scope' => null, 'status' => 'USULAN'],
        ['code' => 'IZIN_WARGA_BELUM_ADA', 'label' => 'Pemilik lahan/warga belum memberi izin', 'role_scope' => null, 'status' => 'USULAN'],
        ['code' => 'MATERIAL_BELUM_TERSEDIA', 'label' => 'Material/peralatan belum tersedia', 'role_scope' => null, 'status' => 'USULAN'],
        ['code' => 'MENUNGGU_PEMADAMAN', 'label' => 'Menunggu jadwal pemadaman', 'role_scope' => null, 'status' => 'USULAN'],
        ['code' => 'DIALIHKAN_GANGGUAN', 'label' => 'Tim dialihkan ke penanganan gangguan', 'role_scope' => null, 'status' => 'USULAN'],
    ],
    'ESCALATION_REASON' => [
        ['code' => 'BUTUH_PADAM', 'label' => 'Pekerjaan memerlukan pemadaman jaringan (keputusan padam melalui SOP/izin kerja)', 'role_scope' => null, 'status' => 'USULAN'],
        ['code' => 'BUTUH_ALAT_KHUSUS', 'label' => 'Butuh alat atau kompetensi khusus', 'role_scope' => null, 'status' => 'USULAN'],
        ['code' => 'VEGETASI_PERLU_ROW', 'label' => 'Vegetasi memerlukan penanganan tim ROW', 'role_scope' => null, 'status' => 'USULAN'],
        ['code' => 'DI_LUAR_LINGKUP_TIM', 'label' => 'Pekerjaan di luar lingkup tim', 'role_scope' => null, 'status' => 'USULAN'],
    ],
    'INSPECTION_FINDING' => [
        ['code' => 'VEGETASI_DEKAT_JTM', 'label' => 'Vegetasi dekat/menyentuh JTM', 'role_scope' => 'INSPEKSI', 'status' => 'USULAN'],
        ['code' => 'ISOLATOR_RETAK', 'label' => 'Isolator retak atau pecah', 'role_scope' => 'INSPEKSI', 'status' => 'USULAN'],
        ['code' => 'ISOLATOR_BEKAS_FLASHOVER', 'label' => 'Bekas flashover pada isolator', 'role_scope' => 'INSPEKSI', 'status' => 'USULAN'],
        ['code' => 'TIANG_MIRING_RUSAK', 'label' => 'Tiang miring atau rusak', 'role_scope' => 'INSPEKSI', 'status' => 'USULAN'],
        ['code' => 'KONDUKTOR_KENDOR', 'label' => 'Konduktor kendor / andongan berlebih', 'role_scope' => 'INSPEKSI', 'status' => 'USULAN'],
        ['code' => 'BENDA_ASING', 'label' => 'Benda asing pada jaringan', 'role_scope' => 'INSPEKSI', 'status' => 'USULAN'],
        ['code' => 'PERALATAN_PROTEKSI', 'label' => 'FCO/LBS/recloser bermasalah', 'role_scope' => 'INSPEKSI', 'status' => 'USULAN'],
        ['code' => 'KEBUTUHAN_APKUK', 'label' => 'Kebutuhan pemasangan APKUK', 'role_scope' => 'INSPEKSI', 'status' => 'USULAN'],
    ],
    'PASILA_FINDING' => [
        ['code' => 'POHON_DEKAT_JTM', 'label' => 'Pohon dekat JTM', 'role_scope' => 'POSKO', 'status' => 'CONTOH_DOKUMEN', 'source' => 'docs/MOBILE_API_GUIDE.md §bootstrap'],
        ['code' => 'BENDA_ASING', 'label' => 'Benda asing pada jaringan', 'role_scope' => 'POSKO', 'status' => 'USULAN'],
        ['code' => 'ISOLATOR_RETAK', 'label' => 'Isolator retak atau pecah', 'role_scope' => 'POSKO', 'status' => 'USULAN'],
        ['code' => 'ISOLATOR_BEKAS_FLASHOVER', 'label' => 'Bekas flashover pada isolator', 'role_scope' => 'POSKO', 'status' => 'USULAN'],
        ['code' => 'TIANG_MIRING_RUSAK', 'label' => 'Tiang miring atau rusak', 'role_scope' => 'POSKO', 'status' => 'USULAN'],
        ['code' => 'KONDUKTOR_KENDOR', 'label' => 'Konduktor kendor / andongan berlebih', 'role_scope' => 'POSKO', 'status' => 'USULAN'],
    ],
];
