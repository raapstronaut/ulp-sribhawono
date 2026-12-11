<?php

namespace App\Console\Commands;

use App\Services\Ml\Dataset\CodeIdentity;
use App\Services\Ml\Experiment\DatasetArtifactValidator;
use App\Services\Ml\Experiment\InvalidDatasetException;
use App\Services\Ml\Experiment\RetrospectiveExperimentPlanner;
use Illuminate\Console\Command;

/**
 * ML-01: validasi dataset (fail-closed) dan rencana eksperimen retrospektif. Hanya membaca artefak
 * dataset privat; tidak menyentuh database, tidak melatih model, tidak menghitung metrik.
 */
final class PlanMlExperiment extends Command
{
    protected $signature = 'ml:experiment-plan
        {dataset_version : Folder di storage/app/private/ml-datasets}
        {--features= : Daftar fitur dipisah koma (default: seluruh allowlist)}
        {--write : Simpan plan.json ke storage/app/private/ml-experiments/<experiment_id>}';

    protected $description = 'Validasi dataset ML-01 dan susun rencana eksperimen retrospektif (tanpa training)';

    public function handle(DatasetArtifactValidator $validator, RetrospectiveExperimentPlanner $planner): int
    {
        $version = (string) $this->argument('dataset_version');
        if (preg_match('/^ml01-bsw-[0-9a-z-]+-[0-9a-f]{12}$/', $version) !== 1) {
            $this->error('Format dataset_version tidak sah.');

            return self::FAILURE;
        }
        $features = filled($this->option('features')) ? array_values(array_filter(array_map('trim', explode(',', (string) $this->option('features'))))) : null;

        try {
            $dataset = $validator->validate(storage_path('app/private/ml-datasets/'.$version));
            $plan = $planner->plan($dataset, $features, CodeIdentity::capture());
        } catch (InvalidDatasetException $e) {
            $this->error('Ditolak (fail-closed): '.$e->getMessage());

            return self::FAILURE;
        }

        $this->table(['Fold', 'Latih as_of', 'Baris latih', 'Purge (minggu)', 'Uji as_of', 'Baris uji'], array_map(fn (array $f) => [
            $f['fold'], $f['train_as_of']['from'].' s.d. '.$f['train_as_of']['to'], $f['train_rows'],
            count($f['purged_as_of']), $f['test_as_of']['from'].' s.d. '.$f['test_as_of']['to'], $f['test_rows'],
        ], $plan['folds']));
        $this->line('experiment_id '.$plan['experiment_id']);
        $this->line('fitur: '.implode(', ', $plan['identity']['features']));

        if ($this->option('write')) {
            $dir = storage_path('app/private/ml-experiments/'.$plan['experiment_id']);
            if (! is_dir($dir) && ! mkdir($dir, 0700, true)) {
                $this->error('Folder eksperimen tidak dapat dibuat.');

                return self::FAILURE;
            }
            file_put_contents($dir.'/plan.json', json_encode($plan, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n");
            $this->info('Rencana disimpan: '.$dir);
        }
        $this->warn('RETROSPECTIVE_RESEARCH: bukan validasi point-in-time; training_ready = false; tidak ada model yang dilatih.');

        return self::SUCCESS;
    }
}
