<?php

return [
    /*
    | Fondasi backup & recovery (Sprint 07). Folder tujuan backup. Di produksi WAJIB berada di luar
    | volume aplikasi/database (disk atau bucket terpisah); nilai bawaan hanya untuk development.
    */
    'root' => env('BACKUP_ROOT', storage_path('app/private/backups')),

    /*
    | Biner PostgreSQL client. Versi mayor pg_dump harus >= versi mayor server (pg_dump menolak server
    | yang lebih baru). Bawaan dicari di PATH; isi path lengkap bila PATH memuat versi lama.
    */
    'pg_dump_binary' => env('BACKUP_PG_DUMP', 'pg_dump'),

    // Disk media yang boleh dibaca dan disalin backup (dipisah koma). Bawaan: disk media aplikasi.
    'media_disks' => array_values(array_filter(array_map('trim', explode(',', (string) env('BACKUP_MEDIA_DISKS', env('MEDIA_DISK', 'local')))))),

    /*
    | Kebijakan retensi USULAN (belum disahkan). Hanya dipakai untuk menampilkan rencana pemangkasan;
    | tidak ada backup yang dihapus otomatis.
    */
    'retention' => [
        'status' => 'USULAN',
        'keep_daily' => (int) env('BACKUP_KEEP_DAILY', 7),
        'keep_weekly' => (int) env('BACKUP_KEEP_WEEKLY', 4),
        'keep_monthly' => (int) env('BACKUP_KEEP_MONTHLY', 6),
    ],
];
