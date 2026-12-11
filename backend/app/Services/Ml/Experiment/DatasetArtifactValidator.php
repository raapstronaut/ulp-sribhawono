<?php

namespace App\Services\Ml\Experiment;

use App\Services\Ml\Dataset\DatasetParameters;
use App\Services\Ml\Dataset\DatasetSnapshotWriter;
use App\Services\Ml\Dataset\SectionWeekDatasetBuilder;

/**
 * Validasi fail-closed artefak dataset ML-01 sebelum dipakai eksperimen retrospektif.
 *
 * Dataset ditolak (InvalidDatasetException) bila salah satu gagal:
 * - berkas wajib tidak lengkap;
 * - manifest.json tidak cocok dengan manifest.sha256, atau hash berkas tidak cocok dengan manifest;
 * - versi/schema tidak dikenal;
 * - dataset_kind bukan RETROSPECTIVE_RESEARCH, point_in_time_valid bukan false, atau
 *   training_ready bukan false (eksperimen tidak boleh berjalan di atas klaim yang salah);
 * - header rows.csv tidak sama dengan schema/parameter;
 * - integritas label: label terisi hanya untuk MATURE (0/1), null untuk status lain.
 *
 * Tidak ada perbaikan otomatis: dataset yang tidak sah harus dibangun ulang dengan extractor.
 */
final class DatasetArtifactValidator
{
    public const REQUIRED_FILES = ['rows.csv', 'events.csv', 'schema.json', 'quality_report.json', 'evaluation_contract.json', 'manifest.json', 'manifest.sha256'];

    public const SUPPORTED_SCHEMA_VERSIONS = ['ml01.section_week.v2'];

    /**
     * @return array{manifest: array<string, mixed>, params: DatasetParameters, columns: array<int, string>, rows: array<int, array<string, mixed>>}
     */
    public function validate(string $dir): array
    {
        $dir = rtrim($dir, '/\\');
        foreach (self::REQUIRED_FILES as $file) {
            if (! is_file($dir.DIRECTORY_SEPARATOR.$file)) {
                throw new InvalidDatasetException("Berkas wajib tidak ada: {$file}.");
            }
        }

        $manifestRaw = (string) file_get_contents($dir.'/manifest.json');
        $recorded = strtok((string) file_get_contents($dir.'/manifest.sha256'), " \n");
        if ($recorded === false || ! hash_equals($recorded, hash('sha256', $manifestRaw))) {
            throw new InvalidDatasetException('manifest.json tidak cocok dengan manifest.sha256.');
        }
        $manifest = json_decode($manifestRaw, true);
        if (! is_array($manifest)) {
            throw new InvalidDatasetException('manifest.json tidak dapat dibaca.');
        }
        foreach (['rows.csv', 'events.csv', 'schema.json', 'quality_report.json', 'evaluation_contract.json'] as $file) {
            $expected = $manifest['files'][$file]['sha256'] ?? null;
            if (! is_string($expected) || hash_file('sha256', $dir.'/'.$file) !== $expected) {
                throw new InvalidDatasetException("Hash {$file} tidak cocok dengan manifest.");
            }
        }
        if (basename($dir) !== ($manifest['dataset_version'] ?? null)) {
            throw new InvalidDatasetException('Nama folder tidak sama dengan dataset_version manifest.');
        }
        if (! in_array($manifest['schema_version'] ?? null, self::SUPPORTED_SCHEMA_VERSIONS, true)) {
            throw new InvalidDatasetException('schema_version tidak didukung: '.json_encode($manifest['schema_version'] ?? null).'.');
        }
        if (($manifest['dataset_kind'] ?? null) !== DatasetParameters::DATASET_KIND || ($manifest['point_in_time_valid'] ?? null) !== false) {
            throw new InvalidDatasetException('Dataset harus RETROSPECTIVE_RESEARCH dengan point_in_time_valid=false.');
        }
        if (($manifest['training_ready'] ?? null) !== false) {
            throw new InvalidDatasetException('training_ready harus false; eksperimen tidak mengubah status kesiapan.');
        }

        $p = $manifest['parameters'] ?? [];
        try {
            $params = new DatasetParameters((int) ($p['horizon_days'] ?? 0), array_map('intval', (array) ($p['feature_windows_days'] ?? [])), (float) ($p['max_unlabeled_share'] ?? -1));
        } catch (\InvalidArgumentException $e) {
            throw new InvalidDatasetException('Parameter manifest tidak sah: '.$e->getMessage());
        }

        $handle = fopen($dir.'/rows.csv', 'r');
        $columns = fgetcsv($handle, null, ',', '"', '') ?: [];
        if ($columns !== DatasetSnapshotWriter::rowColumns($params)) {
            fclose($handle);
            throw new InvalidDatasetException('Header rows.csv tidak sesuai schema dan parameter.');
        }
        $rows = [];
        $line = 1;
        while (($values = fgetcsv($handle, null, ',', '"', '')) !== false) {
            $line++;
            if (count($values) !== count($columns)) {
                fclose($handle);
                throw new InvalidDatasetException("Baris {$line} rows.csv jumlah kolomnya salah.");
            }
            $row = array_combine($columns, $values);
            $this->assertLabelIntegrity($row, $line);
            $rows[] = $row;
        }
        fclose($handle);

        return ['manifest' => $manifest, 'params' => $params, 'columns' => $columns, 'rows' => $rows];
    }

    /** @param  array<string, string>  $row */
    private function assertLabelIntegrity(array $row, int $line): void
    {
        $status = $row['label_status'];
        $known = [SectionWeekDatasetBuilder::LABEL_MATURE, SectionWeekDatasetBuilder::LABEL_IMMATURE, SectionWeekDatasetBuilder::LABEL_AMBIGUOUS, SectionWeekDatasetBuilder::LABEL_AMBIGUOUS_UNRESOLVED];
        $ok = match (true) {
            ! in_array($status, $known, true) => false,
            $status === SectionWeekDatasetBuilder::LABEL_MATURE => in_array($row['label'], ['0', '1'], true),
            default => $row['label'] === '' && $row['label_event_count'] === '',
        };
        if (! $ok) {
            throw new InvalidDatasetException("Baris {$line}: label tidak konsisten dengan label_status ({$status}).");
        }
    }
}
