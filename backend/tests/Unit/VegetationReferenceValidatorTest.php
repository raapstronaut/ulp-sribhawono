<?php

namespace Tests\Unit;

use App\Services\Vegetation\VegetationReferenceValidator;
use PHPUnit\Framework\TestCase;

final class VegetationReferenceValidatorTest extends TestCase
{
    public function test_four_sps_distance_categories_are_valid(): void
    {
        $rows = [
            ['upper_distance_m_raw' => '100', 'lower_distance_m_raw' => '3.01', 'category_raw' => 'Baik'],
            ['upper_distance_m_raw' => '3', 'lower_distance_m_raw' => '2.01', 'category_raw' => 'Cukup'],
            ['upper_distance_m_raw' => '2', 'lower_distance_m_raw' => '1.01', 'category_raw' => 'Kurang'],
            ['upper_distance_m_raw' => '1', 'lower_distance_m_raw' => '0.1', 'category_raw' => 'Buruk'],
        ];

        self::assertSame([], (new VegetationReferenceValidator)->validateDistances($rows));
    }

    public function test_overlapping_distance_ranges_are_rejected(): void
    {
        $rows = [
            ['upper_distance_m_raw' => '3', 'lower_distance_m_raw' => '2', 'category_raw' => 'Cukup'],
            ['upper_distance_m_raw' => '2.5', 'lower_distance_m_raw' => '1', 'category_raw' => 'Kurang'],
        ];

        $errors = (new VegetationReferenceValidator)->validateDistances($rows);

        self::assertNotEmpty($errors);
        self::assertStringContainsString('bertabrakan', implode(' ', $errors));
    }

    public function test_duplicate_active_tree_names_are_rejected(): void
    {
        $rows = [
            ['tree_name_raw' => 'AKASIA', 'growth_cm_per_day_raw' => '1', 'status_raw' => 'Active'],
            ['tree_name_raw' => 'akasia', 'growth_cm_per_day_raw' => '2', 'status_raw' => 'Active'],
        ];

        $errors = (new VegetationReferenceValidator)->validateGrowth($rows);

        self::assertNotEmpty($errors);
        self::assertStringContainsString('duplikat', implode(' ', $errors));
    }

    public function test_inactive_and_active_tree_can_coexist(): void
    {
        $rows = [
            ['tree_name_raw' => 'LAIN-LAIN', 'growth_cm_per_day_raw' => '1', 'status_raw' => 'Inactive'],
            ['tree_name_raw' => 'LAIN-LAIN', 'growth_cm_per_day_raw' => '2', 'status_raw' => 'Active'],
        ];

        self::assertSame([], (new VegetationReferenceValidator)->validateGrowth($rows));
    }

    public function test_invalid_growth_is_rejected(): void
    {
        $rows = [
            ['tree_name_raw' => 'BAMBU', 'growth_cm_per_day_raw' => '-1', 'status_raw' => 'Active'],
        ];

        self::assertNotEmpty((new VegetationReferenceValidator)->validateGrowth($rows));
    }

    public function test_extreme_growth_is_rejected(): void
    {
        $rows = [
            ['tree_name_raw' => 'AKASIA', 'growth_cm_per_day_raw' => '1e999', 'status_raw' => 'Active'],
        ];

        self::assertNotEmpty((new VegetationReferenceValidator)->validateGrowth($rows));
    }

    public function test_extreme_and_negative_distances_are_rejected(): void
    {
        $rows = [
            ['upper_distance_m_raw' => '1e999', 'lower_distance_m_raw' => '2', 'category_raw' => 'Baik'],
            ['upper_distance_m_raw' => '1', 'lower_distance_m_raw' => '-1', 'category_raw' => 'Buruk'],
        ];

        $errors = (new VegetationReferenceValidator)->validateDistances($rows);

        self::assertCount(2, $errors);
    }
}