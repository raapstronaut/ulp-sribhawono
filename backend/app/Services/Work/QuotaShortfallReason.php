<?php

namespace App\Services\Work;

/**
 * Alasan sebuah unit (POSKO per shift atau tim ROW per hari) belum mencapai batas kuota SYSTEM pada
 * pratinjau baca-saja. Kuota adalah batas maksimum, bukan kewajiban: kekurangan tidak pernah
 * diisi dengan WO fiktif, sumber lain, atau WO manual. Murni; tidak membaca atau menulis database.
 */
final class QuotaShortfallReason
{
    public const MET = 'KUOTA_TERPENUHI';

    public const BLOCKED = 'DITAHAN_PENGAMAN';

    public const NO_SOURCE = 'TIDAK_ADA_SUMBER';

    public const ALL_HELD = 'SEMUA_KANDIDAT_DITAHAN';

    public const NONE_FOR_UNIT = 'TIDAK_ADA_KANDIDAT_UNTUK_UNIT';

    public const FEWER_THAN_SLOTS = 'KANDIDAT_KURANG_DARI_SLOT';

    public const LABELS = [
        self::MET => 'Batas kuota tercapai.',
        self::BLOCKED => 'Ditahan pengaman (catatan generator lama/konflik); tidak ada rencana baru.',
        self::NO_SOURCE => 'Tidak ada sumber kandidat dari jalur ini.',
        self::ALL_HELD => 'Sumber ada, tetapi seluruh kandidat ditahan; lihat alasan tertahan.',
        self::NONE_FOR_UNIT => 'Ada kandidat sah, tetapi tidak ada yang milik/ditugaskan ke unit ini.',
        self::FEWER_THAN_SLOTS => 'Kandidat sah untuk unit ini lebih sedikit dari sisa slot.',
    ];

    /**
     * @param  int  $shortfall  sisa slot setelah rencana (0 = batas tercapai)
     * @param  int  $sourceTotal  seluruh sumber jalur ini (sebelum validasi)
     * @param  int  $eligibleTotal  kandidat sah lintas unit (setelah validasi dan pengaman)
     * @param  int  $plannedForUnit  kandidat yang direncanakan untuk unit ini
     * @return array{code: string, label: string}
     */
    public static function explain(int $shortfall, int $sourceTotal, int $eligibleTotal, int $plannedForUnit, bool $blocked = false): array
    {
        $code = match (true) {
            $shortfall <= 0 => self::MET,
            $blocked => self::BLOCKED,
            $sourceTotal === 0 => self::NO_SOURCE,
            $eligibleTotal === 0 => self::ALL_HELD,
            $plannedForUnit === 0 => self::NONE_FOR_UNIT,
            default => self::FEWER_THAN_SLOTS,
        };

        return ['code' => $code, 'label' => self::LABELS[$code]];
    }
}
