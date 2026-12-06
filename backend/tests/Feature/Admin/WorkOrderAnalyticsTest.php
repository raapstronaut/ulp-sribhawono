<?php

namespace Tests\Feature\Admin;

use App\Enums\WorkOrderStatus;
use App\Models\WorkOrder;
use App\Services\Admin\WorkOrderAnalyticsService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WorkOrderAnalyticsTest extends TestCase
{
    use RefreshDatabase;

    public function test_forwarded_cancelled_and_active_are_excluded_from_physical_completion_metrics(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 10, 28, 12, 0, 0, 'Asia/Jakarta'));

        try {
            $this->order('SELESAI-TEPAT', WorkOrderStatus::Selesai, '08:00', '10:00', '11:00');
            $this->order('SELESAI-LAMBAT', WorkOrderStatus::Selesai, '07:00', '11:00', '10:00');
            $this->order('DITERUSKAN', WorkOrderStatus::SelesaiDiteruskan, '01:00', '11:30', '02:00');
            $this->order('DIBATALKAN', WorkOrderStatus::Dibatalkan);
            $this->order('AKTIF', WorkOrderStatus::Dikerjakan, '00:00', null, '00:01');

            $stats = app(WorkOrderAnalyticsService::class)->summarize([
                'from' => '2026-10-28',
                'to' => '2026-10-28',
            ]);

            $this->assertSame([
                'total' => 5,
                'active' => 1,
                'completed' => 2,
                'forwarded' => 1,
                'cancelled' => 1,
                'on_time' => 1,
                'late_completed' => 1,
                'overdue_active' => 1,
                'on_time_rate' => 50.0,
                'avg_hours' => 3.0,
            ], $stats['performance']);

            $rows = iterator_to_array(app(WorkOrderAnalyticsService::class)->exportRows([
                'from' => '2026-10-28',
                'to' => '2026-10-28',
            ]));
            $header = array_shift($rows);
            $forwarded = collect($rows)->first(fn (array $row) => $row[0] === 'WO-DITERUSKAN');
            $this->assertSame('tepat_waktu', $header[14]);
            $this->assertNull($forwarded[14]);
        } finally {
            Carbon::setTestNow();
        }
    }

    private function order(
        string $code,
        WorkOrderStatus $status,
        ?string $started = null,
        ?string $completed = null,
        ?string $due = null
    ): WorkOrder {
        $at = fn (?string $time) => $time === null ? null : Carbon::parse('2026-10-28 '.$time, 'Asia/Jakarta');

        return WorkOrder::query()->forceCreate([
            'code' => 'WO-'.$code,
            'team_type' => WorkOrder::TEAM_POSKO,
            'work_type' => WorkOrder::TYPE_P0,
            'source' => WorkOrder::SOURCE_ADMIN_MANUAL,
            'status' => $status,
            'work_date' => '2026-10-28',
            'shift_code' => 'A',
            'started_at' => $at($started),
            'completed_at' => $at($completed),
            'due_at' => $at($due),
        ]);
    }
}
