<?php

return [
    /*
    | Ambang "mungkin stale" per sumber (menit sejak sinkronisasi berhasil terakhir). Nilai bawaan
    | adalah USULAN (4x interval jadwal 15 menit), belum disahkan sebagai batas operasional.
    | Nilai bukan bilangan bulat positif tidak diganti diam-diam: kesegaran dilaporkan INVALID_THRESHOLD.
    */
    'stale_after_minutes' => [
        'status' => 'USULAN',
        'gangguan' => env('OPS_STALE_GANGGUAN_MINUTES', 60),
        'apkuk' => env('OPS_STALE_APKUK_MINUTES', 60),
        'keypoint' => env('OPS_STALE_KEYPOINT_MINUTES', 60),
    ],

    // Toleransi selisih jam (menit) sebelum timestamp dianggap berada di masa depan.
    'clock_skew_minutes' => 5,

    // Log yang hanya ditulis scheduler (appendOutputTo di routes/console.php). Bukti tidak langsung.
    'scheduler_logs' => [
        'gangguan' => 'logs/gangguan-sync.log',
        'apkuk' => 'logs/apkuk-sync.log',
        'keypoint' => 'logs/keypoint-sync.log',
    ],
];
