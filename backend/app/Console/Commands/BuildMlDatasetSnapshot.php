<?php

namespace App\Console\Commands;

use App\Services\Apkuk\SectionPoskoMap;
use App\Services\Ml\Dataset\CodeIdentity;
use App\Services\Ml\Dataset\DatasetParameters;
use App\Services\Ml\Dataset\DatasetSnapshotWriter;
use App\Services\Ml\Dataset\DatasetSourceReader;
use App\Services\Ml\Dataset\MlDatasetEnvironment;
use App\Services\Ml\Dataset\SectionWeekDatasetBuilder;
use App\Services\Vegetation\ReadOnlySnapshot;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

/**
 * ML-01: snapshot dataset Section × minggu untuk risiko gangguan BINATANG, read-only.
 * Hanya database utama yang disetujui atau SQLite :memory: test (MlDatasetEnvironment; gladi/demo
 * ditolak); semua bacaan di satu snapshot READ ONLY. Artefak ditulis ke
 * storage/app/private/ml-datasets (di luar Git). Dataset RETROSPECTIVE_RESEARCH; tidak melatih model.
 */
final class BuildMlDatasetSnapshot extends Command
{
    protected $signature = 'ml:dataset-snapshot
        {--horizon=30 : Jendela label (hari), kandidat ML-0}
        {--max-unlabeled-share=0.05 : Ambang porsi gangguan tanpa penyebab agar bulan dianggap matang}
        {--dry-run : Hanya profil dan ringkasan, tanpa menulis artefak}';

    protected $description = 'Bangun snapshot dataset ML-01 (BINATANG, Section x minggu) secara read-only ke storage privat';

    public function handle(DatasetSourceReader $reader, SectionWeekDatasetBuilder $builder, DatasetSnapshotWriter $writer): int
    {
        if (($refusal = MlDatasetEnvironment::refusal()) !== null) {
            $this->error("Ditolak: {$refusal}");

            return self::FAILURE;
        }

        try {
            $params = new DatasetParameters(
                horizonDays: (int) $this->option('horizon'),
                maxUnlabeledShare: (float) $this->option('max-unlabeled-share'),
            );
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $source = ReadOnlySnapshot::run(DB::connection(), fn () => $reader->read(SectionPoskoMap::load()));
        if ($source['data_through'] === null || $source['events'] === []) {
            $this->error('Tidak ada data gangguan yang dapat dipakai.');

            return self::FAILURE;
        }
        $built = $builder->build($source['events'], $source['sections'], $source['data_through'], $params);

        $summary = $built['summary'];
        $this->table(['Ringkasan', 'Nilai'], [
            ['Kejadian dipakai / total', $source['provenance']['gangguans']['rows_used'].' / '.$source['provenance']['gangguans']['rows_total']],
            ['Section', $summary['sections']],
            ['Rentang as_of', $summary['first_as_of'].' s.d. '.$summary['last_as_of']],
            ['Label matang s.d.', $built['label_maturity']['mature_through'] ?? '-'],
            ['Baris (status label)', $summary['rows'].' '.json_encode($summary['label_status_counts'])],
            ['Baris matang / positif', $summary['mature_rows'].' / '.$summary['mature_positive_rows'].' (rate '.($summary['mature_positive_rate'] ?? '-').')'],
            ['Resolusi Section BINATANG', json_encode($source['source_quality']['section_resolution_binatang'])],
        ]);

        if ($this->option('dry-run')) {
            $this->info('Dry-run: artefak tidak ditulis.');

            return self::SUCCESS;
        }

        try {
            $result = $writer->write(storage_path('app/private/ml-datasets'), $built, $source, $params, CodeIdentity::capture());
        } catch (RuntimeException $e) {
            $this->error('Artefak tidak ditulis: '.$e->getMessage());

            return self::FAILURE;
        }
        $this->info(($result['created'] ? 'Artefak dibuat: ' : 'Versi identik sudah ada: ').$result['version']);
        $this->line($result['dir']);
        $this->line('content_sha256 '.$result['manifest']['content_sha256']);
        $identity = $result['manifest']['code_identity'] ?? [];
        if (($identity['extractor_dirty'] ?? null) !== false) {
            $this->warn('Kode extractor belum ter-commit/tidak dapat diperiksa: identitas kode = extractor_sources_sha256 di manifest, bukan git_head.');
        }
        $this->warn('Dataset RETROSPECTIVE_RESEARCH (point_in_time_valid = false); training_ready = false (lihat quality_report.json → training_readiness).');

        return self::SUCCESS;
    }
}
