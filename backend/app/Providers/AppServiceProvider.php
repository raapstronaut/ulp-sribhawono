<?php

namespace App\Providers;

use App\Services\Apkuk\Generation\BaselineCandidateRanking;
use App\Services\Apkuk\Generation\CandidateRanking;
use App\Services\Ops\Backup\DatabaseDumper;
use App\Services\Ops\Backup\PgDumpDumper;
use App\Services\Pasila\P0CandidateStrategy;
use App\Services\Pasila\PasilaSectionStrategy;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Strategi peringkat kandidat WO APKUK. Baseline rule-based sampai model ML terlatih tersedia.
        $this->app->bind(CandidateRanking::class, BaselineCandidateRanking::class);

        // Dump database untuk backup (ops:backup); test memakai dumper sintetis.
        $this->app->bind(DatabaseDumper::class, PgDumpDumper::class);

        // Strategi rekomendasi Section PASILA, dipilih lewat konfigurasi (baseline rotasi).
        $this->app->bind(PasilaSectionStrategy::class, fn ($app) => $app->make(config('pasila.section_strategy')));

        // Strategi usulan P0 SYSTEM; default menandai belum siap (tanpa usulan otomatis).
        $this->app->bind(P0CandidateStrategy::class, fn ($app) => $app->make(config('pasila.p0_strategy')));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Login aplikasi lapangan: batas per IP sama seperti sebelumnya (6/menit), ditambah batas per
        // username agar IP yang dipalsukan/berganti tidak dapat menebak kata sandi satu akun tanpa batas.
        // Username bukan teks (mis. array) tidak boleh menyebabkan 500; validasi login yang menolaknya.
        RateLimiter::for('mobile-login', function (Request $request): array {
            $username = $request->input('username');
            $username = is_string($username) ? mb_strtolower(trim($username)) : '';

            return [
                Limit::perMinute(6)->by('ip:'.$request->ip()),
                Limit::perMinute(10)->by('user:'.hash('sha256', $username)),
            ];
        });
    }
}
