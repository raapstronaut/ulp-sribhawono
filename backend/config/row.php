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

    /*
    | Laporan pekerjaan ROW (WP-05). Fase 1: hanya build yang mengirim vegetation_contract=1 diwajibkan
    | mengisi kondisi + jarak (+ satuan). Fase 2 (setelah seluruh perangkat memakai build baru):
    | ROW_REPORT_VEGETATION_REQUIRED=true mewajibkan untuk semua kiriman.
    */
    'report' => [
        'require_vegetation' => (bool) env('ROW_REPORT_VEGETATION_REQUIRED', false),
    ],

    // Pilot V9 terisolasi (hanya testing + SQLite :memory:); tes mengaktifkan lewat config().
    'pilot_generation_enabled' => false,
];
