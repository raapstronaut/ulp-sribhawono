<?php

namespace App\Console\Commands;

use App\Services\Ml\Dataset\CodeIdentity;
use App\Services\Ml\Experiment\BaselineExperimentRunner;
use App\Services\Ml\Experiment\DatasetArtifactValidator;
use App\Services\Ml\Experiment\InvalidDatasetException;
use App\Services\Ml\Experiment\RetrospectiveExperimentPlanner;
use Illuminate\Console\Command;

/**
 * ML-02: jalankan eksperimen baseline retrospektif dari dataset ML-01 yang tervalidasi.
 * EXPERIMENTAL — NOT APPROVED FOR OPERATIONS. Hanya membaca artefak dataset privat; tidak
 * menyentuh database, tidak menyimpan model ke jalur operasional, tidak mengubah training_ready.
 */
final class RunMlBaselineExperiment extends Command
{
    protected $signature = 'ml:experiment-run
        {dataset_version : Folder di storage/app/private/ml-datasets}
        {--write : Simpan results-ml02.json ke storage/app/private/ml-experiments/<experiment_id>}';

    protected $description = 'ML-02: eksperimen baseline retrospektif (EXPERIMENTAL — NOT APPROVED FOR OPERATIONS)';

    public function handle(DatasetArtifactValidator $validator, RetrospectiveExperimentPlanner $planner, BaselineExperimentRunner $runner): int
    {
        $version = (string) $this->argument('dataset_version');
        if (preg_match('/^ml01-bsw-[0-9a-z-]+-[0-9a-f]{12}$/', $version) !== 1) {
            $this->error('Format dataset_version tidak sah.');

            return self::FAILURE;
        }

        try {
            $dataset = $validator->validate(storage_path('app/private/ml-datasets/'.$version));
            $code = CodeIdentity::capture();
            $plan = $planner->plan($dataset, null, $code);
            $result = $runner->run($dataset, $plan, $code);
        } catch (InvalidDatasetException $e) {
            $this->error('Ditolak (fail-closed): '.$e->getMessage());

            return self::FAILURE;
        }

        $this->warn(BaselineExperimentRunner::STATUS);
        $fmt = fn (?float $v) => $v === null ? 'n/a' : number_format($v, 3);
        foreach ($result['folds'] as $fold) {
            $this->line(sprintf('Fold %d: latih %d baris (prev %s), uji %d baris (prev %s), %d minggu uji, purge %d minggu',
                $fold['fold'], $fold['train_rows'], $fmt($fold['train_prevalence']), $fold['test_rows'], $fmt($fold['test_prevalence']), $fold['test_weeks'], $fold['purged_weeks']));
            $this->table(['Model', 'AP', 'ROC-AUC', 'Brier', 'Ambang', 'Prec@ambang', 'Recall@ambang', 'P@'.BaselineExperimentRunner::PRECISION_AT_K.' (rata2 minggu)', 'R@'.BaselineExperimentRunner::PRECISION_AT_K],
                array_map(fn (string $name, array $m) => [
                    $name, $fmt($m['average_precision']['value']), $fmt($m['roc_auc']['value']), $fmt($m['brier']),
                    $fmt($m['at_threshold']['threshold']), $fmt($m['at_threshold']['precision']), $fmt($m['at_threshold']['recall']),
                    $fmt($m['at_k']['mean_precision']), $fmt($m['at_k']['mean_recall']),
                ], array_keys($fold['models']), $fold['models']));
        }
        $this->line('run_id '.$result['run_id'].' · experiment_id '.$result['experiment_id'].' · results_sha256 '.$result['results_sha256']);

        if ($this->option('write')) {
            $dir = storage_path('app/private/ml-experiments/'.$result['experiment_id']);
            if (! is_dir($dir) && ! mkdir($dir, 0700, true)) {
                $this->error('Folder eksperimen tidak dapat dibuat.');

                return self::FAILURE;
            }
            file_put_contents($dir.'/results-ml02.json', json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n");
            $this->info('Hasil disimpan (privat, di luar Git): '.$dir);
        }
        $this->warn('training_ready=false · point_in_time_valid=false · operational_approved=false. Jangan dipakai untuk keputusan operasional.');

        return self::SUCCESS;
    }
}
