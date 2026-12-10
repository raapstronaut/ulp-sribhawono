<?php

namespace App\Services\Personnel;

use App\Services\Vegetation\ReadOnlySnapshot;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Read-only SPS personnel matching preview. Parses the whole snapshot first
 * (rejecting it entirely on header/row-count errors), then reads the master in
 * one consistent, never-committed snapshot. Writes nothing: no personnel, no
 * account, no role, no access, no team assignment, no deactivation.
 */
final class PersonnelMatchPreview
{
    public const MAX_DETAIL_LIMIT = 100;

    public function __construct(
        private readonly SpsPersonnelRowParser $parser,
        private readonly PersonnelMatchingEngine $engine,
    ) {}

    /**
     * @param  array<int, array<int, mixed>>  $grid  header row first
     * @return array<string, mixed>
     */
    public function preview(array $grid, SpsPersonnelSourceContract $contract, ?int $expectedRows = null, int $limit = 20): array
    {
        if ($limit < 1 || $limit > self::MAX_DETAIL_LIMIT) {
            throw new InvalidArgumentException('Detail limit must be 1–'.self::MAX_DETAIL_LIMIT.'.');
        }
        $parsed = $this->parser->parse($grid, $contract, $expectedRows);
        $report = [
            'read_only' => true,
            'writes_performed' => false,
            'accounts_created' => false,
            'assignments_changed' => false,
            'valid_snapshot' => $parsed['valid'],
            'errors' => $parsed['errors'],
            'provenance' => [
                'contract' => $contract->describe(),
                'data_rows' => $parsed['data_rows'],
                'expected_rows' => $expectedRows,
                'snapshot_sha256' => hash('sha256', json_encode($grid, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR)),
            ],
        ];
        if (! $parsed['valid']) {
            return $report + ['summary' => null, 'samples' => [], 'not_in_source_sample' => []];
        }

        $result = ReadOnlySnapshot::run(DB::connection(),
            fn (): array => $this->engine->match($parsed['records'], PersonnelDirectory::load(), $contract));

        $byStatus = array_fill_keys(PersonnelMatchingEngine::STATUSES, 0);
        $byIssue = [];
        $samples = array_fill_keys(PersonnelMatchingEngine::STATUSES, []);
        foreach ($result['items'] as $item) {
            $byStatus[$item['status']]++;
            foreach ($item['issues'] as $issue) {
                $byIssue[$issue] = ($byIssue[$issue] ?? 0) + 1;
            }
            if (count($samples[$item['status']]) < $limit) {
                $samples[$item['status']][] = $item;
            }
        }
        ksort($byIssue, SORT_STRING);

        return $report + [
            'summary' => [
                'source_records' => count($parsed['records']),
                'identities_evaluated' => count($result['items']),
                'by_status' => $byStatus,
                'by_issue' => $byIssue,
                'matched_with_login_account' => count(array_filter($result['items'], fn (array $i) => $i['has_login_account'])),
                'existing_not_in_source' => count($result['not_in_source']),
                'existing_without_code' => $result['existing_without_code'],
            ],
            'samples' => $samples,
            // Never deactivated or deleted on the basis of SPS absence.
            'not_in_source_sample' => array_map(fn (array $p) => [
                'personnel_id' => $p['id'], 'personnel_code' => $p['personnel_code'], 'name' => $p['name'], 'action' => 'NONE',
            ], array_slice($result['not_in_source'], 0, $limit)),
        ];
    }
}
