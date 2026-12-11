<?php

namespace App\Console\Commands;

use App\Services\Admin\ProductionPreflight;
use Illuminate\Console\Command;

/**
 * Preflight kesiapan produksi (manual, baca saja). Tidak menjalankan migration, sinkronisasi,
 * generator, atau scheduler, dan tidak mencetak secret. Exit 1 bila ada FAIL; dengan --strict juga
 * bila ada UNVERIFIED. Exit 0 BUKAN bukti siap produksi: lihat production_ready.
 */
final class ProductionPreflightCommand extends Command
{
    protected $signature = 'ops:preflight {--json : Keluaran JSON} {--strict : Exit 1 juga bila ada UNVERIFIED}';

    protected $description = 'Preflight kesiapan produksi (baca saja; PASS/FAIL/UNVERIFIED/NOT_APPLICABLE)';

    public function handle(ProductionPreflight $preflight): int
    {
        $result = $preflight->run();

        if ($this->option('json')) {
            $this->line(json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        } else {
            $this->table(['Status', 'Cakupan', 'Pemeriksaan', 'Rincian'], array_map(fn (array $c) => [$c['status'], $c['scope'], $c['label'], $c['detail']], $result['checks']));
            $s = $result['summary'];
            $this->line("Lingkungan {$result['environment']} · PASS {$s['PASS']} · FAIL {$s['FAIL']} · UNVERIFIED {$s['UNVERIFIED']} · NOT_APPLICABLE {$s['NOT_APPLICABLE']}");
            $this->line('Siap produksi: '.($result['production_ready'] ? 'YA' : 'TIDAK').($result['production'] ? '' : ' (bukan lingkungan produksi)')
                .($s['UNVERIFIED'] > 0 ? " · {$s['UNVERIFIED']} UNVERIFIED harus dibuktikan manual" : ''));
            $this->warn('Konfigurasi yang valid bukan bukti layanan produksi tersedia. Exit code 0 bukan bukti siap produksi.');
        }
        $s = $result['summary'];

        return $s[ProductionPreflight::FAIL] > 0 || ($this->option('strict') && $s[ProductionPreflight::UNVERIFIED] > 0) ? self::FAILURE : self::SUCCESS;
    }
}
