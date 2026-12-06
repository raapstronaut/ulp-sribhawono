<?php

namespace Tests\Unit;

use App\Services\Pasila\PasilaPlanningPreview;
use PHPUnit\Framework\TestCase;

class PasilaPlanningPreviewTest extends TestCase
{
    private PasilaPlanningPreview $preview;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preview = new PasilaPlanningPreview;
    }

    public function test_verified_apkuk_completion_builds_a_read_only_route_to_ulp(): void
    {
        $result = $this->preview->preview($this->validInput());

        $this->assertSame('COMPLETE', $result['status']);
        $this->assertSame('ORIGIN_APKUK_COMPLETION', $result['origin']['id']);
        $this->assertSame('KANTOR_ULP_SRIBHAWONO', $result['destination']['id']);
        $this->assertCount(4, $result['route']);
        $this->assertSame(70.0, $result['metrics']['required_minutes']);
        $this->assertSame([], $result['write_effects']);
    }

    public function test_running_apkuk_is_blocked_even_with_a_route_snapshot(): void
    {
        $input = $this->validInput();
        $input['apkuk_work_order']['status'] = 'DIKERJAKAN';

        $result = $this->preview->preview($input);

        $this->assertSame('BLOCKED', $result['status']);
        $this->assertContains(PasilaPlanningPreview::REASON_APKUK_NOT_COMPLETED, $result['reason_codes']);
        $this->assertSame([], $result['route']);
    }

    public function test_forwarded_apkuk_is_not_treated_as_physical_completion(): void
    {
        $input = $this->validInput();
        $input['apkuk_work_order']['status'] = 'SELESAI_DITERUSKAN';

        $result = $this->preview->preview($input);

        $this->assertSame('BLOCKED', $result['status']);
        $this->assertContains(PasilaPlanningPreview::REASON_APKUK_NOT_COMPLETED, $result['reason_codes']);
    }

    public function test_missing_or_invalid_completion_location_is_blocked(): void
    {
        $input = $this->validInput();
        $input['apkuk_work_order']['completion_report']['latitude'] = null;

        $result = $this->preview->preview($input);

        $this->assertSame('BLOCKED', $result['status']);
        $this->assertContains(PasilaPlanningPreview::REASON_APKUK_COMPLETION_LOCATION_MISSING, $result['reason_codes']);
    }

    public function test_invalid_completion_location_is_blocked(): void
    {
        $input = $this->validInput();
        $input['apkuk_work_order']['completion_report']['latitude'] = 95;

        $result = $this->preview->preview($input);

        $this->assertSame('BLOCKED', $result['status']);
        $this->assertContains(PasilaPlanningPreview::REASON_APKUK_COMPLETION_LOCATION_INVALID, $result['reason_codes']);
    }

    public function test_unverified_ulp_destination_is_blocked_without_inventing_coordinates(): void
    {
        $input = $this->validInput();
        $input['destination']['verified'] = false;
        $input['destination']['latitude'] = null;
        $input['destination']['longitude'] = null;

        $result = $this->preview->preview($input);

        $this->assertSame('BLOCKED', $result['status']);
        $this->assertContains(PasilaPlanningPreview::REASON_DESTINATION_COORDINATE_MISSING, $result['reason_codes']);
        $this->assertNull($result['destination']['latitude']);
        $this->assertSame([], $result['route']);
    }

    public function test_stops_outside_posko_scope_are_not_routed(): void
    {
        $input = $this->validInput();
        $input['candidate_stops'][0]['posko_id'] = 'posko-other';
        $input['candidate_stops'][1]['posko_id'] = 'posko-other';

        $result = $this->preview->preview($input);

        $this->assertSame('BLOCKED', $result['status']);
        $this->assertContains(PasilaPlanningPreview::REASON_NO_ELIGIBLE_STOPS, $result['reason_codes']);
        $this->assertContains(PasilaPlanningPreview::REASON_STOP_OUTSIDE_POSKO_SCOPE, $result['diagnostics']);
    }

    public function test_missing_road_network_is_blocked(): void
    {
        $input = $this->validInput();
        $input['road_network'] = [];

        $result = $this->preview->preview($input);

        $this->assertSame('BLOCKED', $result['status']);
        $this->assertContains(PasilaPlanningPreview::REASON_ROAD_NETWORK_UNAVAILABLE, $result['reason_codes']);
        $this->assertSame([], $result['route']);
    }

    public function test_incomplete_road_matrix_is_blocked(): void
    {
        $input = $this->validInput();
        $input['road_network']['travel_minutes']['stop-1'] = [];

        $result = $this->preview->preview($input);

        $this->assertSame('BLOCKED', $result['status']);
        $this->assertContains(PasilaPlanningPreview::REASON_ROUTING_MATRIX_INCOMPLETE, $result['reason_codes']);
        $this->assertSame([], $result['route']);
    }

    public function test_insufficient_shift_does_not_return_a_feasible_route(): void
    {
        $input = $this->validInput();
        $input['shift'] = ['available_minutes' => 30];

        $result = $this->preview->preview($input);

        $this->assertSame('BLOCKED', $result['status']);
        $this->assertContains(PasilaPlanningPreview::REASON_SHIFT_INSUFFICIENT, $result['reason_codes']);
        $this->assertSame([], $result['route']);
        $this->assertSame(70.0, $result['metrics']['required_minutes']);
    }

    public function test_missing_stop_selection_policy_is_blocked(): void
    {
        $input = $this->validInput();
        $input['policy']['approved'] = false;

        $result = $this->preview->preview($input);

        $this->assertSame('BLOCKED', $result['status']);
        $this->assertContains(PasilaPlanningPreview::REASON_STOP_POLICY_MISSING, $result['reason_codes']);
    }

    /**
     * @return array<string, mixed>
     */
    private function validInput(): array
    {
        return [
            'apkuk_work_order' => [
                'id' => 'wo-apkuk-1',
                'code' => 'APKUK-001',
                'team_type' => 'POSKO',
                'work_type' => 'PEMASANGAN_APKUK',
                'status' => 'SELESAI',
                'posko_id' => 'posko-1',
                'completed_at' => '2026-12-06 10:00:00',
                'completion_report' => [
                    'report_type' => 'PEMASANGAN_SELESAI',
                    'verification_status' => 'TIDAK_PERLU',
                    'latitude' => -5.123,
                    'longitude' => 105.456,
                ],
            ],
            'posko' => [
                'id' => 'posko-1',
                'ownership_status' => 'VERIFIED',
            ],
            'candidate_stops' => [
                [
                    'id' => 'stop-1',
                    'posko_id' => 'posko-1',
                    'section_name' => 'SECTION-A',
                    'penyulang_id' => 'penyulang-1',
                    'latitude' => -5.124,
                    'longitude' => 105.457,
                    'eligible' => true,
                    'ownership_status' => 'VERIFIED',
                    'access_status' => 'VERIFIED',
                    'safety_status' => 'VERIFIED',
                    'service_minutes' => 20,
                    'priority_rank' => 1,
                ],
                [
                    'id' => 'stop-2',
                    'posko_id' => 'posko-1',
                    'section_name' => 'SECTION-B',
                    'penyulang_id' => 'penyulang-1',
                    'latitude' => -5.125,
                    'longitude' => 105.458,
                    'eligible' => true,
                    'ownership_status' => 'VERIFIED',
                    'access_status' => 'VERIFIED',
                    'safety_status' => 'VERIFIED',
                    'service_minutes' => 15,
                    'priority_rank' => 2,
                ],
            ],
            'destination' => [
                'id' => 'KANTOR_ULP_SRIBHAWONO',
                'label' => 'Kantor ULP Sribhawono',
                'latitude' => -5.200,
                'longitude' => 105.500,
                'verified' => true,
            ],
            'shift' => [
                'starts_at' => '2026-12-06 08:00:00',
                'ends_at' => '2026-12-06 16:00:00',
            ],
            'policy' => [
                'approved' => true,
                'selection_mode' => 'ALL_ELIGIBLE',
            ],
            'road_network' => [
                'version' => 'road-snapshot-test',
                'travel_minutes' => [
                    'ORIGIN_APKUK_COMPLETION' => [
                        'stop-1' => 12,
                        'stop-2' => 20,
                    ],
                    'stop-1' => [
                        'stop-2' => 8,
                        'KANTOR_ULP_SRIBHAWONO' => 18,
                    ],
                    'stop-2' => [
                        'KANTOR_ULP_SRIBHAWONO' => 15,
                    ],
                ],
            ],
        ];
    }
}
