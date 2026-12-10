<?php

namespace App\Console\Commands;

use App\Services\Ml\Dataset\CodeIdentity;
use App\Services\Ml\Experiment\DatasetArtifactValidator;
use App\Services\Ml\Experiment\InvalidDatasetException;
use App\Services\Ml\Shadow\ShadowModelArtifact;
use Illuminate\Console\Command;

/**
 * Melatih model riset SHADOW_RESEARCH_ONLY dengan training cutoff eksplisit dari dataset ML-01
 * yang tervalidasi. Hanya membaca artefak dataset privat; tidak menyentuh database.
 */
final class TrainShadowModel extends Command
{
    protected $signature = 'ml:shadow-train
        {dataset_version : Folder di storage/app/private/ml-datasets}
        {--cutoff= : Training cutoff YYYY-MM-DD (wajib; label latih berakhir paling lambat tanggal ini)}';

    protected $description = 'Latih model riset shadow (EXPERIMENTAL — NOT APPROVED FOR OPERATIONS)';

    public function handle(DatasetArtifactValidator $validator): int
    {
        $version = (string) $this->argument('dataset_version');
        if (preg_match('/^ml01-bsw-[0-9a-z-]+-[0-9a-f]{12}$/', $version) !== 1) {
            $this->error('Format dataset_version tidak sah.');

            return self::FAILURE;
        }
        if (! filled($this->option('cutoff'))) {
            $this->error('--cutoff wajib diisi secara eksplisit.');

            return self::FAILURE;
        }

        try {
            $dataset = $validator->validate(storage_path('app/private/ml-datasets/'.$version));
            $artifact = ShadowModelArtifact::train($dataset, (string) $this->option('cutoff'), CodeIdentity::capture());
            $dir = ShadowModelArtifact::write(storage_path(), $artifact);
        } catch (InvalidDatasetException $e) {
            $this->error('Ditolak (fail-closed): '.$e->getMessage());

            return self::FAILURE;
        }

        $this->warn($artifact['status']);
        $this->line(sprintf('model_id %s · cutoff %s · latih %d baris (%d positif), as_of %s s.d. %s',
            $artifact['model_id'], $artifact['training_cutoff'], $artifact['training_rows'], $artifact['training_positives'],
            $artifact['training_as_of']['from'], $artifact['training_as_of']['to']));
        $this->info('Artefak privat (di luar Git): '.$dir);
        $this->warn('SHADOW_RESEARCH_ONLY · training_ready=false · point_in_time_valid=false · operational_approved=false.');

        return self::SUCCESS;
    }
}
