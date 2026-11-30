<?php

namespace Tests\Feature\Operations;

use App\Enums\WorkOrderStatus;
use App\Models\ApkukGenerationRun;
use App\Models\ApkukShiftAllocation;
use App\Models\FieldTeam;
use App\Models\PasilaSession;
use App\Models\Posko;
use App\Models\ShiftInstance;
use App\Models\WorkOrder;
use App\Models\WorkOrderReschedule;
use App\Services\Inspection\InspectionFullGeneratorPilot;
use App\Services\ShiftService;
use Carbon\Carbon;

/** Isolated SQLite read-model fixtures; no actual generator or SPS access. */
class MobileDashboardTest extends OperationsTestCase
{
    private int $sequence = 0;

    public function test_posko_summary_separates_original_quota_from_scoped_schedule_and_has_no_pagination(): void
    {
        $account = $this->fieldAccount($this->poskoTeam, 'dashboard_posko');
        $other = Posko::create(['kode_posko' => 'WAY JEPARA', 'nama_posko' => 'WAY JEPARA']);
        $otherTeam = FieldTeam::create(['code' => 'POSKO-PUGUNG-B', 'name' => 'Other team', 'role' => 'POSKO', 'posko_id' => $this->posko->id]);
        $run = $this->runFor('A');
        $oldRun = $this->runFor('B', '2026-10-27');
        $this->order(['source' => WorkOrder::SOURCE_SYSTEM, 'generation_run_id' => $run->id, 'status' => WorkOrderStatus::Selesai]);
        $this->order(['source' => WorkOrder::SOURCE_SYSTEM, 'generation_run_id' => $run->id, 'shift_code' => 'B']);
        $this->order(['source' => WorkOrder::SOURCE_SYSTEM, 'generation_run_id' => $run->id, 'status' => WorkOrderStatus::Dibatalkan]);
        $this->order(['source' => WorkOrder::SOURCE_SYSTEM, 'generation_run_id' => $run->id, 'field_team_id' => $otherTeam->id]);
        $this->order(['source' => WorkOrder::SOURCE_SYSTEM, 'generation_run_id' => $run->id, 'posko_id' => $other->id]);
        $carry = $this->order(['source' => WorkOrder::SOURCE_SYSTEM, 'generation_run_id' => $oldRun->id, 'status' => WorkOrderStatus::DijadwalkanUlang]);
        $this->approvedCarry($carry);
        // More than a mobile page, plus a pending reschedule which must not count as carry-over.
        foreach (range(1, 55) as $i) {
            $manual = $this->order(['status' => $i === 1 ? WorkOrderStatus::Selesai : WorkOrderStatus::Ditugaskan]);
            if ($i === 2) {
                $manual->reschedules()->create([
                    'reason_code' => 'CUACA', 'note' => 'Pending fixture', 'from_work_date' => '2026-10-27', 'from_shift_code' => 'B',
                    'proposed_work_date' => '2026-10-28', 'proposed_shift_code' => 'A', 'status' => WorkOrderReschedule::STATUS_MENUNGGU_ACC,
                ]);
            }
        }
        $this->order(['status' => WorkOrderStatus::SelesaiDiteruskan]);
        $this->order(['status' => WorkOrderStatus::MenungguVerifikasi]);
        $this->order(['work_date' => '2026-10-27']);
        $this->order(['work_type' => WorkOrder::TYPE_P0, 'status' => WorkOrderStatus::Selesai]);
        $this->order(['work_type' => WorkOrder::TYPE_P0, 'status' => WorkOrderStatus::MenungguVerifikasi]);
        $this->order(['work_type' => WorkOrder::TYPE_P0, 'posko_id' => $other->id]);
        $this->order(['work_type' => WorkOrder::TYPE_P0, 'shift_code' => 'B']);
        ApkukShiftAllocation::create([
            'shift_instance_id' => $run->shift_instance_id, 'generation_run_id' => $run->id, 'posko_id' => $this->posko->id,
            'target_count' => 6, 'carry_over_count' => 0, 'existing_count' => 0, 'generated_count' => 4,
            'total_count' => 4, 'shortfall_count' => 2, 'overload_count' => 0, 'generated_at' => now(),
        ]);
        $session = PasilaSession::create([
            'code' => 'DASHBOARD-PASILA', 'shift_instance_id' => $run->shift_instance_id, 'posko_id' => $this->posko->id,
            'status' => PasilaSession::STATUS_DIBUKA, 'section_status' => PasilaSession::SECTION_MENUNGGU,
            'opened_at' => now(), 'opened_trigger' => PasilaSession::TRIGGER_CLI,
        ]);
        $before = $this->snapshot();
        $this->withToken($account->createToken('HP', ['field'])->plainTextToken)->getJson('/api/v1/mobile/dashboard?page=2')
            ->assertOk()->assertJsonPath('data.current_shift.code', 'A')
            ->assertJsonPath('data.apkuk.quota', ['target' => 6, 'system_created_original_shift' => 4, 'allocation_status' => 'RECORDED', 'shortfall' => 2])
            ->assertJsonPath('data.apkuk.execution.scheduled', 59)
            ->assertJsonPath('data.apkuk.execution.completed', 2)
            ->assertJsonPath('data.apkuk.execution.forwarded', 1)
            ->assertJsonPath('data.apkuk.execution.remaining', 56)
            ->assertJsonPath('data.apkuk.execution.cancelled', 1)
            ->assertJsonPath('data.apkuk.execution.carry_over', 1)
            ->assertJsonPath('data.apkuk.execution.system_scheduled', 1)
            ->assertJsonPath('data.apkuk.execution.manual_scheduled', 57)
            ->assertJsonPath('data.apkuk.execution.other_scheduled', 0)
            ->assertJsonPath('data.apkuk.execution.by_status.MENUNGGU_VERIFIKASI', 1)
            ->assertJsonPath('data.pasila.session_id', $session->id)
            ->assertJsonPath('data.pasila.patrol_status', PasilaSession::PATROL_BELUM)
            ->assertJsonPath('data.pasila.finding_count', 0)
            ->assertJsonPath('data.p0.target', null)->assertJsonPath('data.p0.scheduled', 2)
            ->assertJsonPath('data.p0.completed', 1)->assertJsonPath('data.p0.remaining', 1);
        $this->assertSame($before, $this->snapshot(), 'Dashboard must not mutate operational rows.');
    }

    public function test_shift_c_uses_previous_operational_date_and_missing_session_is_not_created(): void
    {
        $this->travelTo(Carbon::create(2026, 10, 29, 2, 0, 0, ShiftService::TIMEZONE));
        $account = $this->fieldAccount($this->poskoTeam, 'dashboard_night');
        $this->order(['shift_code' => 'C']);
        $this->order(['work_date' => '2026-10-29', 'shift_code' => 'C']);
        $before = $this->snapshot();
        $this->withToken($account->createToken('HP', ['field'])->plainTextToken)->getJson('/api/v1/mobile/dashboard')
            ->assertOk()->assertJsonPath('data.current_shift.code', 'C')
            ->assertJsonPath('data.current_shift.operational_date', '2026-10-28')
            ->assertJsonPath('data.apkuk.execution.scheduled', 1)
            ->assertJsonPath('data.apkuk.quota.allocation_status', 'NOT_RECORDED')
            ->assertJsonPath('data.apkuk.quota.shortfall', null)
            ->assertJsonPath('data.pasila', ['session_id' => null, 'status' => null, 'section_status' => null, 'patrol_status' => null, 'finding_count' => null])
            ->assertJsonPath('data.p0.scheduled', 0);
        $this->assertSame($before, $this->snapshot());
    }

    public function test_dashboard_requires_field_auth_and_posko_role(): void
    {
        $this->getJson('/api/v1/mobile/dashboard')->assertUnauthorized();
        foreach ([$this->rowTeam, $this->harsusTeam, $this->inspeksiTeam] as $i => $team) {
            $account = $this->fieldAccount($team, 'dashboard_other_'.$i);
            $this->app['auth']->forgetGuards();
            $this->withToken($account->createToken('HP', ['field'])->plainTextToken)->getJson('/api/v1/mobile/dashboard')->assertForbidden();
        }
        $account = $this->fieldAccount($this->poskoTeam, 'dashboard_disabled');
        $token = $account->createToken('HP', ['field'])->plainTextToken;
        $account->forceFill(['is_active' => false])->save();
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/v1/mobile/dashboard')->assertForbidden();
    }

    private function order(array $attributes = []): WorkOrder
    {
        return WorkOrder::create($attributes + [
            'code' => 'DASH-'.++$this->sequence, 'team_type' => WorkOrder::TEAM_POSKO,
            'work_type' => WorkOrder::TYPE_PEMASANGAN_APKUK, 'source' => WorkOrder::SOURCE_ADMIN_MANUAL,
            'status' => WorkOrderStatus::Ditugaskan, 'posko_id' => $this->posko->id,
            'penyulang_id' => $this->penyulang->id, 'work_date' => '2026-10-28', 'shift_code' => 'A',
        ]);
    }

    private function runFor(string $shift, string $date = '2026-10-28'): ApkukGenerationRun
    {
        return ApkukGenerationRun::create([
            'shift_instance_id' => ShiftInstance::ensure(app(ShiftService::class), $date, $shift)->id,
            'mode' => ApkukGenerationRun::MODE_GENERATE, 'status' => ApkukGenerationRun::STATUS_COMPLETED,
            'trigger' => ApkukGenerationRun::TRIGGER_CLI, 'strategy' => InspectionFullGeneratorPilot::STRATEGY,
            'strategy_version' => InspectionFullGeneratorPilot::VERSION, 'is_machine_learning' => false,
            'app_environment' => 'testing', 'started_at' => now(),
        ]);
    }

    private function approvedCarry(WorkOrder $order): void
    {
        $order->reschedules()->create([
            'reason_code' => 'CUACA', 'note' => 'Fixture reschedule', 'from_work_date' => '2026-10-27', 'from_shift_code' => 'B',
            'proposed_work_date' => '2026-10-28', 'proposed_shift_code' => 'A', 'status' => WorkOrderReschedule::STATUS_DISETUJUI,
        ]);
    }

    private function snapshot(): array
    {
        return [WorkOrder::query()->orderBy('id')->get()->toArray(), ShiftInstance::query()->orderBy('id')->get()->toArray(),
            PasilaSession::query()->orderBy('id')->get()->toArray(), ApkukGenerationRun::query()->orderBy('id')->get()->toArray(),
            ApkukShiftAllocation::query()->orderBy('id')->get()->toArray()];
    }
}
