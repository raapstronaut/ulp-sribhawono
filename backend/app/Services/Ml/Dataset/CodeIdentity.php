<?php

namespace App\Services\Ml\Dataset;

use Symfony\Component\Process\Process;
use Throwable;

/**
 * Identitas implementasi extractor ML-01 untuk manifest (temuan review E).
 *
 * git_head hanya mencatat commit yang ter-checkout saat snapshot dibuat; ia TIDAK membuktikan
 * bahwa kode extractor sama dengan isi commit itu. Identitas yang mengikat adalah SHA-256 tiap
 * berkas sumber extractor (dan gabungannya), ditambah status dirty berkas-berkas itu di Git.
 */
final class CodeIdentity
{
    /** Berkas yang menentukan isi dataset dan rencana eksperimen, relatif terhadap base_path(). */
    public const SOURCE_FILES = [
        'app/Console/Commands/BuildMlDatasetSnapshot.php',
        'app/Services/Ml/Dataset/CodeIdentity.php',
        'app/Services/Ml/Dataset/DatasetParameters.php',
        'app/Services/Ml/Dataset/DatasetSnapshotWriter.php',
        'app/Services/Ml/Dataset/DatasetSourceReader.php',
        'app/Services/Ml/Dataset/MlDatasetEnvironment.php',
        'app/Services/Ml/Dataset/SectionWeekDatasetBuilder.php',
        'app/Services/Ml/Dataset/TemporalEvaluationContract.php',
        'app/Console/Commands/PlanMlExperiment.php',
        'app/Services/Ml/Experiment/DatasetArtifactValidator.php',
        'app/Services/Ml/Experiment/RetrospectiveExperimentPlanner.php',
        'app/Console/Commands/RunMlBaselineExperiment.php',
        'app/Services/Ml/Experiment/BaselineExperimentRunner.php',
        'app/Services/Ml/Experiment/Metrics.php',
        'app/Services/Ml/Experiment/LogisticRegressionModel.php',
        'app/Services/Ml/Experiment/DecisionTreeModel.php',
        'app/Services/Ml/Experiment/FeatureTransform.php',
        'app/Services/Ml/Shadow/ShadowModelArtifact.php',
        'app/Services/Ml/Shadow/SectionRiskReplay.php',
        'app/Services/Ml/Shadow/ApkukShadowComparison.php',
        'app/Console/Commands/TrainShadowModel.php',
        'app/Console/Commands/CompareShadowRanking.php',
        'app/Services/Apkuk/SectionPoskoMap.php',
        'app/Services/Apkuk/ApkukSectionService.php',
        'app/Services/Apkuk/SectionAliasRegistry.php',
        'app/Support/PenyulangName.php',
    ];

    /** @return array<string, mixed> */
    public static function capture(?string $basePath = null): array
    {
        $basePath ??= base_path();
        $files = [];
        foreach (self::SOURCE_FILES as $relative) {
            $path = $basePath.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $relative);
            $files[$relative] = is_file($path) ? hash_file('sha256', $path) : null;
        }
        $combined = hash('sha256', implode("\n", array_map(fn (string $f) => $f.':'.($files[$f] ?? 'MISSING'), array_keys($files))));
        $status = self::git(['status', '--porcelain', '--', ...self::SOURCE_FILES], $basePath);

        return [
            'git_head' => self::gitHead($basePath),
            'extractor_sources_sha256' => $combined,
            'extractor_source_files' => $files,
            'extractor_dirty' => $status === null ? null : trim($status) !== '',
            'note' => 'git_head = commit yang ter-checkout saat snapshot, BUKAN bukti kode extractor ada di commit itu. Bila extractor_dirty true/null, identitas kode yang sah adalah extractor_sources_sha256.',
        ];
    }

    private static function gitHead(string $basePath): ?string
    {
        $head = self::git(['rev-parse', 'HEAD'], $basePath);
        $head = $head === null ? '' : trim($head);

        return preg_match('/^[0-9a-f]{40}$/', $head) ? $head : null;
    }

    /** @param  array<int, string>  $args */
    private static function git(array $args, string $cwd): ?string
    {
        try {
            $process = new Process(['git', ...$args], $cwd, null, null, 15);
            $process->run();

            return $process->isSuccessful() ? $process->getOutput() : null;
        } catch (Throwable) {
            return null;
        }
    }
}
