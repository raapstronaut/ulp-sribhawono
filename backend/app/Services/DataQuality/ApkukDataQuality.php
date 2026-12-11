<?php

namespace App\Services\DataQuality;

use App\Services\Apkuk\ApkukSectionService;
use App\Services\Apkuk\SectionAliasRegistry;
use App\Services\Apkuk\SectionPoskoMap;
use App\Services\ApkukCandidate;
use App\Services\ApkukCandidateService;
use App\Support\PenyulangName;
use Illuminate\Support\Collection;

/**
 * Klasifikasi kualitas data setiap laporan APKUK aktif untuk Admin. Tidak menambah aturan
 * kelayakan: kelas diturunkan dari isu ApkukCandidateService (validitas data) dan alasan
 * SectionPoskoMap (kepemilikan wilayah), sehingga angka ELIGIBLE sama dengan generator.
 *
 * Satu laporan satu kelas utama, menurut urutan:
 * TERIKAT_WO → TERTAHAN_KONFLIK (sumber) → BUKAN_LAPORAN_TERBARU → ANOMALI_KEBUTUHAN →
 * TIDAK_ELIGIBLE → (laporan sah) ELIGIBLE / TERTAHAN_MAPPING / TERTAHAN_KONFLIK (mapping).
 *
 * Anomali kebutuhan adalah data yang perlu klarifikasi ke pemilik data SPS, bukan kesalahan
 * yang sudah pasti. Status mapping "ALIAS_USULAN" berarti kandidat akan terpetakan BILA alias
 * USULAN disahkan; alias itu tidak aktif dan tidak dipakai generator.
 */
final class ApkukDataQuality
{
    public const ELIGIBLE = 'ELIGIBLE';

    public const HELD_MAPPING = 'TERTAHAN_MAPPING';

    public const HELD_CONFLICT = 'TERTAHAN_KONFLIK';

    public const NEED_ANOMALY = 'ANOMALI_KEBUTUHAN';

    public const BOUND_WO = 'TERIKAT_WO';

    public const SUPERSEDED = 'BUKAN_LAPORAN_TERBARU';

    public const NOT_ELIGIBLE = 'TIDAK_ELIGIBLE';

    public const CLASSES = [
        self::ELIGIBLE => 'Eligible dan terpetakan ke POSKO',
        self::HELD_MAPPING => 'Eligible, tertahan mapping Section–POSKO',
        self::HELD_CONFLICT => 'Tertahan konflik (sumber atau mapping)',
        self::NEED_ANOMALY => 'Anomali kebutuhan (perlu klarifikasi)',
        self::BOUND_WO => 'Sudah terikat WO aktif',
        self::SUPERSEDED => 'Bukan laporan terbaru untuk tiangnya',
        self::NOT_ELIGIBLE => 'Tidak eligible (data lain)',
    ];

    /** Anomali kebutuhan: kombinasi status dan kurang BH yang tidak konsisten atau tidak lengkap. */
    public const ANOMALY_LABELS = [
        'BELUM_EKSEKUSI_KEBUTUHAN_NOL' => 'Status BELUM EKSEKUSI/KURANG tetapi kurang BH = 0',
        ApkukCandidateService::ISSUE_STATUS_BERTENTANGAN => 'Status SELESAI tetapi kurang BH > 0',
        ApkukCandidateService::ISSUE_KURANG_KOSONG => 'Kurang BH kosong',
        ApkukCandidateService::ISSUE_KURANG_NEGATIF => 'Kurang BH negatif',
        ApkukCandidateService::ISSUE_STATUS_TIDAK_DIKENAL => 'Status kosong/tidak dikenal dengan kurang BH > 0',
    ];

    /** Alasan SectionPoskoMap yang berarti bukti kepemilikan bertentangan/ambigu, bukan sekadar belum ada. */
    public const MAPPING_CONFLICT_REASONS = [
        SectionPoskoMap::REASON_SECTION_PENYULANG_LAIN,
        SectionPoskoMap::REASON_SECTION_MULTI_PENYULANG,
        SectionPoskoMap::REASON_POSKO_AMBIGU,
    ];

    public const MAPPING_VERIFIED = 'TERVERIFIKASI_SECTION_PIC';

    public const MAPPING_ALIAS_ACTIVE = 'ALIAS_AKTIF';

    public const MAPPING_ALIAS_PROPOSED = 'ALIAS_USULAN';

    public const MAPPING_UNPROVEN = 'TIDAK_TERBUKTI';

    /**
     * @param  Collection<int, ApkukCandidate>  $candidates  hasil ApkukCandidateService::evaluate()
     * @param  SectionPoskoMap  $map  pemetaan aktif (alias VERIFIED saja)
     * @param  SectionPoskoMap|null  $simulated  pemetaan dengan alias USULAN disimulasikan (baca saja)
     * @return array<int, array<string, mixed>> satu baris per laporan, urut id
     */
    public function classify(Collection $candidates, SectionPoskoMap $map, ?SectionPoskoMap $simulated = null): array
    {
        $rows = [];
        foreach ($candidates as $candidate) {
            $rows[] = $this->row($candidate, $map, $simulated);
        }

        return $rows;
    }

    /** Pemetaan dengan alias USULAN disimulasikan; registry aplikasi dikembalikan sesudahnya. */
    public static function simulatedMap(): SectionPoskoMap
    {
        app()->instance(SectionAliasRegistry::class, SectionAliasRegistry::simulating());
        try {
            return SectionPoskoMap::load();
        } finally {
            app()->forgetInstance(SectionAliasRegistry::class);
        }
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<string, mixed>
     */
    public static function summarize(array $rows): array
    {
        $byClass = array_fill_keys(array_keys(self::CLASSES), 0);
        $anomalies = [];
        $anomaliesAll = [];
        $heldReasons = [];
        $eligibleByPosko = [];
        foreach ($rows as $row) {
            $byClass[$row['class']]++;
            if ($row['anomaly'] !== null) {
                $anomaliesAll[$row['anomaly']] = ($anomaliesAll[$row['anomaly']] ?? 0) + 1;
                if ($row['class'] === self::NEED_ANOMALY) {
                    $anomalies[$row['anomaly']] = ($anomalies[$row['anomaly']] ?? 0) + 1;
                }
            }
            if (in_array($row['class'], [self::HELD_MAPPING, self::HELD_CONFLICT], true)) {
                $heldReasons[$row['reason']] = ($heldReasons[$row['reason']] ?? 0) + 1;
            }
            if ($row['class'] === self::ELIGIBLE) {
                $eligibleByPosko[$row['posko']] = ($eligibleByPosko[$row['posko']] ?? 0) + 1;
            }
        }
        arsort($anomalies);
        arsort($anomaliesAll);
        arsort($heldReasons);
        ksort($eligibleByPosko);

        return [
            'reports_active' => count($rows),
            'by_class' => $byClass,
            // Sama dengan breakdown generator: laporan sah, terpetakan maupun tertahan.
            'eligible_total' => count(array_filter($rows, fn (array $r) => $r['valid'])),
            'eligible_by_posko' => $eligibleByPosko,
            'anomalies_on_latest' => $anomalies,
            'anomalies_including_superseded' => $anomaliesAll,
            'held_by_reason' => $heldReasons,
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array{class?: string, penyulang?: string, posko?: string, issue?: string, q?: string}  $filters
     * @return array<int, array<string, mixed>>
     */
    public static function filter(array $rows, array $filters): array
    {
        $q = mb_strtoupper(trim((string) ($filters['q'] ?? '')));

        $class = (string) ($filters['class'] ?? '');
        $penyulang = (string) ($filters['penyulang'] ?? '');
        $posko = (string) ($filters['posko'] ?? '');
        $issue = (string) ($filters['issue'] ?? '');

        return array_values(array_filter($rows, fn (array $r): bool => ($class === '' || $r['class'] === $class)
            && ($penyulang === '' || $r['penyulang_canonical'] === $penyulang)
            && ($posko === '' || $r['posko'] === $posko || $r['posko_if_alias_approved'] === $posko)
            && ($issue === '' || $r['reason'] === $issue || $r['anomaly'] === $issue || in_array($issue, $r['issues'], true))
            && ($q === '' || str_contains(mb_strtoupper((string) $r['no_tiang']), $q) || str_contains(mb_strtoupper((string) $r['source_id']), $q))));
    }

    /** @return array<string, mixed> */
    private function row(ApkukCandidate $candidate, SectionPoskoMap $map, ?SectionPoskoMap $simulated): array
    {
        $apkuk = $candidate->apkuk;
        $issues = $candidate->issues;
        $resolved = $map->resolveCandidate($candidate);
        $simResolved = $simulated?->resolveCandidate($candidate);
        $anomaly = self::anomaly($candidate);
        $has = fn (string $issue) => in_array($issue, $issues, true);

        [$class, $reason] = match (true) {
            $has(ApkukCandidateService::ISSUE_WO_AKTIF) => [self::BOUND_WO, ApkukCandidateService::ISSUE_WO_AKTIF],
            $has(ApkukCandidateService::ISSUE_MENUNGGU_REKONSILIASI) => [self::HELD_CONFLICT, ApkukCandidateService::ISSUE_MENUNGGU_REKONSILIASI],
            $has(ApkukCandidateService::ISSUE_LAPORAN_GANDA_AMBIGU) => [self::HELD_CONFLICT, ApkukCandidateService::ISSUE_LAPORAN_GANDA_AMBIGU],
            $has(ApkukCandidateService::ISSUE_ADA_LAPORAN_LEBIH_BARU) => [self::SUPERSEDED, ApkukCandidateService::ISSUE_ADA_LAPORAN_LEBIH_BARU],
            $anomaly !== null => [self::NEED_ANOMALY, $anomaly],
            ! $candidate->isEligible() => [self::NOT_ELIGIBLE, $issues[0] ?? null],
            $resolved['posko'] !== null => [self::ELIGIBLE, null],
            in_array($resolved['reason'], self::MAPPING_CONFLICT_REASONS, true) => [self::HELD_CONFLICT, $resolved['reason']],
            default => [self::HELD_MAPPING, $resolved['reason']],
        };

        $mapping = match (true) {
            $resolved['posko'] !== null && ($resolved['alias'] ?? null) !== null => self::MAPPING_ALIAS_ACTIVE,
            $resolved['posko'] !== null => self::MAPPING_VERIFIED,
            ($simResolved['posko'] ?? null) !== null => self::MAPPING_ALIAS_PROPOSED,
            default => self::MAPPING_UNPROVEN,
        };

        return [
            'apkuk_id' => $apkuk->id,
            'source_id' => $apkuk->source_id,
            'no_tiang' => $apkuk->no_tiang,
            'target_key' => $candidate->targetKey,
            'tanggal' => $apkuk->tanggal?->toDateString(),
            'penyulang_raw' => $apkuk->penyulang,
            'penyulang_master' => $candidate->penyulang?->nama_penyulang,
            'penyulang_canonical' => PenyulangName::canonical($candidate->penyulang?->kode_penyulang ?? $apkuk->penyulang),
            'section_key' => ApkukSectionService::normalize($candidate->sectionName ?? $apkuk->section),
            'section_sumber' => $apkuk->section,
            'section_efektif' => $candidate->sectionName,
            'section_origin' => $candidate->sectionOrigin,
            'section_canonical' => $resolved['posko'] !== null ? $resolved['section'] : ($simResolved['posko'] ?? null ? $simResolved['section'] : null),
            'posko' => $resolved['posko']?->nama_posko,
            'posko_if_alias_approved' => $resolved['posko'] === null ? ($simResolved['posko'] ?? null)?->nama_posko : null,
            'mapping_status' => $mapping,
            'mapping_reason' => $resolved['reason'],
            'status' => $apkuk->status,
            'terpasang_bh' => $apkuk->terpasang_bh,
            'kurang_bh' => $apkuk->kurang_bh,
            'active_work_order' => $candidate->activeWorkOrderCode,
            'class' => $class,
            'reason' => $reason,
            'anomaly' => $anomaly,
            'issues' => $issues,
            'warnings' => $candidate->warnings,
            'valid' => $candidate->isEligible(),
            'sumber_input' => $apkuk->sumber_input,
            'source_row_number' => $apkuk->source_row_number,
        ];
    }

    private static function anomaly(ApkukCandidate $candidate): ?string
    {
        foreach ([ApkukCandidateService::ISSUE_KURANG_KOSONG, ApkukCandidateService::ISSUE_KURANG_NEGATIF,
            ApkukCandidateService::ISSUE_STATUS_BERTENTANGAN, ApkukCandidateService::ISSUE_STATUS_TIDAK_DIKENAL] as $issue) {
            if (in_array($issue, $candidate->issues, true)) {
                return $issue;
            }
        }
        $status = ApkukCandidateService::normalizeText($candidate->apkuk->status);
        if (in_array(ApkukCandidateService::ISSUE_TIDAK_ADA_KEBUTUHAN, $candidate->issues, true)
            && in_array($status, ApkukCandidateService::NEED_STATUSES, true)) {
            return 'BELUM_EKSEKUSI_KEBUTUHAN_NOL';
        }

        return null;
    }
}
