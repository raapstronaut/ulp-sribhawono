<?php

namespace Tests\Feature\Ml;

use App\Services\Ml\Dataset\DatasetParameters;
use App\Services\Ml\Dataset\DatasetSnapshotWriter;
use App\Services\Ml\Dataset\SectionWeekDatasetBuilder as B;
use App\Services\Ml\Dataset\TemporalEvaluationContract;
use App\Services\Ml\Experiment\DatasetArtifactValidator;
use App\Services\Ml\Experiment\InvalidDatasetException;
use App\Services\Ml\Experiment\RetrospectiveExperimentPlanner;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Kontrak eksperimen retrospektif ML-01: validasi dataset fail-closed, allowlist fitur, split
 * rolling-origin dengan purge, tanpa overlap, reproducible. Tidak ada training.
 */
class RetrospectiveExperimentPlanTest extends TestCase
{
    private string $base;

    protected function setUp(): void
    {
        parent::setUp();
        $this->base = sys_get_temp_dir().DIRECTORY_SEPARATOR.'ulp-ml-exp-'.uniqid();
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

    /** Dataset sintetis dengan histori matang panjang, ditulis oleh writer asli. */
    private function dataset(string $through = '2026-09-30'): string
    {
        $sections = [['section_id' => 'A|REOG', 'section_key' => 'A', 'penyulang' => 'REOG'], ['section_id' => 'B|REOG', 'section_key' => 'B', 'penyulang' => 'REOG']];
        $events = [];
        $i = 0;
        for ($d = CarbonImmutable::parse('2025-10-01'); $d->lte(CarbonImmutable::parse($through)); $d = $d->addDays(6)) {
            $i++;
            $events[] = ['event_id' => 'E'.$i, 'date' => $d->toDateString(), 'cause' => $i % 3 === 0 ? B::CAUSE_BINATANG : B::CAUSE_OTHER,
                'section_id' => $i % 2 === 0 ? 'A|REOG' : 'B|REOG', 'penyulang' => 'REOG', 'resolution' => 'RESOLVED_KEYPOINT_PUSAT'];
        }
        $params = new DatasetParameters;
        $built = (new B)->build($events, $sections, $through, $params);
        $source = ['events' => $events, 'provenance' => ['apkuk_sync_runs' => ['runs' => 0]], 'source_quality' => [], 'data_through' => $through];

        return (new DatasetSnapshotWriter)->write($this->base.'/app/private/ml-datasets', $built, $source, $params, ['git_head' => null])['dir'];
    }

    /** Ubah satu berkas lalu perbarui manifest + sidecar secara konsisten (pemalsuan "rapi"). */
    private function rewrite(string $dir, string $file, callable $change): void
    {
        file_put_contents($dir.'/'.$file, $change(file_get_contents($dir.'/'.$file)));
        $manifest = json_decode(file_get_contents($dir.'/manifest.json'), true);
        if ($file !== 'manifest.json') {
            $manifest['files'][$file]['sha256'] = hash_file('sha256', $dir.'/'.$file);
        } else {
            $manifest = json_decode(file_get_contents($dir.'/manifest.json'), true);
        }
        $json = json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n";
        file_put_contents($dir.'/manifest.json', $json);
        file_put_contents($dir.'/manifest.sha256', hash('sha256', $json)."  manifest.json\n");
    }

    private function plan(string $dir, ?array $features = null): array
    {
        return (new RetrospectiveExperimentPlanner)->plan((new DatasetArtifactValidator)->validate($dir), $features, ['git_head' => null]);
    }

    public function test_valid_dataset_yields_purged_non_overlapping_reproducible_plan_without_training(): void
    {
        $dir = $this->dataset();
        $plan = $this->plan($dir);

        $this->assertFalse($plan['training_ready']);
        $this->assertFalse($plan['point_in_time_valid']);
        $this->assertFalse($plan['random_split_allowed']);
        $this->assertSame(RetrospectiveExperimentPlanner::featureAllowlist(new DatasetParameters), $plan['identity']['features']);
        $this->assertNotContains('label', $plan['identity']['features']);
        $this->assertNotContains('label_event_count', $plan['identity']['features']);
        $this->assertGreaterThanOrEqual(2, count($plan['folds']));
        $params = new DatasetParameters;
        $previousEnd = null;
        foreach ($plan['folds'] as $fold) {
            $this->assertLessThanOrEqual($fold['test_as_of']['from'], TemporalEvaluationContract::labelEnd($fold['train_as_of']['to'], $params));
            $this->assertNotEmpty($fold['purged_as_of']);
            $this->assertGreaterThan(0, $fold['train_rows']);
            $this->assertGreaterThan(0, $fold['test_rows']);
            $this->assertArrayNotHasKey('_train', $fold);
            if ($previousEnd !== null) {
                $this->assertGreaterThan($previousEnd, $fold['test_as_of']['from']);
            }
            $previousEnd = $fold['test_as_of']['to'];
        }
        $this->assertSame($plan, $this->plan($dir), 'Rencana deterministik untuk dataset dan fitur yang sama.');
        $this->assertNotSame($plan['experiment_id'], $this->plan($dir, ['month', 'binatang_30d'])['experiment_id']);
    }

    public function test_label_and_identity_columns_are_never_accepted_as_features(): void
    {
        $dir = $this->dataset();
        foreach (['label', 'label_event_count', 'label_status', 'as_of_date', 'section_id'] as $forbidden) {
            try {
                $this->plan($dir, ['month', $forbidden]);
                $this->fail("{$forbidden} diterima sebagai fitur.");
            } catch (InvalidDatasetException $e) {
                $this->assertStringContainsString('dilarang', $e->getMessage());
            }
        }
        $this->expectException(InvalidDatasetException::class);
        $this->plan($dir, ['month', 'fitur_karangan']);
    }

    /** Isi label pada satu baris IMMATURE (kolom tetap utuh). */
    public static function labelImmatureRow(string $csv): string
    {
        $lines = explode("\n", rtrim($csv, "\n"));
        $header = str_getcsv($lines[0], ',', '"', '');
        foreach ($lines as $n => $line) {
            $row = str_getcsv($line, ',', '"', '');
            if ($n > 0 && end($row) === 'IMMATURE') {
                $row[array_search('label', $header, true)] = '0';
                $lines[$n] = implode(',', $row);
                break;
            }
        }

        return implode("\n", $lines)."\n";
    }

    /** @return array<string, array{0: string, 1: callable, 2: string}> */
    public static function tampering(): array
    {
        return [
            'rows diubah tanpa manifest' => ['raw', fn (string $dir) => file_put_contents($dir.'/rows.csv', "rusak\n", FILE_APPEND), 'Hash rows.csv'],
            'manifest diubah tanpa sidecar' => ['raw', fn (string $dir) => file_put_contents($dir.'/manifest.json', str_replace('"training_ready": false', '"training_ready": true', file_get_contents($dir.'/manifest.json'))), 'manifest.sha256'],
            'sidecar hilang' => ['raw', fn (string $dir) => unlink($dir.'/manifest.sha256'), 'Berkas wajib'],
            'training_ready true (konsisten)' => ['manifest', fn (string $json) => str_replace('"training_ready": false', '"training_ready": true', $json), 'training_ready'],
            'dataset_kind lain (konsisten)' => ['manifest', fn (string $json) => str_replace('"dataset_kind": "RETROSPECTIVE_RESEARCH"', '"dataset_kind": "POINT_IN_TIME"', $json), 'RETROSPECTIVE_RESEARCH'],
            'schema lama (konsisten)' => ['manifest', fn (string $json) => str_replace('"schema_version": "ml01.section_week.v2"', '"schema_version": "ml01.section_week.v1"', $json), 'schema_version'],
            'label pada baris IMMATURE (konsisten)' => ['rows', fn (string $csv) => self::labelImmatureRow($csv), 'label tidak konsisten'],
            'header diubah (konsisten)' => ['rows', fn (string $csv) => preg_replace('/,label_status$/m', ',status', $csv, 1), 'Header rows.csv'],
        ];
    }

    #[DataProvider('tampering')]
    public function test_invalid_or_tampered_dataset_fails_closed(string $mode, callable $change, string $reason): void
    {
        $dir = $this->dataset();
        match ($mode) {
            'raw' => $change($dir),
            'manifest' => $this->rewrite($dir, 'manifest.json', $change),
            'rows' => $this->rewrite($dir, 'rows.csv', $change),
        };

        $this->expectException(InvalidDatasetException::class);
        $this->expectExceptionMessage($reason);
        $this->plan($dir);
    }

    public function test_short_history_fails_closed(): void
    {
        $dir = $this->dataset('2026-01-31');
        $this->expectException(InvalidDatasetException::class);
        $this->expectExceptionMessage('tidak cukup');
        $this->plan($dir);
    }

    public function test_command_plans_valid_dataset_and_rejects_bad_versions(): void
    {
        $version = basename($this->dataset());

        $this->artisan("ml:experiment-plan {$version} --write")->assertSuccessful()->expectsOutputToContain('experiment_id ml01-exp-');
        $plans = glob($this->base.'/app/private/ml-experiments/ml01-exp-*/plan.json');
        $this->assertCount(1, $plans);
        $this->assertFalse(json_decode(file_get_contents($plans[0]), true)['training_ready']);

        $this->artisan('ml:experiment-plan ../../../etc')->assertFailed()->expectsOutputToContain('tidak sah');
        $this->artisan('ml:experiment-plan ml01-bsw-2026-01-01-000000000000')->assertFailed()->expectsOutputToContain('fail-closed');
        $this->artisan("ml:experiment-plan {$version} --features=month,label")->assertFailed()->expectsOutputToContain('dilarang');
    }
}
