<?php

namespace Tests\Unit;

use App\Services\Personnel\SpsPersonnelRowParser;
use App\Services\Personnel\SpsPersonnelSourceContract as Contract;
use Tests\TestCase;

final class SpsPersonnelParserContractTest extends TestCase
{
    private function contract(array $columns = ['identity' => 'ID PETUGAS', 'name' => 'NAMA', 'team' => 'TIM']): Contract
    {
        return new Contract($columns, ['Aktif'], ['Nonaktif'], 'TEST-ONLY');
    }

    public function test_default_config_is_unverified_and_blocked(): void
    {
        $c = Contract::fromConfig();
        $this->assertSame(Contract::ORIGIN_CONFIG_UNVERIFIED, $c->origin());
        $this->assertCount(2, $c->problems());
        $this->assertSame([], $c->columns());
        $this->assertFalse($c->hasStatusVocabulary());
    }

    public function test_contract_validation_and_origin(): void
    {
        $this->assertNotEmpty((new Contract(['identity' => 'A', 'name' => 'a']))->problems()); // same header twice
        $this->assertNotEmpty((new Contract(['identity' => 'A', 'name' => 'B'], ['X'], ['x ']))->problems()); // overlapping status
        $this->assertSame(Contract::ORIGIN_CONFIG_UNVERIFIED, (new Contract(['identity' => 'A', 'name' => 'B']))->origin());
        $this->assertSame(Contract::ORIGIN_CONFIG_VERIFIED, $this->contract()->origin());
        $this->assertSame(Contract::ORIGIN_OPERATOR_DECLARED, (new Contract(['identity' => 'A', 'name' => 'B'], [], [], 'X', true))->origin());
        $this->assertTrue($this->contract()->statusOf(' aktif '));
        $this->assertFalse($this->contract()->statusOf('NONAKTIF'));
        $this->assertNull($this->contract()->statusOf('cuti'));
    }

    public function test_parser_keeps_raw_identity_with_leading_zero_and_skips_blank_lines(): void
    {
        $r = (new SpsPersonnelRowParser)->parse([
            [' id  petugas ', 'Nama', 'TIM', 'EXTRA'],
            ['00123', 'Budi', 'ROW-1', 'x'],
            [null, '', null],
            ['', '  ', ''],
            ['0456', 'Sari', '', ''],
        ], $this->contract());

        $this->assertTrue($r['valid']);
        $this->assertSame(2, $r['data_rows']);
        $this->assertSame('00123', $r['records'][0]['identity']);
        $this->assertSame(2, $r['records'][0]['source_row_number']);
        $this->assertSame(5, $r['records'][1]['source_row_number']);
        $this->assertNull($r['records'][0]['status']); // unmapped field stays null, never guessed
    }

    public function test_snapshot_is_rejected_whole_on_header_or_count_errors(): void
    {
        $p = new SpsPersonnelRowParser;
        $missing = $p->parse([['ID PETUGAS', 'NAMA'], ['1', 'A']], $this->contract());
        $this->assertFalse($missing['valid']);
        $this->assertSame([], $missing['records']);

        $duplicate = $p->parse([['ID PETUGAS', 'NAMA', 'TIM', 'nama'], ['1', 'A', 'T', 'B']], $this->contract());
        $this->assertFalse($duplicate['valid']);

        $count = $p->parse([['ID PETUGAS', 'NAMA', 'TIM'], ['1', 'A', 'T'], ['2', 'B', 'T']], $this->contract(), 3);
        $this->assertFalse($count['valid']);
        $this->assertSame([], $count['records']);
        $this->assertSame(2, $count['data_rows']);

        $this->assertFalse($p->parse([['ID PETUGAS', 'NAMA', 'TIM']], $this->contract())['valid']);
        $this->assertFalse($p->parse([], $this->contract())['valid']);
        $this->assertTrue($p->parse([['ID PETUGAS', 'NAMA', 'TIM'], ['1', 'A', 'T']], $this->contract(), 1)['valid']);
    }
}
