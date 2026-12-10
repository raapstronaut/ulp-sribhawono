<?php

namespace Tests\Feature\Ml;

use App\Services\Ml\Dataset\DatasetParameters;
use App\Services\Ml\Dataset\DatasetSnapshotWriter;
use App\Services\Ml\Dataset\SectionWeekDatasetBuilder as B;
use App\Services\Ml\Experiment\BaselineExperimentRunner;
use App\Services\Ml\Experiment\DatasetArtifactValidator;
use App\Services\Ml\Experiment\InvalidDatasetException;
use App\Services\Ml\Experiment\RetrospectiveExperimentPlanner;
use Carbon\CarbonImmutable;
use Tests\TestCase;

/**
 * ML-02: runner baseline retrospektif. EXPERIMENTAL — NOT APPROVED FOR OPERATIONS.
 * Memastikan fold dari rencana, fitting hanya pada latih, determinisme, flag tetap false,
 * dan penolakan fail-closed.
 */
class BaselineExperimentRunTest extends TestCase
{
    private string $base;

    protected function setUp(): void
    {
        parent::setUp();
        $this->base = sys_get_temp_dir().DIRECTORY_SEPARATOR.'ulp-ml02-'.uniqid();
        mkdir($this->base.'/app/private/ml-datasets', 0700, true);
        $this->app->useStoragePath($this->base);
    }

    protected function tearDown(): void
    {
        $this->deleteTree($this->base);
        parent::tearDown();
    }

    private function deleteTree(string $dir): void
    {
        foreach (glob($dir.'/{,.}[!.,!..]*', GLOB_BRACE) ?: [] as $path) {
            is_dir($path) ? $this->deleteTree($path) : unlink($path);
        }
        @rmdir($dir);
    }

    /** Dataset sintetis (tiga Section) ditulis oleh writer asli. */
    private function dataset(): string
    {
        $sections = [];
        foreach (['A', 'B', 'C'] as $s) {
            $sections[] = ['section_id' => $s.'|REOG', 'section_key' => $s, 'penyulang' => 'REOG'];
        }
        $events = [];
        $i = 0;
        for ($d = CarbonImmutable::parse('2025-10-01'); $d->lte(CarbonImmutable::parse('2026-09-30')); $d = $d->addDays(5)) {
            $i++;
            $events[] = ['event_id' => 'E'.$i, 'date' => $d->toDateString(), 'cause' => $i % 3 === 0 || $i % 7 === 0 ? B::CAUSE_BINATANG : B::CAUSE_OTHER,
                'section_id' => ['A', 'B', 'C'][$i % 3 === 0 ? 0 : ($i % 2)].'|REOG', 'penyulang' => 'REOG', 'resolution' => 'RESOLVED_KEYPOINT_PUSAT'];
        }
        $params = new DatasetParameters;
        $built = (new B)->build($events, $sections, '2026-09-30', $params);
        $source = ['events' => $events, 'provenance' => ['apkuk_sync_runs' => ['runs' => 0]], 'source_quality' => [], 'data_through' => '2026-09-30'];

        return (new DatasetSnapshotWriter)->write($this->base.'/app/private/ml-datasets', $built, $source, $params, ['git_head' => null])['dir'];
    }

    /** @return array{0: array<string, mixed>, 1: array<string, mixed>} */
    private function loaded(string $dir): array
    {
        $dataset = (new DatasetArtifactValidator)->validate($dir);

        return [$dataset, (new RetrospectiveExperimentPlanner)->plan($dataset, null, ['git_head' => null])];
    }

    public function test_runs_every_comparator_on_plan_folds_with_flags_false_and_reproducible_output(): void
    {
        [$dataset, $plan] = $this->loaded($this->dataset());
        $first = (new BaselineExperimentRunner)->run($dataset, $plan, ['extractor_sources_sha256' => 'x']);
        $second = (new BaselineExperimentRunner)->run($dataset, $plan, ['extractor_sources_sha256' => 'x']);

        $this->assertSame($first['results_sha256'], $second['results_sha256']);
        $this->assertSame($first['run_id'], $second['run_id']);
        $this->assertSame(BaselineExperimentRunner::STATUS, $first['status']);
        $this->assertFalse($first['training_ready']);
        $this->assertFalse($first['point_in_time_valid']);
        $this->assertFalse($first['operational_approved']);
        $this->assertSame(0, $first['config']['seed']);
        $this->assertCount(count($plan['folds']), $first['folds']);
        foreach ($first['folds'] as $k => $fold) {
            $this->assertSame($plan['folds'][$k]['train_rows'], $fold['train_rows']);
            $this->assertSame($plan['folds'][$k]['test_rows'], $fold['test_rows']);
            $this->assertSame(['prevalence', 'frequency_rule', 'logistic_regression', 'decision_tree'], array_keys($fold['models']));
            // Baseline prevalensi: skor konstan → AP = prevalensi uji, AUC = 0,5 (bila terdefinisi).
            $prevalence = $fold['models']['prevalence'];
            if ($fold['test_positives'] > 0) {
                $this->assertEqualsWithDelta($fold['test_prevalence'], $prevalence['average_precision']['value'], 1e-12);
            }
            if ($prevalence['roc_auc']['value'] !== null) {
                $this->assertEqualsWithDelta(0.5, $prevalence['roc_auc']['value'], 1e-12);
            }
        }
        foreach ($first['config']['transformed_features'] as $name) {
            foreach (RetrospectiveExperimentPlanner::FORBIDDEN_FEATURES as $forbidden) {
                $this->assertNotSame($forbidden, preg_replace('/^log1p_/', '', $name));
            }
            $this->assertStringNotContainsString('label', $name);
        }
    }

    public function test_preprocessing_model_and_threshold_use_training_rows_only(): void
    {
        [$dataset, $plan] = $this->loaded($this->dataset());
        $before = (new BaselineExperimentRunner)->run($dataset, $plan, []);
        $split = (new RetrospectiveExperimentPlanner)->splits($dataset, $plan);

        // Ubah fitur dan label baris uji fold 1 secara ekstrem: apa pun yang dipelajari dari latih
        // (koefisien, struktur pohon, bucket aturan) harus tetap sama.
        foreach ($split[1]['test'] as $i) {
            $dataset['rows'][$i]['all_causes_90d'] = '999';
            $dataset['rows'][$i]['days_since_last_binatang'] = '1';
            $dataset['rows'][$i]['label'] = $dataset['rows'][$i]['label'] === '1' ? '0' : '1';
        }
        $after = (new BaselineExperimentRunner)->run($dataset, $plan, []);

        $learned = fn (array $run) => [
            array_map(fn (array $m) => $m['model_info'], $run['folds'][0]['models']),
            array_map(fn (array $m) => $m['at_threshold']['threshold'], $run['folds'][0]['models']),
            $run['folds'][0]['train_prevalence'],
        ];
        $this->assertSame($learned($before), $learned($after));
        $this->assertNotSame($before['folds'][0]['test_positives'], $after['folds'][0]['test_positives']);
    }

    public function test_mismatched_plan_or_missing_rule_feature_fails_closed(): void
    {
        [$dataset, $plan] = $this->loaded($this->dataset());

        $tampered = $plan;
        $tampered['folds'][0]['test_row_indices_sha256'] = str_repeat('0', 64);
        try {
            (new BaselineExperimentRunner)->run($dataset, $tampered, []);
            $this->fail('Rencana yang tidak cocok harus ditolak.');
        } catch (InvalidDatasetException $e) {
            $this->assertStringContainsString('tidak cocok dengan rencana', $e->getMessage());
        }

        $other = $plan;
        $other['identity']['dataset_content_sha256'] = str_repeat('a', 64);
        $this->expectException(InvalidDatasetException::class);
        (new BaselineExperimentRunner)->run($dataset, $other, []);
    }

    public function test_rule_baseline_requires_a_binatang_window_feature(): void
    {
        [$dataset] = $this->loaded($this->dataset());
        $plan = (new RetrospectiveExperimentPlanner)->plan($dataset, ['month', 'all_causes_90d'], ['git_head' => null]);

        $this->expectExceptionMessage('binatang_<N>d');
        (new BaselineExperimentRunner)->run($dataset, $plan, []);
    }

    public function test_command_writes_private_results_with_status_and_rejects_bad_versions(): void
    {
        $version = basename($this->dataset());

        $this->artisan("ml:experiment-run {$version} --write")->assertSuccessful()
            ->expectsOutputToContain('EXPERIMENTAL — NOT APPROVED FOR OPERATIONS')
            ->expectsOutputToContain('operational_approved=false');
        $files = glob($this->base.'/app/private/ml-experiments/ml01-exp-*/results-ml02.json');
        $this->assertCount(1, $files);
        $saved = json_decode(file_get_contents($files[0]), true);
        $this->assertSame(BaselineExperimentRunner::STATUS, $saved['status']);
        $this->assertFalse($saved['operational_approved']);
        $this->assertStringNotContainsString('REOG', file_get_contents($files[0]), 'Hasil hanya agregat: tanpa identitas Section/Penyulang.');

        $this->artisan('ml:experiment-run ../../../etc')->assertFailed()->expectsOutputToContain('tidak sah');
        $this->artisan('ml:experiment-run ml01-bsw-2026-01-01-000000000000')->assertFailed()->expectsOutputToContain('fail-closed');
    }
}
