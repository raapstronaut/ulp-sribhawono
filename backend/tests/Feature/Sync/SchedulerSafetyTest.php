<?php

namespace Tests\Feature\Sync;

use App\Support\SpsScheduler;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

class SchedulerSafetyTest extends TestCase
{
    public function test_scheduler_is_disabled_by_default_and_explicit_false(): void
    {
        config(['sps_sync.scheduler_enabled' => false]);
        $commands = collect(app(Schedule::class)->events())->pluck('command')->all();

        $this->assertSame([], array_values(array_filter($commands, fn (string $command) => str_contains($command, ':sync'))));

        SpsScheduler::register(app(Schedule::class));
        $commands = collect(app(Schedule::class)->events())->pluck('command')->all();
        $this->assertSame([], array_values(array_filter($commands, fn (string $command) => str_contains($command, ':sync'))));
    }

    public function test_explicit_enabled_registers_all_three_sync_commands_in_scheduled_mode(): void
    {
        config(['sps_sync.scheduler_enabled' => true]);
        SpsScheduler::register(app(Schedule::class));

        $commands = collect(app(Schedule::class)->events())->pluck('command')->filter(
            fn (string $command) => str_contains($command, ':sync'),
        )->map(fn (string $command) => preg_replace('/^.*?artisan"?\s+/', '', $command))->values()->all();

        $this->assertSame([
            'gangguan:sync --scheduled',
            'apkuk:sync --scheduled',
            'keypoint:sync --scheduled',
        ], $commands);
    }

    public function test_scheduled_mode_refuses_to_run_when_flag_is_disabled(): void
    {
        config(['sps_sync.scheduler_enabled' => false]);

        foreach (['gangguan:sync', 'apkuk:sync', 'keypoint:sync'] as $command) {
            $this->assertSame(1, Artisan::call($command, ['--scheduled' => true]));
            $this->assertStringContainsString('nonaktif', Artisan::output());
        }
    }
}
