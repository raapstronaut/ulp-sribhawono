<?php

namespace Tests\Unit;

use App\Services\Vegetation\ReadOnlySnapshot;
use Illuminate\Database\Connection;
use Mockery;
use RuntimeException;
use Tests\TestCase;

final class ReadOnlySnapshotTest extends TestCase
{
    private function pg(int $level): Connection
    {
        $db = Mockery::mock(Connection::class);
        $db->shouldReceive('getDriverName')->andReturn('pgsql');
        $db->shouldReceive('transactionLevel')->andReturn($level);

        return $db;
    }

    public function test_pgsql_own_transaction_sets_repeatable_read_read_only_first_and_rolls_back(): void
    {
        $db = $this->pg(0);
        $db->shouldReceive('beginTransaction')->once()->ordered();
        $db->shouldReceive('statement')->once()->with('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY')->ordered();
        $db->shouldReceive('rollBack')->once()->ordered();
        $db->shouldNotReceive('commit');

        $this->assertSame('ok', ReadOnlySnapshot::run($db, fn () => 'ok'));
    }

    public function test_rollback_runs_when_transaction_setup_fails(): void
    {
        $db = $this->pg(0);
        $db->shouldReceive('beginTransaction')->once();
        $db->shouldReceive('statement')->once()->andThrow(new RuntimeException('setup failed'));
        $db->shouldReceive('rollBack')->once();
        $ran = false;

        try {
            ReadOnlySnapshot::run($db, function () use (&$ran) {
                $ran = true;
            });
            $this->fail('Setup failure must propagate.');
        } catch (RuntimeException $e) {
            $this->assertSame('setup failed', $e->getMessage());
        }
        $this->assertFalse($ran);
    }

    public function test_rollback_runs_when_work_fails(): void
    {
        $db = $this->pg(0);
        $db->shouldReceive('beginTransaction')->once();
        $db->shouldReceive('statement')->once();
        $db->shouldReceive('rollBack')->once();
        $this->expectExceptionMessage('boom');
        ReadOnlySnapshot::run($db, fn () => throw new RuntimeException('boom'));
    }

    public function test_existing_pgsql_transaction_must_be_read_only_with_consistent_snapshot(): void
    {
        foreach ([
            ['on', 'repeatable read', true],
            ['on', 'serializable', true],
            ['off', 'repeatable read', false],
            ['on', 'read committed', false],
        ] as [$readOnly, $isolation, $allowed]) {
            $db = $this->pg(1);
            $db->shouldReceive('selectOne')->once()->andReturn((object) ['read_only' => $readOnly, 'isolation' => $isolation]);
            $db->shouldNotReceive('statement');
            // Allowed: savepoint opened and always rolled back. Refused: nothing opened.
            $db->shouldReceive('beginTransaction')->times($allowed ? 1 : 0);
            $db->shouldReceive('rollBack')->times($allowed ? 1 : 0);
            try {
                $this->assertSame('ok', ReadOnlySnapshot::run($db, fn () => 'ok'));
                $this->assertTrue($allowed, "$readOnly/$isolation should be refused");
            } catch (RuntimeException) {
                $this->assertFalse($allowed, "$readOnly/$isolation should be allowed");
            }
        }
    }

    public function test_sqlite_runs_inside_a_rolled_back_transaction(): void
    {
        $db = Mockery::mock(Connection::class);
        $db->shouldReceive('getDriverName')->andReturn('sqlite');
        $db->shouldReceive('transactionLevel')->andReturn(0);
        $db->shouldReceive('beginTransaction')->once();
        $db->shouldNotReceive('statement');
        $db->shouldReceive('rollBack')->once();
        $this->assertSame(1, ReadOnlySnapshot::run($db, fn () => 1));
    }
}
