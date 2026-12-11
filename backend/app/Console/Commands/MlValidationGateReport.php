<?php

namespace App\Console\Commands;

use App\Services\Ml\Validation\MlValidationGate;
use App\Services\Vegetation\ReadOnlySnapshot;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Laporan gerbang validasi ML berikutnya. BACA SAJA: transaksi READ ONLY, tanpa artefak,
 * tanpa pelatihan. training_ready dan point_in_time_valid selalu false.
 */
class MlValidationGateReport extends Command
{
    protected $signature = 'ml:validation-gate {--json : Keluaran JSON}';

    protected $description = 'Laporan syarat validasi ML berikutnya (baca saja, tidak melatih, tidak menulis artefak)';

    public function handle(MlValidationGate $gate): int
    {
        $report = ReadOnlySnapshot::run(DB::connection(), fn () => $gate->evaluate(storage_path()));

        if ($this->option('json')) {
            $this->line(json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }

        $this->table(['Syarat', 'Status', 'Catatan'], array_map(
            fn (string $key, array $c) => [$key, $c['status'], $c['note']],
            array_keys($report['criteria']), $report['criteria'],
        ));
        $this->table(['Tujuan', 'Status', 'Kebutuhan'], array_map(
            fn (string $key, array $p) => [$key, $p['status'], implode('; ', $p['needs'])],
            array_keys($report['purposes']), $report['purposes'],
        ));
        $this->line('training_ready=false point_in_time_valid=false operational_approved=false; ambang angka = USULAN_SEMENTARA, belum disahkan.');

        return self::SUCCESS;
    }
}
