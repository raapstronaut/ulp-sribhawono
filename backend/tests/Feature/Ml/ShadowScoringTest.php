<?php

namespace Tests\Feature\Ml;

use App\Services\Ml\Dataset\DatasetParameters;
use App\Services\Ml\Dataset\DatasetSnapshotWriter;
use App\Services\Ml\Dataset\SectionWeekDatasetBuilder as B;
use App\Services\Ml\Experiment\DatasetArtifactValidator;
use App\Services\Ml\Experiment\InvalidDatasetException;
use App\Services\Ml\Shadow\SectionRiskReplay;
use App\Services\Ml\Shadow\ShadowModelArtifact;
use Carbon\CarbonImmutable;
use Tests\TestCase;

/**
 * Shadow scoring (SHADOW_RESEARCH_ONLY): model riset dengan training cutoff eksplisit, artefak
 * fail-closed, dan replay skor Section yang menolak snapshot/model tidak kompatibel.
 */
class ShadowScoringTest extends TestCase
{
    private string $base;

    protected function setUp(): void
    {
        parent::setUp();
        $this->base = sys_get_temp_dir().DIRECTORY_SEPARATOR.'ulp-shadow-'.uniqid();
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

    private const SECTIONS = ['A', 'B', 'C', 'D', 'E', 'F', 'G', 'H'];

    /** @return array<string, mixed> dataset sintetis tervalidasi (delapan Section, dua tahun kejadian) */
    private function dataset(): array
    {
        $sections = [];
        foreach (self::SECTIONS as $s) {
            $sections[] = ['section_id' => $s.'|REOG', 'section_key' => $s, 'penyulang' => 'REOG'];
        }
        $events = [];
        $i = 0;
        for ($d = CarbonImmutable::parse('2024-10-01'); $d->lte(CarbonImmutable::parse('2026-09-30')); $d = $d->addDays(2)) {
            $i++;
            // Section awal lebih sering BINATANG agar ada sinyal; urutan deterministik.
            $section = self::SECTIONS[($i * 5) % count(self::SECTIONS)];
            $binatang = ($i % 3 === 0 && ord($section) < ord('E')) || $i % 11 === 0;
            $events[] = ['event_id' => 'E'.$i, 'date' => $d->toDateString(), 'cause' => $binatang ? B::CAUSE_BINATANG : B::CAUSE_OTHER,
                'section_id' => $section.'|REOG', 'penyulang' => 'REOG', 'resolution' => 'RESOLVED_KEYPOINT_PUSAT'];
        }
        $params = new DatasetParameters;
        $built = (new B)->build($events, $sections, '2026-09-30', $params);
        $source = ['events' => $events, 'provenance' => ['apkuk_sync_runs' => ['runs' => 0]], 'source_quality' => [], 'data_through' => '2026-09-30'];
        $dir = (new DatasetSnapshotWriter)->write($this->base.'/app/private/ml-datasets', $built, $source, $params, ['git_head' => null])['dir'];

        return (new DatasetArtifactValidator)->validate($dir);
    }

    private function cutoff(array $dataset): string
    {
        // Cutoff di tengah rentang agar sebagian baris matang berada setelah cutoff.
        $asOf = array_values(array_unique(array_column($dataset['rows'], 'as_of_date')));
        sort($asOf);

        return $asOf[intdiv(count($asOf) * 3, 4)];
    }

    private function horizonEnd(array $dataset, string $asOf): string
    {
        return CarbonImmutable::parse($asOf)->addDays($dataset['params']->horizonDays)->toDateString();
    }

    private static function now(): CarbonImmutable
    {
        return CarbonImmutable::parse('2026-12-11T00:00:00+00:00');
    }

    public function test_training_uses_only_rows_whose_label_window_ends_by_cutoff(): void
    {
        $dataset = $this->dataset();
        $cutoff = $this->cutoff($dataset);
        $artifact = ShadowModelArtifact::train($dataset, $cutoff, ['extractor_sources_sha256' => 'x'], self::now());

        $expected = array_filter($dataset['rows'], fn (array $r) => $r['label_status'] === B::LABEL_MATURE && $r['feature_window_complete'] === '1'
            && $r['label'] !== '' && $this->horizonEnd($dataset, $r['as_of_date']) <= $cutoff);
        $this->assertSame(count($expected), $artifact['training_rows']);
        $this->assertLessThanOrEqual($cutoff, $this->horizonEnd($dataset, $artifact['training_as_of']['to']));
        $this->assertSame(ShadowModelArtifact::PURPOSE, $artifact['purpose']);
        $this->assertFalse($artifact['training_ready']);
        $this->assertFalse($artifact['point_in_time_valid']);
        $this->assertFalse($artifact['operational_approved']);
        $this->assertMatchesRegularExpression('/^ml-shadow-[0-9a-f]{16}$/', $artifact['model_id']);

        // Data setelah cutoff (fitur maupun label) tidak boleh memengaruhi model.
        $mutated = $dataset;
        foreach ($mutated['rows'] as $i => $r) {
            if ($this->horizonEnd($dataset, $r['as_of_date']) > $cutoff) {
                $mutated['rows'][$i]['label'] = $r['label'] === '1' ? '0' : '1';
                $mutated['rows'][$i]['all_causes_90d'] = '999';
            }
        }
        $again = ShadowModelArtifact::train($mutated, $cutoff, ['extractor_sources_sha256' => 'x'], self::now());
        $this->assertSame($artifact['models'], $again['models']);
        $this->assertSame($artifact['artifact_sha256'], $again['artifact_sha256']);
    }

    public function test_invalid_or_future_cutoff_is_rejected(): void
    {
        $dataset = $this->dataset();
        foreach (['2026-02-30', '30-09-2026', '2026-10-01'] as $cutoff) {
            try {
                ShadowModelArtifact::train($dataset, $cutoff, [], self::now());
                $this->fail("Cutoff {$cutoff} seharusnya ditolak.");
            } catch (InvalidDatasetException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_artifact_round_trips_and_tampering_is_rejected(): void
    {
        $dataset = $this->dataset();
        $artifact = ShadowModelArtifact::train($dataset, $this->cutoff($dataset), [], self::now());
        $dir = ShadowModelArtifact::write($this->base, $artifact);

        $this->assertSame($artifact['artifact_sha256'], ShadowModelArtifact::read($this->base, $artifact['model_id'])['artifact_sha256']);

        foreach (['../x', 'ml-shadow-XYZ', 'ml-shadow-0000000000000000'] as $bad) {
            try {
                ShadowModelArtifact::read($this->base, $bad);
                $this->fail("model_id {$bad} seharusnya ditolak.");
            } catch (InvalidDatasetException) {
                $this->addToAssertionCount(1);
            }
        }

        $original = file_get_contents($dir.'/model.json');
        // Ubah isi tanpa memperbarui hash berkas → ditolak.
        file_put_contents($dir.'/model.json', str_replace('"operational_approved": false', '"operational_approved": true', $original));
        $this->assertRejected($artifact['model_id'], 'Hash berkas');

        // Hash berkas diperbarui, tetapi artifact_sha256 isi tidak → tetap ditolak.
        $tampered = str_replace('"operational_approved": false', '"operational_approved": true', $original);
        file_put_contents($dir.'/model.json', $tampered);
        file_put_contents($dir.'/model.sha256', hash('sha256', $tampered)."  model.json\n");
        $this->assertRejected($artifact['model_id'], 'artifact_sha256');
    }

    private function assertRejected(string $modelId, string $needle): void
    {
        try {
            ShadowModelArtifact::read($this->base, $modelId);
            $this->fail('Artefak yang diubah seharusnya ditolak.');
        } catch (InvalidDatasetException $e) {
            $this->assertStringContainsString($needle, $e->getMessage());
        }
    }

    public function test_replay_scores_the_last_complete_week_on_or_before_cutoff(): void
    {
        $dataset = $this->dataset();
        $cutoff = $this->cutoff($dataset);
        $artifact = ShadowModelArtifact::train($dataset, $cutoff, [], self::now());
        $replay = (new SectionRiskReplay)->score($dataset, $artifact);

        $complete = array_filter($dataset['rows'], fn (array $r) => $r['feature_window_complete'] === '1' && $r['as_of_date'] <= $cutoff);
        $this->assertSame(max(array_column($complete, 'as_of_date')), $replay['score_as_of']);
        $this->assertLessThanOrEqual($cutoff, $replay['score_as_of']);
        $this->assertSame(array_map(fn (string $x) => $x.'|REOG', self::SECTIONS), array_keys($replay['sections']));
        foreach ($replay['sections'] as $score) {
            foreach (['logistic_regression', 'frequency_rule'] as $model) {
                $this->assertGreaterThan(0.0, $score[$model]);
                $this->assertLessThan(1.0, $score[$model]);
            }
        }
        $this->assertStringContainsString('Bukan probabilitas gangguan per tiang', $replay['score_semantics']);

        // Fitur minggu setelah minggu skor tidak memengaruhi skor.
        $mutated = $dataset;
        foreach ($mutated['rows'] as $i => $r) {
            if ($r['as_of_date'] > $replay['score_as_of']) {
                $mutated['rows'][$i]['all_causes_90d'] = '999';
                $mutated['rows'][$i]['binatang_90d'] = '999';
            }
        }
        $this->assertSame($replay['sections'], (new SectionRiskReplay)->score($mutated, $artifact)['sections']);
    }

    public function test_replay_rejects_incompatible_snapshot_or_model(): void
    {
        $dataset = $this->dataset();
        $artifact = ShadowModelArtifact::train($dataset, $this->cutoff($dataset), [], self::now());
        $replay = new SectionRiskReplay;

        $cases = [
            'dataset berbeda' => fn (array $d, array $a) => [array_replace_recursive($d, ['manifest' => ['content_sha256' => str_repeat('0', 64)]]), $a],
            'schema dataset berbeda' => fn (array $d, array $a) => [array_replace_recursive($d, ['manifest' => ['schema_version' => 'lain']]), $a],
            'parameter dataset berbeda' => fn (array $d, array $a) => [$d, array_replace($a, ['parameters' => ['horizon_days' => 1] + $a['parameters']])],
            'versi transformasi fitur berbeda' => fn (array $d, array $a) => [$d, array_replace($a, ['feature_transform_version' => 'ml02.features.v0'])],
            'fitur model tidak ada' => fn (array $d, array $a) => [$d, array_replace($a, ['features' => [...$a['features'], 'fitur_masa_depan']])],
            'bukan RETROSPECTIVE_RESEARCH' => fn (array $d, array $a) => [array_replace_recursive($d, ['manifest' => ['dataset_kind' => 'OPERATIONAL']]), $a],
        ];
        foreach ($cases as $needle => $mutate) {
            [$d, $a] = $mutate($dataset, $artifact);
            try {
                $replay->score($d, $a);
                $this->fail("Kasus '{$needle}' seharusnya ditolak.");
            } catch (InvalidDatasetException $e) {
                $this->assertStringContainsString($needle, $e->getMessage());
            }
        }
    }
}
