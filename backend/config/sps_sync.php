<?php

return [
    // Semua jalur scheduler SPS mati secara default. Jalur manual controlled preview tetap ada.
    'scheduler_enabled' => (bool) env('SPS_SYNC_ENABLED', false),

    // Bila true, gangguan:sync / keypoint:sync / apkuk:sync non-dry-run wajib --preview=<fingerprint>
    // dari dry-run yang disetujui. Default false agar jadwal cron yang ada tidak berubah perilakunya.
    'require_approved_preview' => (bool) env('SPS_SYNC_REQUIRE_PREVIEW', false),

    // Pengaman yang memengaruhi hasil preview; ikut sidik preview sehingga perubahan meminta preview ulang.
    'gangguan' => [
        // Pengaman penurunan drastis: berlaku bila PostgreSQL sudah memuat >= min_existing gangguan.
        'drop_guard_min_existing' => 100,
        // Sync ditolak bila jumlah sumber < rasio ini × jumlah di PostgreSQL.
        'drop_guard_min_ratio' => 0.8,
        // Integritas sumber (GangguanSourceIntegrity). Usulan awal, menunggu keputusan PLN: record ber-ID
        // valid minimal 95% dari baris sumber ULP. Preview 11 Des 2026: 499/560 = 0,891 (ditahan).
        'min_valid_ratio' => 0.95,
        // Penahan integritas SELALU berlaku untuk dry-run dan apply terkendali (--preview /
        // SPS_SYNC_REQUIRE_PREVIEW). Jalur cron lama tanpa preview hanya diberi peringatan agar
        // perilakunya tidak berubah diam-diam; set true (env) untuk ikut menahannya. Default: TIDAK aktif.
        'integrity_blocks_unpreviewed' => (bool) env('SPS_GANGGUAN_INTEGRITY_BLOCKS_UNPREVIEWED', false),
    ],
    'keypoint' => [
        // Hasil audit awal: 129 baris. Di bawah ini sumber dianggap terpotong (IMPORTRANGE belum lengkap).
        'min_expected_rows' => 120,
    ],
];
