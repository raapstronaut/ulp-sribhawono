<?php

namespace App\Services\Row;

use App\Enums\WorkOrderStatus;
use App\Models\FieldTeam;
use App\Models\InspectionFinding;
use App\Models\RowDailyAllocation;
use App\Models\RowGenerationRun;
use App\Models\User;
use App\Models\WorkOrder;
use App\Models\WorkOrderLocationTarget;
use App\Models\WorkOrderStatusLog;
use App\Services\ShiftService;
use App\Services\Work\LocationTargetResolver;
use App\Services\Work\RowPointConflictGuard;
use App\Services\Work\WorkflowConflictException;
use App\Services\Work\WorkOrderCodeGenerator;
use App\Services\WorkOrderLifecycleService;
use App\Support\InspectionRowSchema;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;
use RuntimeException;
use Throwable;

/**
 * Generator WO ROW harian (WP-05), promosi terkendali dari pilot V9/V12.
 *
 * - Jadwal normal 08:15 WIB (hari operasional 08:00–08:00). Paling banyak 10 WO SYSTEM per tim ROW
 *   per hari; WO manual Admin di luar kuota dan tidak mengurangi slot.
 * - Kandidat: hanya temuan INSPEKSI berstatus DISETUJUI (TL Teknik), tim tujuan ROW, belum punya WO,
 *   dan sudah diberi tim ROW + jenis kerja RABAS/PANGKAS/TEBANG oleh Admin (row_inspection_plans).
 *   Tidak ada klasifikasi otomatis dari nilai vegetasi; sumber vegetasi SPS tidak dipakai (UNKNOWN,
 *   referensi belum disahkan PLN).
 * - Pengaman: flag ROW_GENERATOR_ENABLED (default mati) dan skema WP-05; kunci advisory ROW yang sama
 *   dengan WO manual (RowPointConflictGuard); klaim alokasi unik per tim + hari sebelum WO dibuat;
 *   temuan dikunci dan dinilai ulang; konflik titik ROW aktif ditolak.
 * - Limpahan/carry-over ROW belum diputuskan: default konservatif = WO ROW hari sebelumnya yang belum
 *   selesai TIDAK dihitung ke kuota hari ini dan TIDAK digenerate ulang; titiknya tetap terkunci oleh
 *   target aktif. Kekurangan tidak diisi ulang otomatis setelah alokasi dibekukan.
 */
final class RowDailyGenerator
{
    public const STRATEGY = 'ROW_INSPEKSI_ADMIN_PLAN';

    public const VERSION = 'wp05.1';

    public const TEAM_PREVIEW = 'PRATINJAU';

    public const TEAM_GENERATED = 'DIGENERATE';

    public const TEAM_ALREADY_GENERATED = 'SUDAH_DIGENERATE';

    public function __construct(
        private readonly RowDailyPreviewPlanner $planner,
        private readonly RowInspectionPlanService $plans,
        private readonly LocationTargetResolver $resolver,
        private readonly RowPointConflictGuard $guard,
        private readonly WorkOrderCodeGenerator $codes,
        private readonly WorkOrderLifecycleService $lifecycle,
        private readonly ShiftService $shifts,
    ) {}

    public static function enabled(): bool
    {
        return (bool) config('row.generator.enabled', false);
    }

    public function blockedReason(): ?string
    {
        if (! InspectionRowSchema::ready()) {
            return 'Skema WP-05 (run/alokasi ROW) belum dipasang.';
        }
        if (! self::enabled()) {
            return 'Generator ROW belum diaktifkan (ROW_GENERATOR_ENABLED=false).';
        }

        return null;
    }

    /**
     * Hari operasional berjalan: sebelum 08:00 WIB masih hari kemarin.
     */
    public function currentOperationalDate(?CarbonImmutable $now = null): string
    {
        return $this->shifts->instanceAt($now)['operational_date'];
    }

    /** @return array{status: string, reason: ?string} */
    public function readiness(string $date, CarbonImmutable $now): array
    {
        [$hour, $minute] = array_map('intval', explode(':', (string) config('row.generator.run_at', '08:15')));
        $start = CarbonImmutable::parse($date, ShiftService::TIMEZONE)->setTime($hour, $minute);
        $end = CarbonImmutable::parse($date, ShiftService::TIMEZONE)->addDay()->setTime(8, 0);
        if ($now->lt($start)) {
            return ['status' => 'NOT_YET', 'reason' => 'Generator ROW untuk '.$date.' baru boleh berjalan mulai '.$start->format('H:i').' WIB.'];
        }
        if ($now->gte($end)) {
            return ['status' => 'CUTOFF', 'reason' => 'Hari operasional '.$date.' sudah berakhir; tidak ada generate susulan.'];
        }

        return ['status' => 'READY', 'reason' => null];
    }

    /**
     * Pratinjau tanpa tulis (tanpa run, alokasi, atau WO): rencana per tim, kuota, dan alasan tertahan.
     * Alokasi yang sudah dibekukan ditampilkan apa adanya sehingga pratinjau tidak menjanjikan WO
     * yang akan ditolak generate.
     *
     * @return array<string, mixed>
     */
    public function dryRun(string $date): array
    {
        $report = $this->planner->preview($date, $this->plans->assignments());
        $allocations = InspectionRowSchema::ready()
            ? RowDailyAllocation::query()->whereDate('operational_date', $date)->get()->keyBy('field_team_id')
            : collect();

        foreach ($report['rows'] as &$row) {
            $allocation = $allocations->get($row['field_team_id']);
            $row['status'] = self::TEAM_PREVIEW;
            if ($allocation !== null) {
                $row['status'] = self::TEAM_ALREADY_GENERATED;
                $row['generated_by_run_id'] = $allocation->generation_run_id;
                $row['frozen_generated'] = $allocation->generated_count;
                $row['planned'] = [];
                $row['new'] = 0;
            }
            $row['planned'] = array_map(fn (array $candidate) => self::candidateSummary($candidate), $row['planned']);
        }
        unset($row);

        $report['strategy'] = self::STRATEGY;
        $report['strategy_version'] = self::VERSION;
        $report['generation_enabled'] = self::enabled();
        $report['schema_ready'] = InspectionRowSchema::ready();
        $report['vegetation_source'] = [
            'status' => 'TIDAK_DIPAKAI',
            'reason' => 'Referensi vegetasi belum disahkan PLN dan sebagian besar data SPS berstatus UNKNOWN; kandidat dari data vegetasi tidak dibuat dan tidak ada klasifikasi otomatis.',
        ];
        $report['carry_over_policy'] = 'Default development: WO ROW hari sebelumnya yang belum selesai tidak dihitung ke kuota hari ini dan tidak digenerate ulang.';

        return $report;
    }

    public function run(string $date, string $mode, string $trigger, ?User $actor = null, ?CarbonImmutable $now = null): RowGenerationRun
    {
        $now ??= CarbonImmutable::now();
        self::assertDate($date);
        if (! in_array($mode, [RowGenerationRun::MODE_PREVIEW, RowGenerationRun::MODE_GENERATE], true)) {
            throw ValidationException::withMessages(['mode' => 'Mode generator ROW tidak dikenal.']);
        }
        if (! InspectionRowSchema::ready()) {
            throw new RuntimeException('Skema WP-05 (row_generation_runs) belum dipasang; generator ROW tidak dapat mencatat run.');
        }

        $run = RowGenerationRun::create([
            'operational_date' => $date,
            'mode' => $mode,
            'status' => RowGenerationRun::STATUS_FAILED,
            'trigger' => $trigger,
            'strategy' => self::STRATEGY,
            'strategy_version' => self::VERSION,
            'app_environment' => (string) app()->environment(),
            'triggered_by_user_id' => $actor?->getKey(),
            'started_at' => $now,
        ]);

        if ($mode === RowGenerationRun::MODE_PREVIEW) {
            $report = $this->dryRun($date);

            return $this->finish($run, RowGenerationRun::STATUS_COMPLETED, $report['rows'], $report['held'], null);
        }

        if ($blocked = $this->blockedReason()) {
            return $this->finish($run, RowGenerationRun::STATUS_REFUSED, [], [], $blocked);
        }
        $readiness = $this->readiness($date, $now);
        if ($readiness['status'] !== 'READY') {
            return $this->finish($run, $readiness['status'] === 'NOT_YET' ? RowGenerationRun::STATUS_NOT_YET : RowGenerationRun::STATUS_CUTOFF, [], [], $readiness['reason']);
        }

        try {
            [$summary, $held] = DB::transaction(fn (): array => $this->generate($date, $run, $now));
            $all = $summary !== [] && collect($summary)->every(fn (array $row) => $row['status'] === self::TEAM_ALREADY_GENERATED);
            $new = collect($summary)->sum(fn (array $row) => count($row['created'] ?? []));
            [$status, $message] = match (true) {
                $all => [RowGenerationRun::STATUS_ALREADY_DONE, 'Seluruh tim ROW untuk hari ini sudah digenerate; tidak ada batch tambahan.'],
                $new === 0 => [RowGenerationRun::STATUS_COMPLETED_EMPTY, 'Generator ROW selesai tanpa WO baru; kandidat sah tidak tersedia.'],
                default => [RowGenerationRun::STATUS_COMPLETED, null],
            };

            return $this->finish($run, $status, $summary, $held, $message);
        } catch (UniqueConstraintViolationException) {
            return $this->finish($run, RowGenerationRun::STATUS_REFUSED, [], [], 'Alokasi ROW tim/hari ini baru saja diklaim eksekusi lain; tidak ada WO ganda.');
        } catch (Throwable $e) {
            report($e);

            return $this->finish($run, RowGenerationRun::STATUS_FAILED, [], [], mb_substr($e->getMessage(), 0, 1000));
        }
    }

    /**
     * @return array{0: array<int, array<string, mixed>>, 1: array<int, array<string, mixed>>}
     */
    private function generate(string $date, RowGenerationRun $run, CarbonImmutable $now): array
    {
        // Kunci yang sama dengan WO ROW manual dan rencana tindak lanjut temuan (urutan: advisory dulu).
        $this->guard->lock();
        // Dinilai ulang di dalam kunci: rencana, WO SYSTEM hari ini, target aktif.
        $report = $this->planner->preview($date, $this->plans->assignments());
        $allocated = RowDailyAllocation::query()->whereDate('operational_date', $date)->get()->keyBy('field_team_id');

        $summary = [];
        foreach ($report['rows'] as $row) {
            $base = [
                'field_team_id' => $row['field_team_id'],
                'team_code' => $row['team_code'],
                'target' => $row['target'],
                'system_existing' => $row['system_existing'],
                'manual' => $row['manual'],
            ];
            if ($allocation = $allocated->get($row['field_team_id'])) {
                $summary[] = $base + [
                    'status' => self::TEAM_ALREADY_GENERATED,
                    'generated_by_run_id' => $allocation->generation_run_id,
                    'created' => [], 'skipped' => [], 'shortfall' => $allocation->shortfall_count,
                ];

                continue;
            }

            // Klaim unik tim + hari sebelum WO dibuat: eksekusi paralel/ulang gagal di sini.
            $allocation = RowDailyAllocation::create([
                'operational_date' => $date,
                'field_team_id' => $row['field_team_id'],
                'generation_run_id' => $run->getKey(),
                'target_count' => RowDailyPreviewPlanner::DAILY_TARGET_PER_TEAM,
                'system_existing_count' => $row['system_existing'],
                'manual_count' => $row['manual'],
                'generated_count' => 0,
                'shortfall_count' => 0,
                'generated_at' => $now,
            ]);

            $created = [];
            $skipped = [];
            foreach ($row['planned'] as $index => $candidate) {
                try {
                    $wo = $this->createSystem($candidate, $date, $run, $index + 1, $now);
                    $created[] = ['code' => $wo->code, 'work_order_id' => $wo->getKey()] + self::candidateSummary($candidate);
                } catch (ValidationException|WorkflowConflictException|LogicException $e) {
                    $skipped[] = ['reason' => $e instanceof ValidationException ? collect($e->errors())->flatten()->first() : $e->getMessage()] + self::candidateSummary($candidate);
                }
            }
            $shortfall = max(0, RowDailyPreviewPlanner::DAILY_TARGET_PER_TEAM - $row['system_existing'] - count($created));
            $allocation->update([
                'generated_count' => count($created),
                'shortfall_count' => $shortfall,
                'created_work_order_ids' => array_column($created, 'work_order_id'),
            ]);
            $summary[] = $base + [
                'status' => self::TEAM_GENERATED,
                'created' => $created,
                'skipped' => $skipped,
                'shortfall' => $shortfall,
                'shortfall_reason' => $row['shortfall_reason'] ?? null,
            ];
        }

        return [$summary, $report['held']];
    }

    /** @param array<string, mixed> $candidate */
    private function createSystem(array $candidate, string $date, RowGenerationRun $run, int $rank, CarbonImmutable $now): WorkOrder
    {
        return DB::transaction(function () use ($candidate, $date, $run, $rank, $now): WorkOrder {
            $finding = InspectionFinding::query()->lockForUpdate()->findOrFail($candidate['finding_id']);
            if ($finding->validation_status !== InspectionFinding::VALIDATION_DISETUJUI
                || $finding->suggested_team_type !== WorkOrder::TEAM_ROW
                || $finding->follow_up_work_order_id !== null) {
                throw new WorkflowConflictException('Temuan berubah sejak dievaluasi (status/tautan WO).');
            }
            $plan = DB::table('row_inspection_plans')->where('inspection_finding_id', $finding->getKey())->first();
            if ($plan === null || $plan->field_team_id !== $candidate['field_team_id'] || $plan->work_type !== $candidate['work_type']) {
                throw new WorkflowConflictException('Rencana tim/jenis ROW berubah sejak dievaluasi.');
            }
            $team = FieldTeam::query()->whereKey($candidate['field_team_id'])
                ->where('role', WorkOrder::TEAM_ROW)->where('is_active', true)->first()
                ?? throw new WorkflowConflictException('Tim ROW tidak aktif.');
            $inspection = $finding->inspection()->with('penyulang')->firstOrFail();
            $penyulang = $inspection->penyulang;
            if ($penyulang === null || ! $penyulang->is_active) {
                throw new WorkflowConflictException('Penyulang temuan tidak aktif.');
            }
            $target = $this->resolver->fromFinding($finding, $penyulang);
            if ($target['target_key'] !== $candidate['target']['target_key']) {
                throw new WorkflowConflictException('Target temuan berubah sejak dievaluasi.');
            }
            $this->guard->assertNoActiveRowAtPoint($target);

            $wo = WorkOrder::create([
                'code' => $this->codes->next(WorkOrderCodeGenerator::KIND_ROW, $now),
                'team_type' => WorkOrder::TEAM_ROW,
                'work_type' => $candidate['work_type'],
                'source' => WorkOrder::SOURCE_SYSTEM,
                'status' => WorkOrderStatus::Ditugaskan,
                'field_team_id' => $team->getKey(),
                'penyulang_id' => $penyulang->getKey(),
                'section_name' => $inspection->section_name,
                'work_date' => $date,
                'notes' => $finding->description,
            ]);
            WorkOrderLocationTarget::create($target + [
                'work_order_id' => $wo->getKey(),
                'active_target_key' => implode('|', [WorkOrder::TEAM_ROW, $candidate['work_type'], $target['target_key']]),
            ]);
            $finding->forceFill(['follow_up_work_order_id' => $wo->getKey()])->save();
            $this->lifecycle->log($wo, WorkOrderStatusLog::ACTION_CREATED, null, WorkOrderStatus::Ditugaskan, null, null, [
                'source' => WorkOrder::SOURCE_SYSTEM,
                'origin' => 'INSPEKSI',
                'inspection_id' => $inspection->getKey(),
                'inspection_finding_id' => $finding->getKey(),
                'field_team_id' => $team->getKey(),
                'work_type' => $candidate['work_type'],
                'work_date' => $date,
                'strategy' => self::STRATEGY,
                'strategy_version' => self::VERSION,
                'is_machine_learning' => false,
                'rank' => $rank,
                'row_generation_run_id' => $run->getKey(),
                'assignment_origin' => 'ADMIN_ROW_PLAN',
            ]);

            return $wo;
        });
    }

    /** @param array<string, mixed> $candidate @return array<string, mixed> */
    private static function candidateSummary(array $candidate): array
    {
        return [
            'finding_id' => $candidate['finding_id'],
            'finding_code' => $candidate['finding_code'] ?? null,
            'inspection_id' => $candidate['inspection_id'] ?? null,
            'work_type' => $candidate['work_type'] ?? null,
            'section' => $candidate['section'] ?? null,
            'description' => isset($candidate['description']) ? mb_substr((string) $candidate['description'], 0, 200) : null,
            'target_key' => $candidate['target']['target_key'] ?? null,
            'target_label' => $candidate['target']['label'] ?? null,
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $summary
     * @param  array<int, array<string, mixed>>  $held
     */
    private function finish(RowGenerationRun $run, string $status, array $summary, array $held, ?string $message): RowGenerationRun
    {
        $run->forceFill([
            'status' => $status,
            'summary' => $summary,
            'held' => $held,
            'message' => $message,
            'finished_at' => now(),
        ])->save();

        return $run;
    }

    private static function assertDate(string $date): void
    {
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || $parsed === false || $parsed->format('Y-m-d') !== $date) {
            throw ValidationException::withMessages(['date' => 'Tanggal operasional ROW tidak valid.']);
        }
    }
}
