<?php

namespace App\Services\Pasila;

use Carbon\CarbonImmutable;
use Throwable;

/**
 * Read-only PASILA planning preview.
 *
 * The service consumes a versioned snapshot and never queries or mutates an
 * operational model. It fails closed unless APKUK completion evidence, POSKO
 * ownership, eligible stops, a verified ULP destination, shift window, and
 * road-network travel data are all present.
 */
final class PasilaPlanningPreview
{
    public const REASON_APKUK_NOT_COMPLETED = 'APKUK_NOT_COMPLETED';

    public const REASON_APKUK_COMPLETION_NOT_VERIFIED = 'APKUK_COMPLETION_NOT_VERIFIED';

    public const REASON_APKUK_COMPLETION_LOCATION_MISSING = 'APKUK_COMPLETION_LOCATION_MISSING';

    public const REASON_APKUK_COMPLETION_LOCATION_INVALID = 'APKUK_COMPLETION_LOCATION_INVALID';

    public const REASON_POSKO_MISSING = 'PASILA_POSKO_MISSING';

    public const REASON_POSKO_OWNERSHIP_UNVERIFIED = 'PASILA_POSKO_OWNERSHIP_UNVERIFIED';

    public const REASON_NO_ELIGIBLE_STOPS = 'PASILA_NO_ELIGIBLE_STOPS';

    public const REASON_STOP_OUTSIDE_POSKO_SCOPE = 'PASILA_STOP_OUTSIDE_POSKO_SCOPE';

    public const REASON_STOP_LOCATION_INVALID = 'PASILA_STOP_LOCATION_INVALID';

    public const REASON_STOP_SECTION_MISSING = 'PASILA_STOP_SECTION_MISSING';

    public const REASON_STOP_PENYULANG_MISSING = 'PASILA_STOP_PENYULANG_MISSING';

    public const REASON_STOP_ACCESS_UNVERIFIED = 'PASILA_STOP_ACCESS_UNVERIFIED';

    public const REASON_STOP_SAFETY_UNVERIFIED = 'PASILA_STOP_SAFETY_UNVERIFIED';

    public const REASON_STOP_DURATION_MISSING = 'PASILA_STOP_DURATION_MISSING';

    public const REASON_STOP_POLICY_MISSING = 'PASILA_STOP_SELECTION_POLICY_MISSING';

    public const REASON_DESTINATION_COORDINATE_MISSING = 'PASILA_DESTINATION_COORDINATE_MISSING';

    public const REASON_DESTINATION_COORDINATE_INVALID = 'PASILA_DESTINATION_COORDINATE_INVALID';

    public const REASON_SHIFT_WINDOW_MISSING = 'PASILA_SHIFT_WINDOW_MISSING';

    public const REASON_SHIFT_WINDOW_INVALID = 'PASILA_SHIFT_WINDOW_INVALID';

    public const REASON_ROAD_NETWORK_UNAVAILABLE = 'ROUTING_ROAD_NETWORK_UNAVAILABLE';

    public const REASON_ROUTING_MATRIX_INCOMPLETE = 'ROUTING_MATRIX_INCOMPLETE';

    public const REASON_SHIFT_INSUFFICIENT = 'PASILA_SHIFT_INSUFFICIENT';

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function preview(array $input): array
    {
        $reasonCodes = [];
        $missingData = [];
        $diagnostics = [];

        $workOrder = is_array($input['apkuk_work_order'] ?? null) ? $input['apkuk_work_order'] : [];
        $report = is_array($workOrder['completion_report'] ?? null) ? $workOrder['completion_report'] : [];

        $this->checkApkukCompletion($workOrder, $report, $reasonCodes, $missingData);

        $poskoId = trim((string) ($workOrder['posko_id'] ?? ''));
        $posko = is_array($input['posko'] ?? null) ? $input['posko'] : [];
        if ($poskoId === '' || trim((string) ($posko['id'] ?? '')) === '') {
            $this->addReason($reasonCodes, self::REASON_POSKO_MISSING);
            $missingData[] = 'apkuk_work_order.posko_id/posko.id';
        } elseif ($poskoId !== trim((string) $posko['id'])) {
            $this->addReason($reasonCodes, self::REASON_POSKO_OWNERSHIP_UNVERIFIED);
            $diagnostics[] = 'WO APKUK dan snapshot Posko menunjuk identity berbeda.';
        } elseif (strtoupper((string) ($posko['ownership_status'] ?? '')) !== 'VERIFIED') {
            $this->addReason($reasonCodes, self::REASON_POSKO_OWNERSHIP_UNVERIFIED);
            $missingData[] = 'posko.ownership_status';
        }

        $origin = $this->originFromCompletionReport($report);
        $destination = is_array($input['destination'] ?? null) ? $input['destination'] : [];
        $destinationPoint = $this->destination($destination, $reasonCodes, $missingData);

        $stops = $this->eligibleStops(
            (array) ($input['candidate_stops'] ?? []),
            $poskoId,
            $diagnostics,
        );
        if ($stops === []) {
            $this->addReason($reasonCodes, self::REASON_NO_ELIGIBLE_STOPS);
        }

        $policy = is_array($input['policy'] ?? null) ? $input['policy'] : [];
        $selectionMode = strtoupper(trim((string) ($policy['selection_mode'] ?? '')));
        if (($policy['approved'] ?? false) !== true || ! in_array($selectionMode, ['ALL_ELIGIBLE', 'MAX_STOPS'], true)) {
            $this->addReason($reasonCodes, self::REASON_STOP_POLICY_MISSING);
            $missingData[] = 'policy.approved/selection_mode';
        }

        $availableMinutes = $this->availableMinutes(
            is_array($input['shift'] ?? null) ? $input['shift'] : [],
            $reasonCodes,
            $missingData,
        );

        $roadNetwork = is_array($input['road_network'] ?? null) ? $input['road_network'] : [];
        $matrix = is_array($roadNetwork['travel_minutes'] ?? null) ? $roadNetwork['travel_minutes'] : [];
        if ($matrix === []) {
            $this->addReason($reasonCodes, self::REASON_ROAD_NETWORK_UNAVAILABLE);
            $missingData[] = 'road_network.travel_minutes';
        }

        $selectedStops = $this->selectStops($stops, $selectionMode, $policy);
        $routeResult = $this->buildRoute($origin, $selectedStops, $destinationPoint, $matrix);
        foreach ($routeResult['reason_codes'] as $reasonCode) {
            $this->addReason($reasonCodes, $reasonCode);
        }

        $requiredMinutes = $routeResult['travel_minutes'] + $routeResult['service_minutes'];
        if ($availableMinutes !== null && $requiredMinutes > $availableMinutes) {
            $this->addReason($reasonCodes, self::REASON_SHIFT_INSUFFICIENT);
        }

        $blocked = $reasonCodes !== [];
        $route = [];
        if (! $blocked) {
            $route = $routeResult['route'];
        }

        return [
            'status' => $blocked ? 'BLOCKED' : 'COMPLETE',
            'mode' => 'PREVIEW_ONLY',
            'origin' => $origin,
            'destination' => $destinationPoint,
            'eligible_stops' => $selectedStops,
            'route' => $route,
            'metrics' => [
                'travel_minutes' => $routeResult['travel_minutes'],
                'service_minutes' => $routeResult['service_minutes'],
                'required_minutes' => $requiredMinutes,
                'available_minutes' => $availableMinutes,
                'slack_minutes' => $availableMinutes === null ? null : $availableMinutes - $requiredMinutes,
            ],
            'reason_codes' => $reasonCodes,
            'missing_data' => array_values(array_unique($missingData)),
            'diagnostics' => array_values(array_unique($diagnostics)),
            'explanation' => [
                'origin_rule' => 'Lokasi report APKUK yang selesai dan terverifikasi; bukan koordinat sumber yang belum diverifikasi.',
                'area_rule' => 'Candidate stop harus berada pada Posko pemilik pekerjaan serta memiliki Section dan Penyulang.',
                'ordering_rule' => 'Urutan deterministik: priority_rank, waktu tempuh road-network dari titik sebelumnya, Section, lalu identity.',
                'destination_rule' => 'Tujuan harus Kantor ULP Sribhawono dengan koordinat terverifikasi dari master data.',
                'routing_rule' => 'Waktu tempuh hanya berasal dari road-network snapshot; jarak garis lurus tidak digunakan.',
            ],
            'write_effects' => [],
        ];
    }

    /**
     * @param array<string, mixed> $workOrder
     * @param array<string, mixed> $report
     * @param array<int, string> $reasonCodes
     * @param array<int, string> $missingData
     */
    private function checkApkukCompletion(
        array $workOrder,
        array $report,
        array &$reasonCodes,
        array &$missingData,
    ): void {
        if (strtoupper((string) ($workOrder['team_type'] ?? '')) !== 'POSKO'
            || strtoupper((string) ($workOrder['work_type'] ?? '')) !== 'PEMASANGAN_APKUK') {
            $this->addReason($reasonCodes, self::REASON_APKUK_NOT_COMPLETED);
            $missingData[] = 'apkuk_work_order.team_type/work_type';
        }

        if (strtoupper((string) ($workOrder['status'] ?? '')) !== 'SELESAI') {
            $this->addReason($reasonCodes, self::REASON_APKUK_NOT_COMPLETED);
        }

        $reportType = strtoupper((string) ($report['report_type'] ?? ''));
        $verification = strtoupper((string) ($report['verification_status'] ?? ''));
        $validReport = ($reportType === 'PEMASANGAN_SELESAI' && in_array($verification, ['TIDAK_PERLU', 'DISETUJUI'], true))
            || ($reportType === 'TEMUAN_SUDAH_LENGKAP' && $verification === 'DISETUJUI');

        if (! $validReport) {
            $this->addReason($reasonCodes, self::REASON_APKUK_COMPLETION_NOT_VERIFIED);
            $missingData[] = 'apkuk_work_order.completion_report';
        }

        if (empty($workOrder['completed_at'])) {
            $this->addReason($reasonCodes, self::REASON_APKUK_COMPLETION_NOT_VERIFIED);
            $missingData[] = 'apkuk_work_order.completed_at';
        }

        $latitude = $report['latitude'] ?? null;
        $longitude = $report['longitude'] ?? null;
        if ($latitude === null || $longitude === null || $latitude === '' || $longitude === '') {
            $this->addReason($reasonCodes, self::REASON_APKUK_COMPLETION_LOCATION_MISSING);
            $missingData[] = 'completion_report.latitude/longitude';
        } elseif (! $this->validCoordinate($latitude, $longitude)) {
            $this->addReason($reasonCodes, self::REASON_APKUK_COMPLETION_LOCATION_INVALID);
        }
    }

    /**
     * @param array<string, mixed> $report
     * @return array<string, mixed>
     */
    private function originFromCompletionReport(array $report): array
    {
        return [
            'id' => 'ORIGIN_APKUK_COMPLETION',
            'source' => 'APKUK_COMPLETION_REPORT',
            'latitude' => $report['latitude'] ?? null,
            'longitude' => $report['longitude'] ?? null,
            'verified' => true,
        ];
    }

    /**
     * @param array<string, mixed> $destination
     * @param array<int, string> $reasonCodes
     * @param array<int, string> $missingData
     * @return array<string, mixed>
     */
    private function destination(array $destination, array &$reasonCodes, array &$missingData): array
    {
        $id = trim((string) ($destination['id'] ?? 'KANTOR_ULP_SRIBHAWONO'));
        $lat = $destination['latitude'] ?? null;
        $lon = $destination['longitude'] ?? null;

        if (($destination['verified'] ?? false) !== true) {
            $this->addReason($reasonCodes, self::REASON_DESTINATION_COORDINATE_MISSING);
            $missingData[] = 'destination.verified';
        }
        if ($lat === null || $lon === null || $lat === '' || $lon === '') {
            $this->addReason($reasonCodes, self::REASON_DESTINATION_COORDINATE_MISSING);
            $missingData[] = 'destination.latitude/longitude';
        } elseif (! $this->validCoordinate($lat, $lon)) {
            $this->addReason($reasonCodes, self::REASON_DESTINATION_COORDINATE_INVALID);
        }

        return [
            'id' => $id,
            'label' => $destination['label'] ?? 'Kantor ULP Sribhawono',
            'latitude' => $lat,
            'longitude' => $lon,
            'verified' => ($destination['verified'] ?? false) === true,
        ];
    }

    /**
     * @param array<int, mixed> $candidates
     * @param array<int, string> $diagnostics
     * @return array<int, array<string, mixed>>
     */
    private function eligibleStops(array $candidates, string $poskoId, array &$diagnostics): array
    {
        $stops = [];
        foreach ($candidates as $candidate) {
            if (! is_array($candidate)) {
                continue;
            }

            $id = trim((string) ($candidate['id'] ?? $candidate['code'] ?? ''));
            $candidatePosko = trim((string) ($candidate['posko_id'] ?? ''));
            if (($candidate['eligible'] ?? true) !== true) {
                continue;
            }
            if ($id === '' || $candidatePosko === '' || $candidatePosko !== $poskoId) {
                $diagnostics[] = self::REASON_STOP_OUTSIDE_POSKO_SCOPE;
                continue;
            }
            if (strtoupper((string) ($candidate['ownership_status'] ?? '')) !== 'VERIFIED') {
                $diagnostics[] = self::REASON_STOP_OUTSIDE_POSKO_SCOPE;
                continue;
            }
            if (trim((string) ($candidate['section_name'] ?? '')) === '') {
                $diagnostics[] = self::REASON_STOP_SECTION_MISSING;
                continue;
            }
            if (trim((string) ($candidate['penyulang_id'] ?? '')) === '') {
                $diagnostics[] = self::REASON_STOP_PENYULANG_MISSING;
                continue;
            }
            if (! $this->validCoordinate($candidate['latitude'] ?? null, $candidate['longitude'] ?? null)) {
                $diagnostics[] = self::REASON_STOP_LOCATION_INVALID;
                continue;
            }
            if (strtoupper((string) ($candidate['access_status'] ?? '')) !== 'VERIFIED') {
                $diagnostics[] = self::REASON_STOP_ACCESS_UNVERIFIED;
                continue;
            }
            if (strtoupper((string) ($candidate['safety_status'] ?? '')) !== 'VERIFIED') {
                $diagnostics[] = self::REASON_STOP_SAFETY_UNVERIFIED;
                continue;
            }

            $serviceMinutes = $candidate['service_minutes'] ?? null;
            if (! is_numeric($serviceMinutes) || (float) $serviceMinutes <= 0) {
                $diagnostics[] = self::REASON_STOP_DURATION_MISSING;
                continue;
            }

            $candidate['id'] = $id;
            $candidate['service_minutes'] = (float) $serviceMinutes;
            $stops[] = $candidate;
        }

        return $stops;
    }

    /**
     * @param array<int, array<string, mixed>> $stops
     * @param array<string, mixed> $policy
     * @return array<int, array<string, mixed>>
     */
    private function selectStops(array $stops, string $selectionMode, array $policy): array
    {
        usort($stops, static function (array $a, array $b): int {
            $aRank = $a['priority_rank'] ?? PHP_INT_MAX;
            $bRank = $b['priority_rank'] ?? PHP_INT_MAX;
            if ($aRank !== $bRank) {
                return $aRank <=> $bRank;
            }

            return [(string) ($a['section_name'] ?? ''), (string) $a['id']]
                <=> [(string) ($b['section_name'] ?? ''), (string) $b['id']];
        });

        if ($selectionMode !== 'MAX_STOPS') {
            return $stops;
        }

        $maxStops = (int) ($policy['max_stops'] ?? 0);

        return $maxStops > 0 ? array_slice($stops, 0, $maxStops) : [];
    }

    /**
     * @param array<string, mixed> $origin
     * @param array<int, array<string, mixed>> $stops
     * @param array<string, mixed> $destination
     * @param array<string, mixed> $matrix
     * @return array{route: array<int, array<string, mixed>>, travel_minutes: float, service_minutes: float, reason_codes: array<int, string>}
     */
    private function buildRoute(array $origin, array $stops, array $destination, array $matrix): array
    {
        $reasonCodes = [];
        $route = [];
        $travelMinutes = 0.0;
        $serviceMinutes = 0.0;
        $current = (string) $origin['id'];

        $route[] = [
            'sequence' => 1,
            'kind' => 'ORIGIN',
            'id' => $origin['id'],
            'latitude' => $origin['latitude'],
            'longitude' => $origin['longitude'],
        ];

        $remainingStops = $stops;
        while ($remainingStops !== []) {
            usort($remainingStops, function (array $a, array $b) use ($matrix, $current): int {
                $aRank = $a['priority_rank'] ?? PHP_INT_MAX;
                $bRank = $b['priority_rank'] ?? PHP_INT_MAX;
                if ($aRank !== $bRank) {
                    return $aRank <=> $bRank;
                }

                $aTravel = $this->travelMinutes($matrix, $current, (string) $a['id']) ?? PHP_INT_MAX;
                $bTravel = $this->travelMinutes($matrix, $current, (string) $b['id']) ?? PHP_INT_MAX;
                if ($aTravel !== $bTravel) {
                    return $aTravel <=> $bTravel;
                }

                return [(string) ($a['section_name'] ?? ''), (string) $a['id']]
                    <=> [(string) ($b['section_name'] ?? ''), (string) $b['id']];
            });

            $stop = array_shift($remainingStops);
            $next = (string) $stop['id'];
            $leg = $this->travelMinutes($matrix, $current, $next);
            if ($leg === null) {
                $this->addReason($reasonCodes, self::REASON_ROUTING_MATRIX_INCOMPLETE);
            } else {
                $travelMinutes += $leg;
            }

            $serviceMinutes += (float) $stop['service_minutes'];
            $route[] = [
                'sequence' => count($route) + 1,
                'kind' => 'PATROL_STOP',
                'id' => $stop['id'],
                'section_name' => $stop['section_name'],
                'penyulang_id' => $stop['penyulang_id'],
                'latitude' => $stop['latitude'],
                'longitude' => $stop['longitude'],
                'service_minutes' => $stop['service_minutes'],
            ];
            $current = $next;
        }

        $destinationId = (string) $destination['id'];
        $finalLeg = $this->travelMinutes($matrix, $current, $destinationId);
        if ($finalLeg === null) {
            $this->addReason($reasonCodes, self::REASON_ROUTING_MATRIX_INCOMPLETE);
        } else {
            $travelMinutes += $finalLeg;
        }

        $route[] = [
            'sequence' => count($route) + 1,
            'kind' => 'DESTINATION',
            'id' => $destination['id'],
            'latitude' => $destination['latitude'],
            'longitude' => $destination['longitude'],
        ];

        return [
            'route' => $route,
            'travel_minutes' => $travelMinutes,
            'service_minutes' => $serviceMinutes,
            'reason_codes' => $reasonCodes,
        ];
    }

    /**
     * @param array<string, mixed> $shift
     * @param array<int, string> $reasonCodes
     * @param array<int, string> $missingData
     */
    private function availableMinutes(array $shift, array &$reasonCodes, array &$missingData): ?float
    {
        if (isset($shift['available_minutes']) && is_numeric($shift['available_minutes'])) {
            $minutes = (float) $shift['available_minutes'];
            if ($minutes > 0) {
                return $minutes;
            }

            $this->addReason($reasonCodes, self::REASON_SHIFT_WINDOW_INVALID);

            return null;
        }

        if (empty($shift['starts_at']) || empty($shift['ends_at'])) {
            $this->addReason($reasonCodes, self::REASON_SHIFT_WINDOW_MISSING);
            $missingData[] = 'shift.starts_at/ends_at';

            return null;
        }

        try {
            $start = CarbonImmutable::parse((string) $shift['starts_at']);
            $end = CarbonImmutable::parse((string) $shift['ends_at']);
        } catch (Throwable) {
            $this->addReason($reasonCodes, self::REASON_SHIFT_WINDOW_INVALID);

            return null;
        }

        $minutes = (float) $start->diffInMinutes($end, false);
        if ($minutes <= 0) {
            $this->addReason($reasonCodes, self::REASON_SHIFT_WINDOW_INVALID);

            return null;
        }

        return $minutes;
    }

    /**
     * @param array<string, mixed> $matrix
     */
    private function travelMinutes(array $matrix, string $from, string $to): ?float
    {
        $value = $matrix[$from][$to] ?? $matrix[$from.'|'.$to] ?? null;
        if (! is_numeric($value) || (float) $value < 0) {
            return null;
        }

        return (float) $value;
    }

    private function validCoordinate(mixed $latitude, mixed $longitude): bool
    {
        return is_numeric($latitude)
            && is_numeric($longitude)
            && (float) $latitude >= -90
            && (float) $latitude <= 90
            && (float) $longitude >= -180
            && (float) $longitude <= 180;
    }

    /**
     * @param array<int, string> $reasonCodes
     */
    private function addReason(array &$reasonCodes, string $reasonCode): void
    {
        if (! in_array($reasonCode, $reasonCodes, true)) {
            $reasonCodes[] = $reasonCode;
        }
    }
}
