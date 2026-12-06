<?php

namespace App\Services\Ml\Priority;

/**
 * Deterministic lane display preview. It never creates a cross-lane score.
 * APKUK keeps the existing engine rank; other lanes may only be displayed by
 * explicit due-date evidence, and remain UNKNOWN for business priority.
 */
final class LanePriorityPreview
{
    public const STATUS_READY = 'READY';

    public const STATUS_UNKNOWN = 'UNKNOWN';

    public const STATUS_BLOCKED = 'BLOCKED';

    public const REASON_UNDECIDED_BUSINESS_PRIORITY = 'UNDECIDED_BUSINESS_PRIORITY';

    public const REASON_DUE_DATE_DISPLAY_ONLY = 'DUE_DATE_DISPLAY_ONLY_NOT_BUSINESS_WEIGHT';

    /**
     * @param array<string, mixed> $evaluation
     * @param array<int, array<string, mixed>> $snapshots
     * @return array<string, mixed>
     */
    public function preview(array $evaluation, array $snapshots, ?string $asOf = null): array
    {
        $snapshotById = [];
        foreach ($snapshots as $snapshot) {
            $id = (string) ($snapshot['id'] ?? '');
            if ($id !== '') {
                $snapshotById[$id] = $snapshot;
            }
        }

        $byLane = [];
        foreach ((array) ($evaluation['items'] ?? []) as $item) {
            $lane = (string) ($item['lane'] ?? 'UNKNOWN');
            $byLane[$lane][] = $item;
        }

        $lanes = [];
        foreach (PriorityWorkOrderDashboardService::LANE_LABELS as $lane => $label) {
            $items = $byLane[$lane] ?? [];
            $isApkuk = $lane === WorkOrderEligibilityEngine::LANE_POSKO_APKUK;
            $eligible = array_values(array_filter($items, static fn (array $item): bool => ($item['eligibility'] ?? 'BLOCKED') === 'ELIGIBLE'));
            $blocked = count($items) - count($eligible);
            $status = $blocked > 0 && $eligible === [] ? self::STATUS_BLOCKED : ($isApkuk ? self::STATUS_READY : self::STATUS_UNKNOWN);
            $reasonCodes = $isApkuk ? [] : [self::REASON_UNDECIDED_BUSINESS_PRIORITY];

            usort($items, function (array $left, array $right) use ($snapshotById, $isApkuk, $asOf): int {
                if ($isApkuk) {
                    $leftRank = $left['recommendation_rank'] ?? PHP_INT_MAX;
                    $rightRank = $right['recommendation_rank'] ?? PHP_INT_MAX;
                    if ($leftRank !== $rightRank) {
                        return $leftRank <=> $rightRank;
                    }
                } else {
                    $leftSnapshot = $snapshotById[(string) ($left['identity']['id'] ?? '')] ?? [];
                    $rightSnapshot = $snapshotById[(string) ($right['identity']['id'] ?? '')] ?? [];
                    $leftDue = $this->dueSortKey($leftSnapshot, $asOf);
                    $rightDue = $this->dueSortKey($rightSnapshot, $asOf);
                    if ($leftDue !== $rightDue) {
                        return $leftDue <=> $rightDue;
                    }
                }

                return (string) ($left['identity']['code'] ?? '') <=> (string) ($right['identity']['code'] ?? '');
            });

            $displayOrder = 1;
            foreach ($items as &$item) {
                $item['display_order'] = $displayOrder++;
                $item['priority_rank'] = $isApkuk && $item['eligibility'] === 'ELIGIBLE'
                    ? $item['recommendation_rank']
                    : null;
                $item['priority_status'] = $isApkuk && $item['eligibility'] === 'ELIGIBLE'
                    ? self::STATUS_READY
                    : ($item['eligibility'] === 'ELIGIBLE' ? self::STATUS_UNKNOWN : self::STATUS_BLOCKED);
                if (! $isApkuk && $item['eligibility'] === 'ELIGIBLE') {
                    $item['reason_codes'] = array_values(array_unique(array_merge(
                        (array) ($item['reason_codes'] ?? []),
                        [self::REASON_UNDECIDED_BUSINESS_PRIORITY, self::REASON_DUE_DATE_DISPLAY_ONLY],
                    )));
                }
            }
            unset($item);

            $lanes[$lane] = [
                'label' => $label,
                'status' => $status,
                'reason_codes' => $reasonCodes,
                'items' => $items,
                'eligible' => count($eligible),
                'blocked' => $blocked,
                'global_order' => null,
                'explanation' => $isApkuk
                    ? 'Baseline APKUK existing b2.1; hanya berlaku di lane APKUK.'
                    : 'Priority UNKNOWN. Urutan due-date hanya display aid, bukan bobot bisnis atau ranking global.',
            ];
        }

        return [
            'status' => collect($lanes)->contains(fn (array $lane): bool => $lane['status'] === self::STATUS_BLOCKED)
                ? self::STATUS_BLOCKED
                : (collect($lanes)->contains(fn (array $lane): bool => $lane['status'] === self::STATUS_UNKNOWN)
                    ? self::STATUS_UNKNOWN : self::STATUS_READY),
            'lanes' => $lanes,
            'global_order' => null,
            'as_of' => $asOf,
            'read_only' => true,
        ];
    }

    /** @param array<string, mixed> $snapshot */
    private function dueSortKey(array $snapshot, ?string $asOf): string
    {
        $due = trim((string) ($snapshot['due_at'] ?? ''));
        if ($due === '') {
            return '2|9999-12-31T23:59:59Z';
        }

        $overdue = ($snapshot['overdue'] ?? false) === true ? '0' : '1';

        return $overdue.'|'.$due;
    }
}
