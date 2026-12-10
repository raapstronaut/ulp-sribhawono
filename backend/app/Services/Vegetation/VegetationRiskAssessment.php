<?php

namespace App\Services\Vegetation;

final class VegetationRiskAssessment
{
    public function __construct(private readonly VegetationReferenceValidator $validator) {}

    public function assess(array $observation, array $growth, array $distances, int $days = 30): array
    {
        if ($days < 0 || $days > 365) {
            throw new \InvalidArgumentException('Projection horizon must be 0–365 days.');
        }
        $issues = [];
        $name = $this->normalize($observation['tree_name'] ?? '');
        $matches = array_values(array_filter($growth, fn (array $r): bool =>
            $name !== '' && $this->normalize($r['tree_name_raw'] ?? '') === $name
            && $this->normalize($r['status_raw'] ?? '') === 'ACTIVE'));
        $rate = null;
        if (count($matches) === 1 && $this->verified($matches[0])) {
            $rate = $this->number($matches[0]['growth_cm_per_day_raw'] ?? null);
        }
        if ($rate === null) {
            $issues[] = 'GROWTH_REFERENCE_MISSING_AMBIGUOUS_OR_UNVERIFIED';
        }
        $categories = array_map(fn (array $r): string => $this->normalize($r['category_raw'] ?? ''), $distances);
        sort($categories);
        $rangesValid = $categories === ['BAIK', 'BURUK', 'CUKUP', 'KURANG']
            && $this->validator->validateDistances($distances) === [];
        foreach ($distances as $r) {
            $rangesValid = $rangesValid && $this->verified($r)
                && $this->number($r['lower_distance_m_raw'] ?? null) !== null
                && $this->number($r['upper_distance_m_raw'] ?? null) !== null;
        }
        if (!$rangesValid) {
            $issues[] = 'DISTANCE_REFERENCES_INVALID_OR_UNVERIFIED';
        }
        $cable = $this->number($observation['cable_distance_m'] ?? null);
        $pole = $this->number($observation['pole_distance_m'] ?? null);
        $category = $rangesValid && $cable !== null ? $this->classify($cable, $distances) : null;
        if ($cable === null) {
            $issues[] = 'CABLE_DISTANCE_MISSING_OR_INVALID';
        } elseif ($category === null) {
            $issues[] = 'CABLE_DISTANCE_UNCLASSIFIED';
        }
        if ($pole === null) {
            $issues[] = 'POLE_DISTANCE_MISSING_OR_INVALID';
        }
        $growthM = $rate === null ? null : $rate / 100 * $days;
        if ($growthM !== null && !is_finite($growthM)) {
            $growthM = null;
            $issues[] = 'PROJECTION_OVERFLOW';
        }
        // Hypothetical directional scenario only; never an actual clearance forecast.
        $scenario = $cable !== null && $growthM !== null ? max(0.0, $cable - $growthM) : null;
        $scenarioCategory = $rangesValid && $scenario !== null ? $this->classify($scenario, $distances) : null;
        return [
            'tree_name_normalized' => $name,
            'growth_cm_per_day' => $rate,
            'growth_reference_row' => $rate !== null ? ($matches[0]['source_row_number'] ?? null) : null,
            'cable_distance_m' => $cable,
            'pole_distance_m' => $pole,
            'cable_category' => $category,
            'row_priority_hint' => ['BURUK' => 4, 'KURANG' => 3, 'CUKUP' => 2, 'BAIK' => 1][$category ?? ''] ?? null,
            'projection_days' => $days,
            'reference_growth_m' => $growthM,
            'hypothetical_cable_distance_m' => $scenario,
            'hypothetical_cable_category' => $scenarioCategory,
            'projection_assumption' => 'ASSUMED_FULL_GROWTH_TOWARD_CABLE_NOT_A_FORECAST',
            'issues' => $issues,
            'requires_review' => $issues !== [] || $category === 'BURUK',
            'automatic_dispatch_allowed' => false,
        ];
    }

    private function classify(float $distance, array $ranges): ?string
    {
        foreach ($ranges as $r) {
            if ($distance >= (float) $r['lower_distance_m_raw'] && $distance <= (float) $r['upper_distance_m_raw']) {
                return $this->normalize($r['category_raw']);
            }
        }
        return null; // No interpolation across SPS gaps or extrapolation outside range.
    }

    private function normalize(mixed $value): string
    {
        return is_string($value) ? mb_strtoupper(trim($value)) : '';
    }

    private function number(mixed $value): ?float
    {
        if (!is_numeric($value)) return null;
        $number = (float) $value;
        return is_finite($number) && $number >= 0 ? $number : null;
    }

    private function verified(array $row): bool
    {
        return in_array($row['is_verified'] ?? false, [true, 1, '1'], true);
    }
}