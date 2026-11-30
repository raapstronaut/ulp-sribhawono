<?php

namespace App\Console\Commands;

use App\Services\Topology\PoskoIdentityReconciler;
use Illuminate\Console\Command;

class ReconcilePoskoIdentities extends Command
{
    protected $signature = 'topology:reconcile-posko-identities
                            {--apply : Terapkan rencana; tanpa opsi ini command selalu dry-run read-only}';

    protected $description = 'Validasi dan rekonsiliasi external identity MASTER_POSKO ke Posko internal';

    public function handle(PoskoIdentityReconciler $reconciler): int
    {
        $apply = (bool) $this->option('apply');
        $result = $apply ? $reconciler->apply() : $reconciler->dryRun();

        $this->line('Mode: '.($apply ? 'APPLY' : 'DRY-RUN'));
        $this->line('State: '.$result['mode']);
        $this->line($result['message']);
        foreach ($result['changes'] as $change) {
            $this->line('  - '.$change);
        }
        foreach ($result['errors'] as $error) {
            $this->error('  - '.$error);
        }

        return $result['success'] ? self::SUCCESS : self::FAILURE;
    }
}
