<?php

namespace Tests\Unit;

use App\Models\Penyulang;
use App\Services\Vegetation\RowVegetationCandidateAdapter as Adapter;
use App\Services\Vegetation\SpsVegetationSemantics;
use Tests\TestCase;

final class RowVegetationCandidateAdapterTest extends TestCase
{
    private const INDEX = [
        'REOG' => [['id' => 'p1', 'kode' => 'REOG', 'active' => true]],
        'LAMA' => [['id' => 'p2', 'kode' => 'LAMA', 'active' => false]],
        'KEMBAR' => [['id' => 'p3', 'kode' => 'KEMBAR-A', 'active' => true], ['id' => 'p4', 'kode' => 'KEMBAR-B', 'active' => true]],
    ];

    private function row(array $overrides = []): array
    {
        return array_replace([
            'id' => 10, 'id_pohon_raw' => ' 007001 ', 'nama_pohon_raw' => 'Pohon A', 'penyulang_raw' => 'reog.',
            'id_tiang_raw' => 'T-1', 'nama_tiang_raw' => 'F.REOG.1', 'jenis_pohon_raw' => 'Akasia',
            'pertumbuhan_pohon_raw' => '3', 'jarak_aman_raw' => '100', 'jarak_bahaya_raw' => '1',
            'kondisi_raw' => 'BAHAYA', 'section_raw' => 'SEC 1', 'latitude_raw' => '-5,2222', 'longitude_raw' => '105,7777',
            'jarak_pohon_raw' => '0,47', 'jarak_pohon_saat_ini_raw' => '0,5', 'tanggal_periksa_raw' => '2026-6-19',
            'tanggal_perkiraan_bahaya_raw' => '2026-7-1', 'source_row_number' => 5, 'imported_at' => '2026-12-01 00:00:00',
        ], $overrides);
    }

    private function adapter(?string $column = null, ?string $evidence = null): Adapter
    {
        return new Adapter(new SpsVegetationSemantics($column, $evidence));
    }

    public function test_id_pohon_is_canonical_string_with_leading_zero_and_provenance(): void
    {
        $c = $this->adapter()->adapt([$this->row()], self::INDEX);
        $this->assertSame('007001', $c['id_pohon']);
        $this->assertSame('POHON:007001', $c['target']['target_key']);
        $this->assertSame('p1', $c['penyulang']['penyulang_id']);
        $this->assertSame([10], $c['provenance']['source_row_ids']);
        $this->assertSame([5], $c['provenance']['source_row_numbers']);
        $this->assertSame('ID_POHON', $c['provenance']['identity']);
        $this->assertSame('2026-06-19', $c['inspected_on']);
        $this->assertSame('-5.2222000', $c['target']['latitude']);
    }

    public function test_empty_and_overlong_ids_are_rejected_not_guessed(): void
    {
        $a = $this->adapter();
        $this->assertSame(Adapter::REJECT_ID_MISSING, $a->rejection($this->row(['id_pohon_raw' => '  ']))['reason']);
        $this->assertSame(Adapter::REJECT_ID_MISSING, $a->rejection($this->row(['id_pohon_raw' => null]))['reason']);
        $this->assertSame(Adapter::REJECT_ID_TOO_LONG, $a->rejection($this->row(['id_pohon_raw' => str_repeat('9', 65)]))['reason']);
        $this->assertNull($a->rejection($this->row()));
    }

    public function test_spreadsheet_coerced_id_needs_review(): void
    {
        foreach (['7001.0', '1.18E+05'] as $id) {
            $this->assertContains(Adapter::ISSUE_ID_FORMAT_SUSPECT, $this->adapter()->adapt([$this->row(['id_pohon_raw' => $id])], self::INDEX)['issues']);
        }
    }

    public function test_duplicate_identity_conflict_measurement_conflict_and_consistent_duplicate(): void
    {
        $a = $this->adapter();
        $conflict = $a->adapt([$this->row(), $this->row(['id' => 11, 'id_tiang_raw' => 'T-2'])], self::INDEX);
        $this->assertContains(Adapter::ISSUE_IDENTITY_CONFLICT, $conflict['issues']);

        $measurement = $a->adapt([$this->row(), $this->row(['id' => 11, 'jarak_pohon_saat_ini_raw' => '2'])], self::INDEX);
        $this->assertContains(Adapter::ISSUE_MEASUREMENT_CONFLICT, $measurement['issues']);

        $same = $a->adapt([$this->row(['id' => 12, 'source_row_number' => 9]), $this->row()], self::INDEX);
        $this->assertSame([Adapter::INFO_DUPLICATE_CONSISTENT], $same['informational']);
        $this->assertNotContains(Adapter::ISSUE_IDENTITY_CONFLICT, $same['issues']);
        $this->assertSame([5, 9], $same['provenance']['source_row_numbers']);
        $this->assertSame(5, $same['provenance']['representative_row_number']);
    }

    public function test_feeder_ambiguous_unresolved_and_inactive(): void
    {
        $a = $this->adapter();
        $this->assertContains(Adapter::ISSUE_PENYULANG_AMBIGUOUS, $a->adapt([$this->row(['penyulang_raw' => 'kembar'])], self::INDEX)['issues']);
        $this->assertContains(Adapter::ISSUE_PENYULANG_UNRESOLVED, $a->adapt([$this->row(['penyulang_raw' => 'ENTAH'])], self::INDEX)['issues']);
        $this->assertContains(Adapter::ISSUE_PENYULANG_INACTIVE, $a->adapt([$this->row(['penyulang_raw' => 'LAMA'])], self::INDEX)['issues']);
        $ambiguous = $a->adapt([$this->row(['penyulang_raw' => 'kembar'])], self::INDEX);
        $this->assertNull($ambiguous['penyulang']['penyulang_id']);
    }

    public function test_feeder_index_uses_master_spellings_and_aliases(): void
    {
        $master = new Penyulang(['kode_penyulang' => 'TANGGAMUS 2', 'nama_penyulang' => 'TANGGAMUS 2']);
        $master->forceFill(['id' => 'm1', 'is_active' => true]);
        $index = Adapter::penyulangIndex([$master]);
        $this->assertSame('m1', $index['TANGGAMUS'][0]['id']);
        $this->assertCount(1, $index['TANGGAMUS 2']);
    }

    public function test_invalid_coordinates_and_incomplete_inspection_data(): void
    {
        $c = $this->adapter()->adapt([$this->row(['latitude_raw' => '0', 'longitude_raw' => '0', 'jenis_pohon_raw' => ' ',
            'kondisi_raw' => '', 'tanggal_periksa_raw' => '19/06/2026'])], self::INDEX);
        foreach ([Adapter::ISSUE_COORDINATE_INVALID, Adapter::ISSUE_SPECIES_MISSING, Adapter::ISSUE_KONDISI_MISSING,
            Adapter::ISSUE_INSPECTION_DATE_INVALID] as $issue) {
            $this->assertContains($issue, $c['issues']);
        }
        $this->assertNull(Adapter::date('2026-2-30'));
        $this->assertNull($this->adapter()->adapt([$this->row(['latitude_raw' => '-91'])], self::INDEX)['target']['latitude']);
    }

    public function test_distance_column_is_not_assumed_to_be_cable_distance(): void
    {
        $c = $this->adapter()->adapt([$this->row()], self::INDEX);
        $this->assertNull($c['cable_distance_m']);
        $this->assertContains(Adapter::ISSUE_CABLE_SEMANTICS_UNVERIFIED, $c['issues']);
        $this->assertSame('0,5', $c['raw_unverified']['jarak_pohon_saat_ini']);
        $this->assertSame('3', $c['raw_unverified']['pertumbuhan_pohon']);

        // Without written evidence the configured column is ignored.
        $this->assertNull($this->adapter('jarak_pohon_saat_ini_raw')->adapt([$this->row()], self::INDEX)['cable_distance_m']);

        $verified = $this->adapter('jarak_pohon_saat_ini_raw', 'DT-8 keputusan pemilik SPS')->adapt([$this->row()], self::INDEX);
        $this->assertSame(0.5, $verified['cable_distance_m']);
        $this->assertNotContains(Adapter::ISSUE_CABLE_SEMANTICS_UNVERIFIED, $verified['issues']);

        $invalid = $this->adapter('jarak_pohon_saat_ini_raw', 'DT-8')->adapt([$this->row(['jarak_pohon_saat_ini_raw' => '-1'])], self::INDEX);
        $this->assertContains(Adapter::ISSUE_CABLE_VALUE_INVALID, $invalid['issues']);
    }

    public function test_distance_parser_rejects_non_finite_overflow_and_invalid_input(): void
    {
        foreach (['INF', '-INF', 'NAN', '1e3', '-1', '+1', '1.000,5', '1,2,3', ' ', 'abc', str_repeat('9', 400), true, [], null, INF, NAN] as $raw) {
            $this->assertNull(Adapter::metres($raw), var_export($raw, true));
        }
        $this->assertSame(0.47, Adapter::metres('0,47'));
        $this->assertSame(2.0, Adapter::metres(2));
        $this->assertSame(0.0, Adapter::metres('0'));
    }

    public function test_future_inspection_date_is_flagged_without_inventing_a_maximum_age(): void
    {
        $a = $this->adapter();
        $future = $a->adapt([$this->row(['tanggal_periksa_raw' => '2026-12-11'])], self::INDEX, '2026-12-10');
        $this->assertContains(Adapter::ISSUE_INSPECTION_DATE_FUTURE, $future['issues']);
        $today = $a->adapt([$this->row(['tanggal_periksa_raw' => '2026-12-10'])], self::INDEX, '2026-12-10');
        $this->assertNotContains(Adapter::ISSUE_INSPECTION_DATE_FUTURE, $today['issues']);
        $ancient = $a->adapt([$this->row(['tanggal_periksa_raw' => '1990-1-1'])], self::INDEX, '2026-12-10');
        $this->assertNotContains(Adapter::ISSUE_INSPECTION_DATE_FUTURE, $ancient['issues']);
        $this->assertNotContains(Adapter::ISSUE_INSPECTION_DATE_INVALID, $ancient['issues']);
    }
}
