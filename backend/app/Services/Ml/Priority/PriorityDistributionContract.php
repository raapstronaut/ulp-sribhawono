<?php

namespace App\Services\Ml\Priority;

/**
 * Structural contract for ML-02 preview input. This validator only checks
 * explicit data and safety invariants; it does not invent policy values.
 */
final class PriorityDistributionContract
{
    public const MODE_PREVIEW_ONLY = 'PREVIEW_ONLY';

    public const STATUS_READY = 'READY';

    public const STATUS_BLOCKED = 'BLOCKED';

    public const REASON_PREVIEW_ONLY = 'PREVIEW_ONLY';

    public const REASON_CAPACITY_UNAVAILABLE = 'CAPACITY_UNAVAILABLE';

    public const REASON_WORKLOAD_UNKNOWN = 'WORKLOAD_UNKNOWN';

    public const REASON_POLICY_UNDECIDED = 'POLICY_UNDECIDED';

    public const REASON_SKILL_UNVERIFIED = 'SKILL_UNVERIFIED';

    /**
     * @param array<string, mixed> $input
     * @return array{status: string, valid: bool, reason_codes: array<int, string>, missing_data: array<int, string>}
     */
    public function validate(array $input): array
    {
        $reasons = [self::REASON_PREVIEW_ONLY];
        $missing = [];

        if (($input['mode'] ?? self::MODE_PREVIEW_ONLY) !== self::MODE_PREVIEW_ONLY) {
            $reasons[] = self::REASON_POLICY_UNDECIDED;
        }
        if (($input['write_intent'] ?? false) !== false) {
            $reasons[] = self::REASON_PREVIEW_ONLY;
        }
        foreach (['snapshot_version', 'planning_cutoff_at'] as $field) {
            if (! is_string($input[$field] ?? null) || trim($input[$field]) === '') {
                $missing[] = $field;
            }
        }
        if (! is_array($input['work_orders'] ?? null)) {
            $missing[] = 'work_orders';
        }
        if (! is_array($input['eligibility'] ?? null)) {
            $missing[] = 'eligibility';
        }

        if ($missing !== []) {
            $reasons[] = self::REASON_POLICY_UNDECIDED;
        }

        return [
            'status' => $missing === [] && count(array_unique($reasons)) === 1 ? self::STATUS_READY : self::STATUS_BLOCKED,
            'valid' => $missing === [] && count(array_unique($reasons)) === 1,
            'reason_codes' => array_values(array_unique($reasons)),
            'missing_data' => array_values(array_unique($missing)),
        ];
    }
}
