<?php

namespace Tests\Unit;

use App\Models\WorkOrderLocationTarget as T;
use App\Services\Vegetation\ActiveRowTargetIndex;
use App\Services\Work\RowPointConflictGuard;
use PHPUnit\Framework\TestCase;

final class ActiveRowTargetIndexTest extends TestCase
{
    private function brute(array $candidate, array $active): bool
    {
        foreach ($active as $other) {
            if (RowPointConflictGuard::targetsConflict($candidate, $other)) {
                return true;
            }
        }

        return false;
    }

    private function tree(string $id, ?string $lat, ?string $lon): array
    {
        return ['target_type' => T::TYPE_VEGETASI, 'target_key' => 'POHON:'.$id, 'latitude' => $lat, 'longitude' => $lon];
    }

    public function test_legacy_and_inconsistent_targets_match_the_guard(): void
    {
        $active = [
            $this->tree('1', '-5.3000000', '105.3000000'),                                                         // another tree: no GPS conflict
            ['target_type' => T::TYPE_INSPEKSI, 'target_key' => 'POHON:9', 'latitude' => '-5.3100000', 'longitude' => '105.3100000'], // inconsistent type
            ['target_type' => T::TYPE_VEGETASI, 'target_key' => 'VEGETASI:77', 'latitude' => '-5.3200000', 'longitude' => '105.3200000'], // legacy key
            ['target_type' => T::TYPE_KEYPOINT, 'target_key' => 'KEYPOINT:1', 'latitude' => '-5.3300004', 'longitude' => '105.3300000'],
            ['target_type' => T::TYPE_INSPEKSI, 'target_key' => 'INSPEKSI:x', 'latitude' => null, 'longitude' => null],
            ['target_type' => null, 'target_key' => 'POHON:000555', 'latitude' => null, 'longitude' => null],
        ];
        $index = new ActiveRowTargetIndex($active);
        $cases = [
            [$this->tree('2', '-5.3000000', '105.3000000'), null],
            [$this->tree('3', '-5.3100000', '105.3100000'), ActiveRowTargetIndex::CONFLICT_AT_POINT],
            [$this->tree('4', '-5.3200000', '105.3200000'), ActiveRowTargetIndex::CONFLICT_AT_POINT],
            [$this->tree('5', '-5.3300000', '105.3300000'), ActiveRowTargetIndex::CONFLICT_AT_POINT],
            [$this->tree('6', '-5.3300010', '105.3300000'), null], // 6e-7 from the keypoint
            [$this->tree('000555', null, null), ActiveRowTargetIndex::CONFLICT_SAME_TARGET],
            [$this->tree('555', null, null), null], // leading zero is a different identity
        ];
        foreach ($cases as [$candidate, $expected]) {
            $this->assertSame($expected, $index->conflict($candidate), $candidate['target_key']);
            $this->assertSame($expected !== null, $this->brute($candidate, $active), $candidate['target_key']);
        }
        $this->assertSame(6, $index->count());
    }

    public function test_bucketed_index_equals_brute_force_guard_on_dense_fuzz(): void
    {
        mt_srand(20261210);
        $types = [T::TYPE_VEGETASI, T::TYPE_INSPEKSI, T::TYPE_KEYPOINT, T::TYPE_WORK_ORDER, null];
        $prefixes = ['POHON:', 'VEGETASI:', 'INSPEKSI:', 'KEYPOINT:', 'WO:'];
        $coordinate = fn (): string => number_format(-5.3 + mt_rand(-400, 400) / 1e7, 7, '.', '');
        $active = [];
        for ($i = 0; $i < 60; $i++) {
            $active[] = [
                'target_type' => $types[mt_rand(0, 4)],
                'target_key' => $prefixes[mt_rand(0, 4)].mt_rand(1, 50),
                'latitude' => mt_rand(0, 9) === 0 ? null : $coordinate(),
                'longitude' => '105.3000000',
            ];
        }
        $index = new ActiveRowTargetIndex($active);
        $conflicts = 0;
        for ($i = 0; $i < 400; $i++) {
            $candidate = $this->tree((string) mt_rand(1, 200), $coordinate(), '105.3000000');
            $expected = $this->brute($candidate, $active);
            $conflicts += $expected ? 1 : 0;
            $this->assertSame($expected, $index->conflict($candidate) !== null, json_encode($candidate));
        }
        $this->assertGreaterThan(0, $conflicts);
        $this->assertLessThan(400, $conflicts);
    }
}
