<?php

namespace App\Services\Vegetation;

/**
 * Advisory ranking inside the ROW vegetation (SPS) lane only. Separate from
 * RowDailyPreviewPlanner/generator order, never merged with APKUK ranking and
 * never a cross-lane global order.
 */
final class RowVegetationPriorityRanking
{
    public const LANE = 'ROW_VEGETASI_SPS';

    /** @param array<string, mixed> $item */
    public static function isRankable(array $item): bool
    {
        return ($item['status'] ?? null) === RowVegetationRiskPreview::STATUS_ASSESSED
            && ($item['priority_hint']['value'] ?? null) !== null
            && ($item['operational_guard']['active_row_conflict'] ?? null) === null;
    }

    /**
     * Higher hint first, then smaller actual cable distance, then ID POHON as an
     * exact string. The hypothetical projection is information only and is
     * deliberately not used for ordering.
     *
     * @param  array<string, mixed>  $a
     * @param  array<string, mixed>  $b
     */
    public static function compare(array $a, array $b): int
    {
        $order = [-(int) $a['priority_hint']['value'], (float) $a['actual_condition']['cable_distance_m']]
            <=> [-(int) $b['priority_hint']['value'], (float) $b['actual_condition']['cable_distance_m']];

        // strcmp, not <=>: PHP compares numeric strings numerically ("010" == "10").
        return $order !== 0 ? $order : strcmp((string) $a['id_pohon'], (string) $b['id_pohon']);
    }

    /**
     * @param  array<int, array<string, mixed>>  $items
     * @return array<string, mixed>
     */
    public function rank(array $items, int $limit, ?int $eligibleTotal = null): array
    {
        $rankable = array_values(array_filter($items, [self::class, 'isRankable']));
        usort($rankable, [self::class, 'compare']);
        $rankable = array_slice($rankable, 0, max(0, $limit));
        foreach ($rankable as $position => &$item) {
            $item['lane_rank'] = $position + 1;
        }
        unset($item);

        return [
            'lane' => self::LANE,
            'items' => $rankable,
            'eligible_total' => $eligibleTotal ?? count(array_filter($items, [self::class, 'isRankable'])),
            'global_order' => null,
            'affects_generator' => false,
            'apkuk_ranking_touched' => false,
            'automatic_dispatch_allowed' => false,
            'order_basis' => ['priority_hint DESC', 'actual_cable_distance_m ASC', 'id_pohon (string)'],
            'explanation' => 'Urutan advisory lane ROW vegetasi SPS saja; bukan urutan generator, bukan ranking APKUK, bukan ranking global.',
        ];
    }
}
