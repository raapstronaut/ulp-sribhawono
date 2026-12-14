<?php

namespace App\Console\Commands;

use App\Models\RowGenerationRun;
use App\Services\Row\RowDailyGenerator;
use Illuminate\Console\Command;
use RuntimeException;

/**
 * Generator WO ROW harian (WP-05). Default PRATINJAU. --generate hanya menulis WO bila
 * ROW_GENERATOR_ENABLED=true dan skema WP-05 ada; selain itu run tercatat REFUSED.
 */
class GenerateRowDailyWorkOrders extends Command
{
    protected $signature = 'row:generate-daily
                            {--date= : Tanggal operasional Y-m-d (default: hari operasional berjalan)}
                            {--generate : Buat WO sungguhan (default: pratinjau tanpa WO)}
                            {--trigger=CLI : CLI atau SCHEDULER}';

    protected $description = 'Kuota 10 WO SYSTEM per tim ROW per hari dari temuan INSPEKSI ber-ACC + rencana Admin; pratinjau atau generate (default mati)';

    public function handle(RowDailyGenerator $generator): int
    {
        $date = filled($this->option('date')) ? (string) $this->option('date') : $generator->currentOperationalDate();
        $trigger = $this->option('trigger') === RowGenerationRun::TRIGGER_SCHEDULER ? RowGenerationRun::TRIGGER_SCHEDULER : RowGenerationRun::TRIGGER_CLI;
        $mode = $this->option('generate') ? RowGenerationRun::MODE_GENERATE : RowGenerationRun::MODE_PREVIEW;

        try {
            $run = $generator->run($date, $mode, $trigger);
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->line(sprintf('ROW_GENERATOR run=%d mode=%s status=%s tanggal=%s strategi=%s %s',
            $run->id, $run->mode, $run->status, $date, $run->strategy, $run->strategy_version));
        if ($run->message) {
            $this->warn($run->message);
        }
        foreach ($run->summary ?? [] as $row) {
            $this->line(sprintf('  %s: status=%s system_existing=%d manual=%d baru=%d',
                $row['team_code'] ?? '-', $row['status'] ?? '-', $row['system_existing'] ?? 0, $row['manual'] ?? 0,
                count($row['created'] ?? $row['planned'] ?? [])));
        }
        foreach (collect($run->held ?? [])->countBy('reason') as $reason => $count) {
            $this->line("  ditahan · {$reason}: {$count}");
        }

        return in_array($run->status, [
            RowGenerationRun::STATUS_COMPLETED,
            RowGenerationRun::STATUS_COMPLETED_EMPTY,
            RowGenerationRun::STATUS_ALREADY_DONE,
        ], true) ? self::SUCCESS : self::FAILURE;
    }
}
