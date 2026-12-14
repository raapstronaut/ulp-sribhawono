<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;
use App\Support\SpsScheduler;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// SPS sync scheduler default mati. Saat aktif, setiap command menjalankan dry-run
// lalu apply terikat fingerprint; tidak ada jalur scheduler tanpa preview.
SpsScheduler::register(app(\Illuminate\Console\Scheduling\Schedule::class));

// =====================================
// GENERATOR WO APKUK PER SHIFT (WP-02)
// Hanya terdaftar bila APKUK_GENERATOR_ENABLED=true (default false). Di luar APP_ENV
// local/testing setiap eksekusi tetap ditolak ApkukGeneratorGuard (fail-closed) sampai model ML
// dan prosedur readiness tersedia. Railway saat ini hanya menjalankan railway-sync.sh, bukan schedule:run.
// =====================================
if (config('apkuk.generator.enabled')) {
    Schedule::command('apkuk:generate-shift --current --generate --trigger=SCHEDULER')
        // Evaluasi tiap 15 menit: :15 adalah jadwal normal, sisanya hanya catch-up idempoten.
        ->cron('0,15,30,45 * * * *')
        ->timezone('Asia/Jakarta')
        ->withoutOverlapping(30)
        ->appendOutputTo(storage_path('logs/apkuk-generator.log'));
}

// =====================================
// GENERATOR WO ROW HARIAN (WP-05)
// Hanya terdaftar bila ROW_GENERATOR_ENABLED=true (default false). Jadwal 08:15 WIB; idempoten per
// tim + hari (alokasi unik). Tanpa catch-up otomatis: aturan susulan ROW belum diputuskan.
// =====================================
if (config('row.generator.enabled')) {
    Schedule::command('row:generate-daily --generate --trigger=SCHEDULER')
        ->dailyAt((string) config('row.generator.run_at', '08:15'))
        ->timezone('Asia/Jakarta')
        ->withoutOverlapping(30)
        ->appendOutputTo(storage_path('logs/row-generator.log'));
}

// =====================================
// PEMBUKA SESI PASILA PER SHIFT (WP-02 readiness gate)
// Hanya terdaftar bila PASILA_OPENER_ENABLED=true (default false). Dijalankan tepat pada awal
// shift dan diulang tiap 15 menit: idempoten, sehingga eksekusi yang terlewat atau terlambat
// tetap membuka sesi shift berjalan (keterlambatan tercatat). Belum diaktifkan di production.
// =====================================
if (config('pasila.opener.enabled')) {
    Schedule::command('pasila:open-shift --trigger=SCHEDULER')
        ->cron('0,15,30,45 * * * *')
        ->timezone('Asia/Jakarta')
        ->withoutOverlapping(10)
        ->appendOutputTo(storage_path('logs/pasila-opener.log'));
}
