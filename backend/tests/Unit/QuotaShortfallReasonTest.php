<?php

namespace Tests\Unit;

use App\Services\Work\QuotaShortfallReason as R;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Kuota adalah batas maksimum: alasan kekurangan dijelaskan, tidak pernah diisi otomatis. */
class QuotaShortfallReasonTest extends TestCase
{
    /** @return array<string, array{int, int, int, int, bool, string}> */
    public static function cases(): array
    {
        // [kekurangan, sumber, sah lintas unit, rencana unit, ditahan pengaman, alasan]
        return [
            'tercapai menang atas pengaman' => [0, 5, 5, 6, true, R::MET],
            'pengaman lebih dulu' => [6, 5, 5, 0, true, R::BLOCKED],
            'tanpa sumber' => [6, 0, 0, 0, false, R::NO_SOURCE],
            'sumber ada, semua ditahan' => [6, 3, 0, 0, false, R::ALL_HELD],
            'kandidat milik unit lain' => [6, 3, 2, 0, false, R::NONE_FOR_UNIT],
            'kurang dari slot' => [4, 3, 2, 2, false, R::FEWER_THAN_SLOTS],
        ];
    }

    #[DataProvider('cases')]
    public function test_explains_shortfall(int $shortfall, int $source, int $eligible, int $planned, bool $blocked, string $expected): void
    {
        $reason = R::explain($shortfall, $source, $eligible, $planned, $blocked);

        $this->assertSame($expected, $reason['code']);
        $this->assertSame(R::LABELS[$expected], $reason['label']);
    }
}
