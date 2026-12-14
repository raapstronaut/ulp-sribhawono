<?php

return [
    /*
    | WP-06 — laporan gangguan internal. Default MATI: endpoint baca dan halaman Admin tetap
    | tersedia, tetapi pembuatan laporan baru (mobile POSKO dan entri cadangan TL) ditolak
    | 403 INCIDENT_REPORTING_DISABLED sampai Rafi mengaktifkan untuk UAT/operasional.
    */
    'reporting' => [
        'enabled' => (bool) env('INCIDENT_REPORTING_ENABLED', false),
    ],

    /*
    | Jendela waktu (menit) untuk menandai "kemungkinan duplikat" pada penyulang yang sama.
    | Hanya penanda untuk ditinjau TL; tidak pernah menggabungkan atau menolak laporan.
    */
    'duplicate_window_minutes' => (int) env('INCIDENT_DUPLICATE_WINDOW_MINUTES', 120),
];
