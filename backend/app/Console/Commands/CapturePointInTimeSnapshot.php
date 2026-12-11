<?php

namespace App\Console\Commands;

use App\Services\Apkuk\SectionPoskoMap;
use App\Services\Ml\Capture\PointInTimeCapture;
use App\Services\Ml\Dataset\CodeIdentity;
use App\Services\Ml\Dataset\MlDatasetEnvironment;
use App\Services\Vegetation\ReadOnlySnapshot;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Capture point-in-time manual: membaca sumber dalam satu snapshot READ ONLY lalu menulis artefak
 * bertanggal ke storage privat dengan manifest SHA-256. Tidak terdaftar di scheduler; tidak menulis
 * database. Capture hanya membuktikan ketersediaan data sejak observed_at (tidak berlaku surut).
 */
final class CapturePointInTimeSnapshot extends Command
{
    protected $signature = 'ml:capture-pit {--dry-run : Ringkasan saja, tanpa menulis artefak}';

    protected $description = 'Capture point-in-time sumber gangguan/APKUK/Section (manual, baca saja) ke storage privat';

    public function handle(PointInTimeCapture $capture): int
    {
        if (($refusal = MlDatasetEnvironment::refusal()) !== null) {
            $this->error("Ditolak: {$refusal}");

            return self::FAILURE;
        }

        $collected = ReadOnlySnapshot::run(DB::connection(), fn () => $capture->collect(SectionPoskoMap::load()));
        $s = $collected['sources'];
        $this->table(['Sumber', 'Baris', 'Waktu sumber terakhir'], [
            ['gangguans', $s['gangguans']['rows'], 'last_synced_at '.($s['gangguans']['source_last_synced_at_max'] ?: '-')],
            ['apkuks', $s['apkuks']['rows'], 'sync diterima '.($s['apkuks']['last_accepted_sync_run']['finished_at'] ?? '-')],
            ['keypoints', $s['keypoints']['rows'], 'last_synced_at '.($s['keypoints']['source_last_synced_at_max'] ?: '-')],
            ['referensi Section', $s['section_reference']['entries'], 'updated_at '.($s['section_reference']['source_updated_at_max'] ?: '-')],
        ]);
        $this->line('observed_at '.$collected['observed_at'].' (waktu transaksi snapshot, UTC)');

        if ($this->option('dry-run')) {
            $this->info('Dry-run: artefak tidak ditulis.');

            return self::SUCCESS;
        }

        try {
            $result = $capture->write(storage_path(), $collected, CarbonImmutable::now(), CodeIdentity::capture());
        } catch (RuntimeException $e) {
            $this->error('Capture tidak ditulis: '.$e->getMessage());

            return self::FAILURE;
        }
        $m = $result['manifest'];
        $this->info('Capture dibuat: '.$result['capture_id']);
        $this->line('content_sha256 '.$m['content_sha256']);
        if ($m['previous'] === null) {
            $this->line('Capture pertama: belum ada pembanding perubahan.');
        } else {
            $this->line('Dibanding '.$m['previous']['capture_id'].': '.json_encode($m['changes'], JSON_UNESCAPED_UNICODE));
        }
        $this->warn('Ketersediaan terbukti sejak '.$m['availability_proven_from'].' saja; capture tidak berlaku surut.');

        return self::SUCCESS;
    }
}
