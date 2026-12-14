<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Generator WO ROW harian (WP-05)
    |--------------------------------------------------------------------------
    | Default MATI. Bila mati: scheduler tidak terdaftar dan mode GENERATE ditolak (REFUSED);
    | pratinjau tetap tersedia. Jadwal normal 08:15 WIB, paling banyak 10 WO SYSTEM per tim ROW
    | per hari operasional. WO manual Admin di luar kuota. Kandidat hanya temuan INSPEKSI yang
    | sudah di-ACC TL Teknik dan sudah diberi tim + jenis kerja (RABAS/PANGKAS/TEBANG) oleh Admin.
    */
    'generator' => [
        'enabled' => (bool) env('ROW_GENERATOR_ENABLED', false),
        'daily_target_per_team' => 10,
        'run_at' => '08:15',
    ],

    // Pilot V9 terisolasi (hanya testing + SQLite :memory:); tes mengaktifkan lewat config().
    'pilot_generation_enabled' => false,
];
