<?php

namespace App\Support;

use Illuminate\Console\Scheduling\Schedule;

/** Registrasi scheduler SPS yang eksplisit dan fail-closed. */
final class SpsScheduler
{
    public static function register(Schedule $schedule): void
    {
        if (! (bool) config('sps_sync.scheduler_enabled', false)) {
            return;
        }

        $schedule->command('gangguan:sync --scheduled')
            ->everyFifteenMinutes()
            ->withoutOverlapping(30)
            ->appendOutputTo(storage_path('logs/gangguan-sync.log'));

        $schedule->command('apkuk:sync --scheduled')
            ->cron('5,20,35,50 * * * *')
            ->withoutOverlapping(30)
            ->appendOutputTo(storage_path('logs/apkuk-sync.log'));

        $schedule->command('keypoint:sync --scheduled')
            ->cron('10,25,40,55 * * * *')
            ->withoutOverlapping(30)
            ->appendOutputTo(storage_path('logs/keypoint-sync.log'));
    }
}
