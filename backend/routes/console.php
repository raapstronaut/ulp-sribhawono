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
// GENERATOR WO APKUK PER SHIFT (Batch B2)
// Hanya terdaftar bila APKUK_GENERATOR_ENABLED=true (default false). Di luar APP_ENV
// local/testing setiap eksekusi tetap ditolak ApkukGeneratorGuard (fail-closed) sampai model ML
// dan prosedur readiness tersedia. Railway saat ini hanya menjalankan railway-sync.sh, bukan schedule:run.
// =====================================
if (config('apkuk.generator.enabled')) {
    Schedule::command('apkuk:generate-shift --current --generate --trigger=SCHEDULER')
        ->cron('5 0,8,16 * * *')
        ->timezone('Asia/Jakarta')
        ->withoutOverlapping(30)
        ->appendOutputTo(storage_path('logs/apkuk-generator.log'));
}

// =====================================
// PEMBUKA SESI PASILA PER SHIFT (Batch B3.1)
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
