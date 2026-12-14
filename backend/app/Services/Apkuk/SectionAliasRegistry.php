<?php

namespace App\Services\Apkuk;

use App\Models\SectionAliasDecision;
use App\Services\MasterData\SectionAliasDecisionService;
use App\Support\PenyulangName;

/**
 * Alias Section terkendali (config/section_aliases.php): nama Section sumber APKUK → nama Section
 * SECTION_PIC_RAW, dibatasi penyulang, tanpa fuzzy matching. Hanya alias VERIFIED dengan
 * persetujuan lengkap yang aktif; USULAN aktif hanya dalam simulasi pratinjau. Data sumber tidak
 * pernah diubah.
 *
 * WP-07: keputusan eksplisit TL (section_alias_decisions, keputusan terakhir berlaku) menimpa status
 * config untuk alias yang terdaftar: APPROVED = VERIFIED dengan approval (by, at, reference),
 * REJECTED = tidak sah, REVOKED = kembali ke config. Tanpa skema WP-07: config saja.
 */
final class SectionAliasRegistry
{
    public const STATE_AKTIF = 'AKTIF';

    public const STATE_USULAN = 'USULAN';

    public const STATE_SIMULASI = 'SIMULASI';

    public const STATE_TIDAK_SAH = 'TIDAK_SAH';

    public const STATE_AMBIGU = 'AMBIGU';

    public const STATE_KONFLIK = 'KONFLIK';

    public function __construct(private readonly bool $simulateProposed = false) {}

    public static function simulating(): self
    {
        return new self(true);
    }

    public function isSimulating(): bool
    {
        return $this->simulateProposed;
    }

    /**
     * @param  array<string, array{value: string, feeders: array<string, array<string, true>>}>  $sections  section ternormalisasi dari SECTION_PIC_RAW
     * @return array{active: array<string, string>, entries: array<int, array<string, mixed>>}
     *                                                                                         active: "PENYULANG|ALIAS" → kunci Section canonical
     */
    public function evaluate(array $sections): array
    {
        $entries = [];
        $decisions = SectionAliasDecisionService::latest();
        foreach ((array) config('section_aliases.aliases', []) as $raw) {
            $decision = $decisions[SectionAliasDecisionService::key((string) ($raw['penyulang'] ?? ''), (string) ($raw['alias'] ?? ''), (string) ($raw['canonical'] ?? ''))] ?? null;
            if ($decision?->decision === SectionAliasDecision::APPROVED) {
                $raw['status'] = 'VERIFIED';
                $raw['approval'] = ['by' => $decision->decidedBy?->name ?? 'TL', 'at' => $decision->created_at?->toDateString(), 'reference' => $decision->reference, 'source' => 'DB'];
            }
            $feeder = PenyulangName::canonical((string) ($raw['penyulang'] ?? ''));
            $alias = ApkukSectionService::normalize($raw['alias'] ?? null);
            $canonical = ApkukSectionService::normalize($raw['canonical'] ?? null);
            $status = mb_strtoupper((string) ($raw['status'] ?? ''));
            $approval = (array) ($raw['approval'] ?? []);
            $approved = filled($approval['by'] ?? null) && filled($approval['at'] ?? null) && filled($approval['reference'] ?? null);

            $problem = match (true) {
                $feeder === null || $feeder === '' => 'penyulang kosong/tidak dikenal',
                $alias === '' || $canonical === '' || ApkukSectionService::isPlaceholder($alias) || ApkukSectionService::isPlaceholder($canonical) => 'alias/target kosong atau placeholder',
                $alias === $canonical => 'alias sama dengan target',
                $decision?->decision === SectionAliasDecision::REJECTED => 'ditolak TL ('.$decision->reference.')',
                ! in_array($status, ['USULAN', 'VERIFIED'], true) => 'status harus USULAN atau VERIFIED',
                $status === 'VERIFIED' && ! $approved => 'VERIFIED tanpa approval lengkap (by, at, reference)',
                ! isset($sections[$canonical]['feeders'][$feeder]) => 'target tidak ada pada penyulang ini di SECTION_PIC_RAW',
                default => null,
            };
            $state = match (true) {
                $problem !== null => self::STATE_TIDAK_SAH,
                isset($sections[$alias]) => self::STATE_KONFLIK,
                $status === 'VERIFIED' => self::STATE_AKTIF,
                $this->simulateProposed => self::STATE_SIMULASI,
                default => self::STATE_USULAN,
            };
            $entries[] = [
                'penyulang' => (string) $feeder,
                'alias' => (string) ($raw['alias'] ?? ''),
                'canonical' => (string) ($raw['canonical'] ?? ''),
                'alias_key' => $alias,
                'canonical_key' => $canonical,
                'status' => $status,
                'state' => $state,
                'note' => $problem ?? ($state === self::STATE_KONFLIK ? 'alias sudah merupakan Section sah di SECTION_PIC_RAW' : null),
                'provenance' => array_values((array) ($raw['provenance'] ?? [])),
                'approval' => $approved ? $approval : null,
                'decision' => $decision?->decision,
            ];
        }

        // Penyulang + alias yang sama dengan target berbeda: semua ditahan.
        $targets = [];
        foreach ($entries as $entry) {
            if (in_array($entry['state'], [self::STATE_AKTIF, self::STATE_SIMULASI, self::STATE_USULAN], true)) {
                $targets[$entry['penyulang'].'|'.$entry['alias_key']][$entry['canonical_key']] = true;
            }
        }
        $active = [];
        foreach ($entries as $i => $entry) {
            $key = $entry['penyulang'].'|'.$entry['alias_key'];
            if (count($targets[$key] ?? []) > 1) {
                $entries[$i]['state'] = self::STATE_AMBIGU;
                $entries[$i]['note'] = 'alias yang sama menunjuk lebih dari satu target pada penyulang ini';

                continue;
            }
            if (in_array($entry['state'], [self::STATE_AKTIF, self::STATE_SIMULASI], true)) {
                $active[$key] = $entry['canonical_key'];
            }
        }

        return ['active' => $active, 'entries' => $entries];
    }
}
