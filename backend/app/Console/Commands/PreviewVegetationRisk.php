<?php

namespace App\Console\Commands;

use App\Services\Vegetation\VegetationRiskAssessment;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class PreviewVegetationRisk extends Command
{
    protected $signature = 'vegetation:risk-preview {tree} {--cable-m=} {--pole-m=} {--days=30}';
    protected $description = 'Read-only vegetation risk assessment for explicit observation inputs';

    public function handle(VegetationRiskAssessment $assessment): int
    {
        $days = filter_var($this->option('days'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 365]]);
        if ($days === false) {
            $this->error('Invalid projection horizon.');
            return self::FAILURE;
        }
        foreach (['vegetation_growth_references', 'vegetation_distance_references'] as $table) {
            if (!Schema::hasTable($table)) {
                $this->error('Reference tables unavailable. No migration performed.');
                return self::FAILURE;
            }
        }
        $growth = DB::table('vegetation_growth_references')->get()->map(fn ($row) => (array) $row)->all();
        $distances = DB::table('vegetation_distance_references')->get()->map(fn ($row) => (array) $row)->all();
        $result = $assessment->assess([
            'tree_name' => $this->argument('tree'),
            'cable_distance_m' => $this->option('cable-m'),
            'pole_distance_m' => $this->option('pole-m'),
        ], $growth, $distances, $days);
        $this->line(json_encode($result, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
        return self::SUCCESS;
    }
}