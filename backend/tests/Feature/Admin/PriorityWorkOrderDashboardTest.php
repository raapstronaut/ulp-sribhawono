<?php

namespace Tests\Feature\Admin;

use App\Enums\WorkOrderStatus;
use App\Models\FieldTeam;
use App\Models\Posko;
use App\Models\User;
use App\Models\WorkOrder;
use App\Models\WorkOrderReport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PriorityWorkOrderDashboardTest extends TestCase
{
    use RefreshDatabase;

    public function test_feature_flag_is_off_by_default_for_an_authenticated_admin(): void
    {
        $this->actingAs(User::factory()->admin()->create());

        $this->get(route('admin.priority-work-orders.index'))
            ->assertNotFound();
    }

    public function test_menu_entry_follows_the_flag_and_page_writes_nothing(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin)->get(route('admin.dashboard'))->assertOk()->assertDontSee('Prioritas &amp; Distribusi WO', false);

        config()->set('ml.web_admin.priority_preview', true);
        $tables = ['work_orders', 'audit_logs', 'shift_instances', 'apkuk_generation_runs'];
        $before = collect($tables)->mapWithKeys(fn ($t) => [$t => \DB::table($t)->count()])->all();

        $this->actingAs($admin)->get(route('admin.dashboard'))->assertOk()
            ->assertSee(route('admin.priority-work-orders.index'), false)->assertSee('Prioritas &amp; Distribusi WO', false);
        $this->actingAs($admin)->get(route('admin.priority-work-orders.index'))->assertOk()->assertSee('Preview only');

        $this->assertSame($before, collect($tables)->mapWithKeys(fn ($t) => [$t => \DB::table($t)->count()])->all());
    }

    public function test_non_admin_is_rejected_before_dashboard_service_runs(): void
    {
        config()->set('ml.web_admin.priority_preview', true);
        $this->actingAs(User::factory()->create([
            'role' => User::ROLE_POSKO,
            'is_active' => true,
        ]));

        $this->get(route('admin.priority-work-orders.index'))
            ->assertForbidden();
    }

    public function test_admin_can_read_active_snapshot_and_terminal_wo_is_excluded(): void
    {
        config()->set('ml.web_admin.priority_preview', true);
        $admin = User::factory()->admin()->create();
        $posko = Posko::create([
            'kode_posko' => 'P-01',
            'nama_posko' => 'POSKO 01',
            'is_active' => true,
        ]);
        $team = FieldTeam::create([
            'code' => 'TEAM-P-01',
            'name' => 'Tim POSKO 01',
            'role' => WorkOrder::TEAM_POSKO,
            'posko_id' => $posko->id,
            'is_active' => true,
        ]);
        $active = $this->workOrder($posko, $team, 'ACTIVE-001', WorkOrderStatus::Ditugaskan);
        $this->workOrder($posko, $team, 'DONE-001', WorkOrderStatus::Selesai);

        $response = $this->actingAs($admin)->get(route('admin.priority-work-orders.index', [
            'team_type' => WorkOrder::TEAM_POSKO,
            'work_type' => WorkOrder::TYPE_PEMASANGAN_APKUK,
        ]));

        $response->assertOk()
            ->assertSee('ACTIVE-001')
            ->assertSee('TARGET_REQUIRED')
            ->assertSee('Snapshot ini membaca 1 WO aktif');
        $this->assertSame($active->id, $active->fresh()->id);
    }

    public function test_filter_is_read_only_and_does_not_create_or_update_work_orders(): void
    {
        config()->set('ml.web_admin.priority_preview', true);
        $admin = User::factory()->admin()->create();
        $posko = Posko::create([
            'kode_posko' => 'P-02',
            'nama_posko' => 'POSKO 02',
            'is_active' => true,
        ]);
        $team = FieldTeam::create([
            'code' => 'TEAM-P-02',
            'name' => 'Tim POSKO 02',
            'role' => WorkOrder::TEAM_POSKO,
            'posko_id' => $posko->id,
            'is_active' => true,
        ]);
        $first = $this->workOrder($posko, $team, 'FILTER-001', WorkOrderStatus::Ditugaskan);
        $second = $this->workOrder($posko, $team, 'FILTER-002', WorkOrderStatus::Dikerjakan);
        $before = WorkOrder::query()->count();
        $beforeUpdatedAt = $first->fresh()->updated_at?->toIso8601String();

        $this->actingAs($admin)->get(route('admin.priority-work-orders.index', [
            'status' => WorkOrderStatus::Dikerjakan->value,
        ]))->assertOk()
            ->assertSee('FILTER-002')
            ->assertDontSee('FILTER-001');

        $this->assertSame($before, WorkOrder::query()->count());
        $this->assertSame($beforeUpdatedAt, $first->fresh()->updated_at?->toIso8601String());
        $this->assertSame(WorkOrderStatus::Ditugaskan, $first->fresh()->status);
        $this->assertSame(WorkOrderStatus::Dikerjakan, $second->fresh()->status);
    }

    public function test_pagination_keeps_filter_snapshot_read_only(): void
    {
        config()->set('ml.web_admin.priority_preview', true);
        $admin = User::factory()->admin()->create();
        $posko = Posko::create([
            'kode_posko' => 'P-03',
            'nama_posko' => 'POSKO 03',
            'is_active' => true,
        ]);
        $team = FieldTeam::create([
            'code' => 'TEAM-P-03',
            'name' => 'Tim POSKO 03',
            'role' => WorkOrder::TEAM_POSKO,
            'posko_id' => $posko->id,
            'is_active' => true,
        ]);
        for ($index = 1; $index <= 21; $index++) {
            $this->workOrder($posko, $team, sprintf('PAGE-%03d', $index), WorkOrderStatus::Ditugaskan);
        }

        $this->actingAs($admin)->get(route('admin.priority-work-orders.index', ['page' => 2]))
            ->assertOk()
            ->assertSee('PAGE-021')
            ->assertSee('Snapshot ini membaca 21 WO aktif');
    }

    public function test_large_filtered_snapshot_keeps_exact_summary_across_eager_loaded_chunks(): void
    {
        config()->set('ml.web_admin.priority_preview', true);
        $admin = User::factory()->admin()->create();
        $posko = Posko::create([
            'kode_posko' => 'P-CHUNK',
            'nama_posko' => 'POSKO CHUNK',
            'is_active' => true,
        ]);
        $team = FieldTeam::create([
            'code' => 'TEAM-CHUNK',
            'name' => 'Tim POSKO CHUNK',
            'role' => WorkOrder::TEAM_POSKO,
            'posko_id' => $posko->id,
            'is_active' => true,
        ]);
        for ($index = 1; $index <= 205; $index++) {
            $this->workOrder($posko, $team, sprintf('CHUNK-%03d', $index), WorkOrderStatus::Ditugaskan);
        }

        $this->actingAs($admin)->get(route('admin.priority-work-orders.index', [
            'page' => 11,
            'team_type' => WorkOrder::TEAM_POSKO,
        ]))->assertOk()
            ->assertSee('CHUNK-205')
            ->assertSee('Snapshot ini membaca 205 WO aktif');
    }

    public function test_pasila_panel_is_blocked_when_route_inputs_are_not_available(): void
    {
        config()->set('ml.web_admin.priority_preview', true);
        $admin = User::factory()->admin()->create();
        $posko = Posko::create([
            'kode_posko' => 'P-04',
            'nama_posko' => 'POSKO 04',
            'is_active' => true,
        ]);
        $team = FieldTeam::create([
            'code' => 'TEAM-P-04',
            'name' => 'Tim POSKO 04',
            'role' => WorkOrder::TEAM_POSKO,
            'posko_id' => $posko->id,
            'is_active' => true,
        ]);
        $completed = $this->workOrder($posko, $team, 'DONE-PASILA-001', WorkOrderStatus::Selesai);
        $completed->update(['completed_at' => '2026-12-06 10:00:00']);
        WorkOrderReport::create([
            'work_order_id' => $completed->id,
            'report_type' => WorkOrderReport::TYPE_PEMASANGAN_SELESAI,
            'verification_status' => WorkOrderReport::VERIFICATION_TIDAK_PERLU,
            'latitude' => -5.12,
            'longitude' => 105.12,
            'occurred_at' => '2026-12-06 09:30:00',
        ]);

        $this->actingAs($admin)->get(route('admin.priority-work-orders.index', [
            'pasila_work_order_id' => $completed->id,
        ]))->assertOk()
            ->assertSee('DONE-PASILA-001')
            ->assertSee('ROUTING_ROAD_NETWORK_UNAVAILABLE')
            ->assertSee('PASILA_NO_ELIGIBLE_STOPS');
    }

    public function test_workload_panel_exposes_overdue_lane_composition_and_unknown_capacity(): void
    {
        config()->set('ml.web_admin.priority_preview', true);
        $admin = User::factory()->admin()->create();
        $posko = Posko::create([
            'kode_posko' => 'P-05',
            'nama_posko' => 'POSKO 05',
            'is_active' => true,
        ]);
        $team = FieldTeam::create([
            'code' => 'TEAM-P-05',
            'name' => 'Tim POSKO 05',
            'role' => WorkOrder::TEAM_POSKO,
            'posko_id' => $posko->id,
            'is_active' => true,
        ]);
        $workOrder = $this->workOrder($posko, $team, 'WORKLOAD-001', WorkOrderStatus::Ditugaskan);
        $workOrder->update(['due_at' => '2026-12-05 23:59:00']);

        $this->actingAs($admin)->get(route('admin.priority-work-orders.index'))
            ->assertOk()
            ->assertSee('CAPACITY UNKNOWN')
            ->assertSee('POSKO_APKUK: 1')
            ->assertSee('Overdue');
    }

    private function workOrder(Posko $posko, FieldTeam $team, string $code, WorkOrderStatus $status): WorkOrder
    {
        return WorkOrder::create([
            'code' => $code,
            'team_type' => WorkOrder::TEAM_POSKO,
            'work_type' => WorkOrder::TYPE_PEMASANGAN_APKUK,
            'source' => WorkOrder::SOURCE_ADMIN_MANUAL,
            'status' => $status,
            'posko_id' => $posko->id,
            'field_team_id' => $team->id,
            'section_name' => 'SECTION TEST',
            'work_date' => '2026-12-06',
            'shift_code' => 'A',
        ]);
    }
}
