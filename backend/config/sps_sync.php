<?php

return [
    // Bila true, gangguan:sync / keypoint:sync / apkuk:sync non-dry-run wajib --preview=<fingerprint>
    // dari dry-run yang disetujui. Default false agar jadwal cron yang ada tidak berubah perilakunya.
    'require_approved_preview' => (bool) env('SPS_SYNC_REQUIRE_PREVIEW', false),

    // Pengaman yang memengaruhi hasil preview; ikut sidik preview sehingga perubahan meminta preview ulang.
    'gangguan' => [
        // Pengaman penurunan drastis: berlaku bila PostgreSQL sudah memuat >= min_existing gangguan.
        'drop_guard_min_existing' => 100,
        // Sync ditolak bila jumlah sumber < rasio ini × jumlah di PostgreSQL.
        'drop_guard_min_ratio' => 0.8,
    ],
    'keypoint' => [
        // Hasil audit awal: 129 baris. Di bawah ini sumber dianggap terpotong (IMPORTRANGE belum lengkap).
        'min_expected_rows' => 120,
    ],
];
