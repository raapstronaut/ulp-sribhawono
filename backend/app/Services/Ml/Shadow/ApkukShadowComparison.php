<?php

namespace App\Services\Ml\Shadow;

use App\Models\ShiftInstance;
use App\Services\Apkuk\ApkukSectionService;
use App\Services\Apkuk\Generation\ApkukShiftQuota;
use App\Services\Apkuk\Generation\BaselineCandidateRanking;
use App\Services\Apkuk\SectionPoskoMap;
use App\Services\ApkukCandidate;
use App\Services\ShiftService;
use App\Support\PenyulangName;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Shadow comparison (riset, baca saja): ranking kandidat WO APKUK yang ada
 * (BaselineCandidateRanking, strategi generator) dibandingkan dengan ranking eksperimental dari
 * skor risiko Section hasil SectionRiskReplay, pada cohort kandidat yang SAMA.
 *
 * - Tidak membuat generator kedua, tidak menulis WO, tidak mengubah skor prioritas operasional.
 * - Kandidat dihubungkan ke Section hanya lewat SectionPoskoMap (mapping canonical terverifikasi,
 *   sama dengan generator). Kandidat yang tertahan atau tanpa skor dilaporkan beserta alasannya.
 * - Perbandingan ranking hanya dilakukan bila waktu observasi kandidat dan minggu skor kompatibel;
 *   bila tidak, hasilnya hanya keterkaitan kandidat–Section tanpa ranking.
 * - Ranking eksperimental mengurutkan per Section; tiang dalam Section yang sama tetap memakai
 *   urutan baseline (skor Section bukan probabilitas per tiang).
 */
final class ApkukShadowComparison
{
    public const VERSION = 'ml.shadow.apkuk.v1';

    /** Parameter riset (bukan aturan bisnis): selisih maksimum hari antara minggu skor dan observasi kandidat. */
    public const DEFAULT_MAX_GAP_DAYS = 14;

    public const STATUS_COMPARED = 'COMPARED';

    public const STATUS_INCOMPATIBLE_TIME = 'INCOMPATIBLE_OBSERVATION_TIME';

    public const UNSCORED_INELIGIBLE = 'KANDIDAT_TIDAK_SAH';

    public const UNSCORED_MAPPING_HELD = 'MAPPING_DITAHAN';

    public const UNSCORED_SECTION_NOT_IN_SNAPSHOT = 'SECTION_TIDAK_ADA_DI_SNAPSHOT';

    public const SHADOW_MODELS = ['logistic_regression', 'frequency_rule'];

    /**
     * @param  Collection<int, ApkukCandidate>  $candidates  hasil ApkukCandidateService::evaluate()
     * @param  array<string, mixed>  $replay  hasil SectionRiskReplay::score()
     * @return array<string, mixed>
     */
    public function compare(Collection $candidates, SectionPoskoMap $map, array $replay, CarbonImmutable $observedAt, int $maxGapDays = self::DEFAULT_MAX_GAP_DAYS): array
    {
        // as_of dataset adalah tanggal WIB; observasi kandidat dibandingkan pada tanggal WIB juga.
        $scoreAsOf = CarbonImmutable::parse($replay['score_as_of'], ShiftService::TIMEZONE);
        $gapDays = (int) $scoreAsOf->diffInDays($observedAt->setTimezone(ShiftService::TIMEZONE)->startOfDay(), false);
        $compatible = $gapDays >= 0 && $gapDays <= $maxGapDays;

        // Strategi baseline generator; ShiftInstance tidak dipakai oleh baseline (hanya tanda tangan kontrak).
        $baseline = (new BaselineCandidateRanking)->rank($candidates->filter(fn (ApkukCandidate $c) => $c->isEligible())->values(), new ShiftInstance);
        $baselineRank = [];
        foreach ($baseline as $ranked) {
            $baselineRank[$ranked->candidate->apkuk->id] = $ranked->rank;
        }

        $unscored = [];
        $scoredByPosko = [];
        $poskoNames = [];
        foreach ($candidates as $candidate) {
            $id = $candidate->apkuk->id;
            if (! $candidate->isEligible()) {
                $unscored[] = ['apkuk_id' => $id, 'reason' => self::UNSCORED_INELIGIBLE, 'detail' => $candidate->issues];

                continue;
            }
            $resolved = $map->resolveCandidate($candidate);
            if ($resolved['posko'] === null) {
                $unscored[] = ['apkuk_id' => $id, 'reason' => self::UNSCORED_MAPPING_HELD, 'detail' => [$resolved['reason']]];

                continue;
            }
            $sectionId = ApkukSectionService::normalize($resolved['section']).'|'.PenyulangName::canonical($candidate->penyulang?->kode_penyulang);
            $score = $replay['sections'][$sectionId] ?? null;
            if ($score === null) {
                $unscored[] = ['apkuk_id' => $id, 'reason' => self::UNSCORED_SECTION_NOT_IN_SNAPSHOT, 'detail' => []];

                continue;
            }
            $poskoId = (string) $resolved['posko']->getKey();
            $poskoNames[$poskoId] = $resolved['posko']->nama_posko ?? $resolved['posko']->kode_posko ?? $poskoId;
            $scoredByPosko[$poskoId][] = [
                'apkuk_id' => $id,
                'section_id' => $sectionId,
                'via_alias' => ($resolved['alias'] ?? null) !== null,
                'baseline_rank' => $baselineRank[$id],
                'section_scores' => ['logistic_regression' => $score['logistic_regression'], 'frequency_rule' => $score['frequency_rule']],
            ];
        }

        $byPosko = [];
        ksort($scoredByPosko);
        foreach ($scoredByPosko as $poskoId => $rows) {
            usort($rows, fn (array $a, array $b) => $a['baseline_rank'] <=> $b['baseline_rank']);
            $entry = [
                'posko_id' => $poskoId,
                'posko' => $poskoNames[$poskoId],
                'scored_candidates' => count($rows),
                'distinct_sections' => count(array_unique(array_column($rows, 'section_id'))),
                'k' => ApkukShiftQuota::TARGET_PER_SHIFT,
                'baseline_top_k' => array_column(array_slice($rows, 0, ApkukShiftQuota::TARGET_PER_SHIFT), 'apkuk_id'),
                'shadow' => [],
            ];
            if ($compatible) {
                foreach (self::SHADOW_MODELS as $model) {
                    $order = $rows;
                    usort($order, fn (array $a, array $b) => $b['section_scores'][$model] <=> $a['section_scores'][$model] ?: $a['baseline_rank'] <=> $b['baseline_rank']);
                    $top = array_column(array_slice($order, 0, ApkukShiftQuota::TARGET_PER_SHIFT), 'apkuk_id');
                    $entry['shadow'][$model] = [
                        'top_k' => $top,
                        'top_k_overlap_with_baseline' => count(array_intersect($top, $entry['baseline_top_k'])),
                        'entering_top_k' => array_values(array_diff($top, $entry['baseline_top_k'])),
                        'leaving_top_k' => array_values(array_diff($entry['baseline_top_k'], $top)),
                    ];
                }
            }
            $entry['candidates'] = $rows;
            $byPosko[] = $entry;
        }

        $unscoredByReason = [];
        foreach ($unscored as $u) {
            $unscoredByReason[$u['reason']] = ($unscoredByReason[$u['reason']] ?? 0) + 1;
        }
        ksort($unscoredByReason);

        return [
            'version' => self::VERSION,
            'mode' => 'SHADOW_RESEARCH_ONLY',
            'status' => $compatible ? self::STATUS_COMPARED : self::STATUS_INCOMPATIBLE_TIME,
            'training_ready' => false,
            'point_in_time_valid' => false,
            'operational_approved' => false,
            'provenance' => [
                'model_id' => $replay['model_id'],
                'artifact_sha256' => $replay['artifact_sha256'],
                'dataset_version' => $replay['dataset_version'],
                'dataset_content_sha256' => $replay['dataset_content_sha256'],
                'training_cutoff' => $replay['training_cutoff'],
                'score_as_of' => $replay['score_as_of'],
                'candidates_observed_at' => $observedAt->toIso8601String(),
                'observation_gap_days' => $gapDays,
                'max_gap_days' => $maxGapDays,
                'baseline_ranking' => 'BASELINE_KEBUTUHAN_TERTUA b2.1',
            ],
            'score_semantics' => SectionRiskReplay::SCORE_SEMANTICS,
            'cohort' => [
                'candidates_total' => $candidates->count(),
                'eligible' => count($baseline),
                'scored' => array_sum(array_map('count', $scoredByPosko)),
                'unscored_by_reason' => $unscoredByReason,
            ],
            'by_posko' => $byPosko,
            'unscored' => $unscored,
            'limitations' => [
                'Grain Section-minggu: semua tiang dalam satu Section berbagi skor; urutan di dalam Section tetap baseline.',
                'Skor adalah replay retrospektif dari snapshot RETROSPECTIVE_RESEARCH, bukan fitur point-in-time pada saat kandidat diamati.',
                'Kandidat diamati sekarang dari tabel apkuks; skor memakai kejadian sebelum minggu skor. Perbandingan hanya bila selisih <= max_gap_days (parameter riset, bukan aturan bisnis).',
                'Target model adalah gangguan BINATANG, bukan kebutuhan APKUK; perbedaan ranking bukan bukti ranking mana yang lebih baik.',
                'Overlap/perbedaan top-K bukan bukti efektivitas menurunkan gangguan; efektivitas hanya dapat diuji dengan evaluasi prospektif yang disetujui.',
                'Riset shadow tidak boleh dipakai untuk penugasan WO operasional pada kondisi sekarang.',
                'Tidak ada WO, skor prioritas, atau jadwal yang dibuat atau diubah.',
            ],
        ];
    }
}
