<?php

namespace App\Console\Commands;

use App\Services\Apkuk\SectionPoskoMap;
use App\Services\ApkukCandidateService;
use App\Services\Ml\Experiment\DatasetArtifactValidator;
use App\Services\Ml\Experiment\InvalidDatasetException;
use App\Services\Ml\Shadow\ApkukShadowComparison;
use App\Services\Ml\Shadow\SectionRiskReplay;
use App\Services\Ml\Shadow\ShadowModelArtifact;
use App\Services\Vegetation\ReadOnlySnapshot;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Shadow comparison ranking kandidat WO APKUK (baseline generator vs skor risiko Section riset).
 * Database hanya dibaca di dalam ReadOnlySnapshot (READ ONLY, selalu rollback). Tidak menulis WO,
 * skor prioritas, atau jadwal. Hasil lengkap (berisi ID kandidat) hanya ke storage privat.
 */
final class CompareShadowRanking extends Command
{
    protected $signature = 'ml:shadow-compare
        {dataset_version : Dataset yang sama dengan data latih model}
        {model_id : Artefak di storage/app/private/ml-models}
        {--max-gap-days=14 : Selisih maksimum minggu skor terhadap observasi kandidat (parameter riset)}
        {--write : Simpan hasil ke storage/app/private/ml-shadow}';

    protected $description = 'Shadow comparison ranking APKUK (EXPERIMENTAL — NOT APPROVED FOR OPERATIONS)';

    public function handle(DatasetArtifactValidator $validator, SectionRiskReplay $replay, ApkukShadowComparison $comparison, ApkukCandidateService $candidates): int
    {
        $version = (string) $this->argument('dataset_version');
        $maxGap = filter_var($this->option('max-gap-days'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 60]]);
        if (preg_match('/^ml01-bsw-[0-9a-z-]+-[0-9a-f]{12}$/', $version) !== 1 || $maxGap === false) {
            $this->error('Format dataset_version atau --max-gap-days tidak sah.');

            return self::FAILURE;
        }

        try {
            $dataset = $validator->validate(storage_path('app/private/ml-datasets/'.$version));
            $artifact = ShadowModelArtifact::read(storage_path(), (string) $this->argument('model_id'));
            $scores = $replay->score($dataset, $artifact);
        } catch (InvalidDatasetException $e) {
            $this->error('Ditolak (fail-closed): '.$e->getMessage());

            return self::FAILURE;
        }

        $observedAt = CarbonImmutable::now();
        $result = ReadOnlySnapshot::run(DB::connection(), fn () => $comparison->compare($candidates->evaluate(), SectionPoskoMap::load(), $scores, $observedAt, $maxGap));

        $this->warn('EXPERIMENTAL — NOT APPROVED FOR OPERATIONS · SHADOW_RESEARCH_ONLY');
        $p = $result['provenance'];
        $this->line("model {$p['model_id']} · dataset {$p['dataset_version']} · cutoff {$p['training_cutoff']} · minggu skor {$p['score_as_of']} · selisih {$p['observation_gap_days']} hari · status {$result['status']}");
        $c = $result['cohort'];
        $this->line("kandidat {$c['candidates_total']} · sah {$c['eligible']} · berskor {$c['scored']} · tanpa skor: ".json_encode($c['unscored_by_reason'], JSON_UNESCAPED_UNICODE));
        $this->table(['Posko', 'Berskor', 'Section', 'Overlap top-K LR', 'Overlap top-K aturan'], array_map(fn (array $r) => [
            $r['posko'], $r['scored_candidates'], $r['distinct_sections'],
            isset($r['shadow']['logistic_regression']) ? $r['shadow']['logistic_regression']['top_k_overlap_with_baseline'].'/'.min($r['k'], $r['scored_candidates']) : 'n/a',
            isset($r['shadow']['frequency_rule']) ? $r['shadow']['frequency_rule']['top_k_overlap_with_baseline'].'/'.min($r['k'], $r['scored_candidates']) : 'n/a',
        ], $result['by_posko']));
        $this->line($result['score_semantics']);

        if ($this->option('write')) {
            $dir = storage_path('app/private/ml-shadow');
            if (! is_dir($dir) && ! mkdir($dir, 0700, true)) {
                $this->error('Folder hasil tidak dapat dibuat.');

                return self::FAILURE;
            }
            $file = $dir.'/'.$p['model_id'].'-'.$observedAt->format('Ymd\THis').'.json';
            file_put_contents($file, json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n");
            $this->info('Hasil privat (di luar Git): '.$file);
        }

        return self::SUCCESS;
    }
}
