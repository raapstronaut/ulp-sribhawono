<?php

namespace App\Console\Commands;

use App\Services\Ops\Backup\MediaInventory;
use App\Services\Vegetation\ReadOnlySnapshot;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** Audit media privat (baca saja): berkas hilang, ukuran beda, atau SHA-256 tidak cocok. */
final class MediaAuditCommand extends Command
{
    protected $signature = 'ops:media-audit {--hash : Hitung SHA-256 setiap berkas (lebih lambat)}';

    protected $description = 'Audit konsistensi catatan media dan berkas di disk (baca saja)';

    public function handle(MediaInventory $inventory): int
    {
        $result = ReadOnlySnapshot::run(DB::connection(), fn () => $inventory->audit((bool) $this->option('hash')));
        $this->line("Catatan media: {$result['records']} · ".json_encode($result['by_table']));
        $this->line('Status: '.json_encode($result['by_status']).($result['hashed'] ? '' : ' (tanpa SHA-256; pakai --hash)'));
        foreach ($result['problems'] as $p) {
            $this->warn("{$p['status']} {$p['table']}:{$p['id']}");
        }
        $bad = array_sum(array_intersect_key($result['by_status'], array_flip([MediaInventory::MISSING, MediaInventory::SIZE_MISMATCH, MediaInventory::HASH_MISMATCH, MediaInventory::UNREADABLE])));

        return $bad > 0 ? self::FAILURE : self::SUCCESS;
    }
}
