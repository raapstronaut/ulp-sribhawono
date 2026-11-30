<?php

namespace Tests\Feature\Operations;

use App\Enums\WorkOrderStatus;
use App\Models\FieldTeam;
use App\Models\Posko;
use App\Models\WorkOrder;
use App\Services\ShiftService;
use Carbon\Carbon;

/** Read-only API filters with synthetic WO fixtures; no generator execution. */
class MobileWorkFeedFilterTest extends OperationsTestCase
{
    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs($this->fieldAccount($this->poskoTeam, 'feed_filters'), 'sanctum');
    }

    private function wo(array $overrides = []): WorkOrder
    {
        return WorkOrder::create(array_replace([
            'code' => sprintf('WO-FILTER-%04d', ++$this->sequence),
            'team_type' => WorkOrder::TEAM_POSKO,
            'work_type' => WorkOrder::TYPE_PEMASANGAN_APKUK,
            'source' => WorkOrder::SOURCE_ADMIN_MANUAL,
            'status' => WorkOrderStatus::Ditugaskan,
            'posko_id' => $this->posko->id,
            'penyulang_id' => $this->penyulang->id,
            'work_date' => '2026-10-28',
            'shift_code' => 'A',
            'due_at' => now()->addHour(),
        ], $overrides));
    }

    private function feed(array $filters = []): \Illuminate\Testing\TestResponse
    {
        return $this->getJson('/api/v1/mobile/work-feed?'.http_build_query($filters));
    }

    public function test_default_active_history_and_all_scope_with_status_intersection(): void
    {
        $assigned = $this->wo();
        $started = $this->wo(['status' => WorkOrderStatus::Dikerjakan]);
        $done = $this->wo(['status' => WorkOrderStatus::Selesai]);
        $cancelled = $this->wo(['status' => WorkOrderStatus::Dibatalkan]);
        $this->feed()->assertOk()->assertJsonPath('meta.scope', 'active')->assertJsonPath('meta.total', 2);
        $this->feed(['scope' => 'history'])->assertOk()->assertJsonPath('meta.total', 2);
        $this->feed(['scope' => 'all'])->assertOk()->assertJsonPath('meta.total', 4);
        $this->feed(['status' => 'DIKERJAKAN'])->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $started->id);
        $response = $this->feed(['scope' => 'all', 'status' => 'DITUGASKAN,SELESAI,DITUGASKAN'])->assertOk()->assertJsonPath('meta.total', 2);
        $this->assertEqualsCanonicalizing([$assigned->id, $done->id], array_column($response->json('data'), 'id'));
        $this->feed(['status' => 'SELESAI'])->assertOk()->assertJsonPath('meta.total', 0);
        $this->feed(['scope' => 'history', 'status' => 'DIBATALKAN'])->assertOk()->assertJsonPath('data.0.id', $cancelled->id);
    }

    public function test_filters_apply_before_pagination_and_total_is_scoped(): void
    {
        $otherPosko = Posko::create(['kode_posko' => 'JABUNG', 'nama_posko' => 'JABUNG']);
        $otherTeam = FieldTeam::create(['code' => 'POSKO-PUGUNG-B', 'name' => 'Tim B', 'role' => 'POSKO', 'posko_id' => $this->posko->id]);
        foreach (range(1, 55) as $i) {
            $this->wo(['work_date' => '2026-10-27']);
        }
        $matching = [];
        foreach (range(1, 52) as $i) {
            $matching[] = $this->wo(['status' => WorkOrderStatus::Dikerjakan])->id;
        }
        $this->wo(['status' => WorkOrderStatus::Dikerjakan, 'posko_id' => $otherPosko->id]);
        $this->wo(['status' => WorkOrderStatus::Dikerjakan, 'field_team_id' => $otherTeam->id]);
        $this->wo(['status' => WorkOrderStatus::Dikerjakan, 'team_type' => WorkOrder::TEAM_ROW, 'work_type' => WorkOrder::TYPE_RABAS]);
        $filters = ['status' => 'DIKERJAKAN', 'work_date' => '2026-10-28'];
        $first = $this->feed($filters)->assertOk()->assertJsonPath('meta.total', 52)->assertJsonPath('meta.last_page', 2)->assertJsonCount(50, 'data');
        $second = $this->feed($filters + ['page' => 2])->assertOk()->assertJsonPath('meta.total', 52)->assertJsonPath('meta.page', 2)->assertJsonCount(2, 'data');
        $this->assertEqualsCanonicalizing($matching, array_merge(array_column($first->json('data'), 'id'), array_column($second->json('data'), 'id')));
        $this->feed(['scope' => 'all'])->assertOk()->assertJsonPath('meta.total', 107);
    }

    public function test_date_range_is_inclusive_and_shift_c_uses_operational_date(): void
    {
        $this->travelTo(Carbon::create(2026, 10, 29, 2, 0, 0, ShiftService::TIMEZONE));
        $this->wo(['work_date' => '2026-10-26']);
        $first = $this->wo(['work_date' => '2026-10-27']);
        $night = $this->wo(['work_date' => '2026-10-28', 'shift_code' => 'C']);
        $this->wo(['work_date' => '2026-10-29']);
        $date = app(ShiftService::class)->operationalDate();
        $this->assertSame('2026-10-28', $date);
        $this->feed(['work_date' => $date])->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $night->id)->assertJsonPath('data.0.shift_code', 'C');
        $response = $this->feed(['date_from' => '2026-10-27', 'date_to' => $date])->assertOk()->assertJsonPath('meta.total', 2);
        $this->assertEqualsCanonicalizing([$first->id, $night->id], array_column($response->json('data'), 'id'));
    }

    public function test_invalid_filters_fail_closed_with_422(): void
    {
        foreach ([
            [['scope' => 'unknown'], 'scope'],
            [['status' => 'TERLAMBAT'], 'status'],
            [['status' => 'DIKERJAKAN,'], 'status'],
            [['status' => ['DIKERJAKAN']], 'status'],
            [['status' => ''], 'status'],
            [['work_date' => '2026-02-30'], 'work_date'],
            [['work_date' => '2026-1-2'], 'work_date'],
            [['work_date' => '0000-01-01'], 'work_date'],
            [['work_date' => ['2026-10-28']], 'work_date'],
            [['date_from' => '2026-10-28'], 'date_to'],
            [['date_to' => '2026-10-28'], 'date_from'],
            [['date_from' => '2026-10-29', 'date_to' => '2026-10-28'], 'date_to'],
            [['work_date' => '2026-10-28', 'date_from' => '2026-10-27', 'date_to' => '2026-10-28'], 'work_date'],
        ] as [$filters, $field]) {
            $this->feed($filters)->assertUnprocessable()->assertJsonValidationErrors($field);
        }
    }

    public function test_non_posko_scope_remains_restricted(): void
    {
        $this->wo();
        $row = $this->wo(['team_type' => WorkOrder::TEAM_ROW, 'work_type' => WorkOrder::TYPE_RABAS, 'posko_id' => null, 'shift_code' => null, 'field_team_id' => $this->rowTeam->id]);
        $this->actingAs($this->fieldAccount($this->rowTeam, 'feed_row'), 'sanctum');
        $this->feed(['scope' => 'all', 'work_date' => '2026-10-28'])->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $row->id);
        $this->actingAs($this->fieldAccount($this->inspeksiTeam, 'feed_inspection'), 'sanctum');
        $this->feed(['scope' => 'all'])->assertOk()->assertJsonPath('meta.total', 0);
    }
}
