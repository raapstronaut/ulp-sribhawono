<?php

namespace App\Services\Apkuk;

use App\Models\Penyulang;
use App\Services\ApkukCandidate;
use App\Services\Topology\PoskoIdentityResolver;
use App\Support\PenyulangName;
use App\Support\PoskoIdentity;
use Illuminate\Support\Facades\DB;

/**
 * Pemetaan SECTION_PIC_RAW: pemutus (Section) → penyulang → POSKO PIC.
 *
 * Kolom PENYULANG hanya terisi pada baris pertama tiap kelompok sehingga diturunkan ke baris
 * berikutnya (fill-down menurut urutan baris sumber), aturan yang sama dengan
 * SyncCoreTopologyMasters; baris sebelum penyulang pertama tidak dipetakan. Posko hanya diambil
 * dari pemetaan yang terbukti tunggal; tidak pernah ditebak dari penyulang (satu penyulang dapat
 * dilayani beberapa Posko). Nilai sumber tidak diubah.
 *
 * Satu-satunya sumber kepemilikan Section → Posko untuk generator APKUK (B2) dan PASILA (B3).
 * Kepemilikan tetap selama referensinya tetap; satu Posko boleh memegang banyak Section pada
 * banyak penyulang. Format data resmi: docs/SECTION_REFERENCE_CONTRACT.md.
 */
final class SectionPoskoMap
{
    public const REASON_SECTION_KOSONG = 'SECTION_KOSONG';

    public const REASON_SECTION_DUMMY = 'SECTION_DUMMY';

    public const REASON_PENYULANG_TIDAK_DIKENAL = 'PENYULANG_TIDAK_DIKENAL';

    public const REASON_SECTION_TIDAK_DIKENAL = 'SECTION_TIDAK_DIKENAL';

    public const REASON_SECTION_PENYULANG_LAIN = 'SECTION_PENYULANG_LAIN';

    public const REASON_SECTION_MULTI_PENYULANG = 'SECTION_MULTI_PENYULANG';

    public const REASON_POSKO_PIC_KOSONG = 'POSKO_PIC_KOSONG';

    public const REASON_POSKO_TIDAK_DIKENAL = 'POSKO_TIDAK_DIKENAL';

    public const REASON_POSKO_AMBIGU = 'POSKO_AMBIGU';

    public const LABELS = [
        self::REASON_SECTION_KOSONG => 'Section kosong di sumber dan belum dikoreksi',
        self::REASON_SECTION_DUMMY => 'Section DUMMY/placeholder dan belum dikoreksi',
        self::REASON_PENYULANG_TIDAK_DIKENAL => 'Penyulang tidak cocok dengan master',
        self::REASON_SECTION_TIDAK_DIKENAL => 'Section tidak ada di SECTION_PIC_RAW, sehingga Posko PIC tidak dapat dibuktikan',
        self::REASON_SECTION_PENYULANG_LAIN => 'Section dipetakan SECTION_PIC_RAW ke penyulang lain (bertentangan)',
        self::REASON_SECTION_MULTI_PENYULANG => 'Section tercatat di lebih dari satu penyulang pada SECTION_PIC_RAW (ambigu)',
        self::REASON_POSKO_PIC_KOSONG => 'POSKO PIC kosong pada SECTION_PIC_RAW',
        self::REASON_POSKO_TIDAK_DIKENAL => 'POSKO PIC tidak cocok dengan master Posko aktif',
        self::REASON_POSKO_AMBIGU => 'Section memiliki lebih dari satu POSKO PIC (ambigu)',
    ];

    /**
     * @param  array<string, array{value: string, feeders: array<string, array<string, true>>}>  $sections  section ternormalisasi
     * @param  array<string, Posko>  $poskos  nama Posko ternormalisasi
     * @param  array<string, Penyulang>  $penyulangs  nama penyulang canonical master aktif
     * @param  array<string, string>  $aliases  alias aktif "PENYULANG|ALIAS" → kunci Section (SectionAliasRegistry)
     * @param  array<int, array<string, mixed>>  $aliasEntries  seluruh alias terdaftar beserta statusnya
     */
    private function __construct(
        private readonly array $sections,
        private readonly array $poskos,
        private readonly array $penyulangs,
        private readonly array $aliases = [],
        private readonly array $aliasEntries = [],
    ) {}

    public static function load(): self
    {
        return self::fromRows(DB::table('section_pic_source_rows')->orderBy('source_row_number')->orderBy('id')->get(['penyulang_raw', 'pemutus_raw', 'posko_pic_raw']));
    }

    /**
     * Pemetaan dari baris berformat SECTION_PIC_RAW (penyulang_raw, pemutus_raw, posko_pic_raw) urut
     * baris sumber, mis. berkas calon data resmi yang divalidasi sebelum diimport. Master Posko dan
     * Penyulang tetap dibaca dari database.
     *
     * @param  iterable<int, object{penyulang_raw: ?string, pemutus_raw: ?string, posko_pic_raw: ?string}>  $rows
     */
    public static function fromRows(iterable $rows): self
    {
        $sections = [];
        $feeder = null;
        foreach ($rows as $row) {
            if (trim((string) $row->penyulang_raw) !== '') {
                $feeder = PenyulangName::canonical($row->penyulang_raw);
            }
            if ($feeder === null || ApkukSectionService::isPlaceholder($row->pemutus_raw)) {
                continue;
            }
            $key = ApkukSectionService::normalize($row->pemutus_raw);
            $sections[$key]['value'] ??= trim((string) preg_replace('/\s+/u', ' ', (string) $row->pemutus_raw));
            $sections[$key]['feeders'][$feeder][self::poskoKey($row->posko_pic_raw)] = true;
        }

        $poskos = app(PoskoIdentityResolver::class)->index();

        $penyulangs = [];
        foreach (Penyulang::query()->where('is_active', true)->get() as $penyulang) {
            foreach (PenyulangName::sourceNames($penyulang) as $name) {
                $penyulangs[PenyulangName::canonical($name)] ??= $penyulang;
            }
        }

        $aliases = app(SectionAliasRegistry::class)->evaluate($sections);

        return new self($sections, $poskos, $penyulangs, $aliases['active'], $aliases['entries']);
    }

    /**
     * Seluruh referensi Section: satu entri per Section per penyulang sumber, dengan Posko
     * penanggung jawab atau alasan ditahan. Urut penyulang lalu Section.
     *
     * @return array<int, array{key: string, section: string, penyulang: string, penyulang_model: ?Penyulang, posko: ?Posko, reason: ?string, posko_pic: array<int, string>}>
     */
    public function entries(): array
    {
        $entries = [];
        foreach ($this->sections as $key => $section) {
            foreach ($section['feeders'] as $feeder => $pics) {
                $penyulang = $this->penyulangs[$feeder] ?? null;
                $result = $penyulang === null
                    ? ['posko' => null, 'reason' => self::REASON_PENYULANG_TIDAK_DIKENAL]
                    : $this->resolve($feeder, $section['value']);
                $entries[] = [
                    'key' => (string) $key,
                    'section' => $section['value'],
                    'penyulang' => (string) $feeder,
                    'penyulang_model' => $penyulang,
                    'posko' => $result['posko'],
                    'reason' => $result['reason'],
                    'posko_pic' => array_values(array_filter(array_map('strval', array_keys($pics)), fn (string $pic) => $pic !== '')),
                ];
            }
        }
        usort($entries, fn (array $a, array $b) => [$a['penyulang'], $a['section']] <=> [$b['penyulang'], $b['section']]);

        return $entries;
    }

    /**
     * Section terverifikasi milik satu Posko (bisa dari beberapa penyulang).
     *
     * @return array<int, array{key: string, section: string, penyulang: string, penyulang_model: ?Penyulang, posko: ?Posko, reason: ?string, posko_pic: array<int, string>}>
     */
    public function sectionsForPosko(string $poskoId): array
    {
        return array_values(array_filter($this->entries(), fn (array $entry) => $entry['posko']?->getKey() === $poskoId));
    }

    /**
     * Referensi untuk satu Section (nilai bebas, dinormalisasi). Section yang tercatat di lebih dari
     * satu penyulang selalu berstatus ditahan, sehingga entri mana pun mewakili alasannya.
     *
     * @return array{key: string, section: string, penyulang: string, penyulang_model: ?Penyulang, posko: ?Posko, reason: ?string, posko_pic: array<int, string>}|null
     */
    public function entry(?string $section): ?array
    {
        $key = ApkukSectionService::normalize($section);
        foreach ($this->entries() as $entry) {
            if ($entry['key'] === $key) {
                return $entry;
            }
        }

        return null;
    }

    /**
     * Pemutus yang dipetakan ke penyulang ini: section ternormalisasi => nilai tampilan.
     *
     * @return array<string, string>
     */
    public function sectionsOf(string $canonicalPenyulang): array
    {
        $result = [];
        foreach ($this->sections as $key => $section) {
            if (isset($section['feeders'][$canonicalPenyulang])) {
                $result[$key] = $section['value'];
            }
        }

        return $result;
    }

    /**
     * Alias Section terdaftar beserta status (AKTIF/USULAN/SIMULASI/TIDAK_SAH/AMBIGU/KONFLIK).
     *
     * @return array<int, array<string, mixed>>
     */
    public function aliasEntries(): array
    {
        return $this->aliasEntries;
    }

    public function knows(?string $section): bool
    {
        return isset($this->sections[ApkukSectionService::normalize($section)]);
    }

    /**
     * Posko penanggung jawab untuk Section efektif pada penyulang canonical (sudah cocok master).
     *
     * @return array{posko: ?Posko, reason: ?string, section: ?string, alias?: ?string}
     */
    public function resolve(?string $canonicalPenyulang, ?string $effectiveSection): array
    {
        $section = ApkukSectionService::normalize($effectiveSection);
        $fail = fn (string $reason) => ['posko' => null, 'reason' => $reason, 'section' => $effectiveSection];

        if ($canonicalPenyulang === null || $canonicalPenyulang === '') {
            return $fail(self::REASON_PENYULANG_TIDAK_DIKENAL);
        }
        if ($section === '' || $section === '-') {
            return $fail(self::REASON_SECTION_KOSONG);
        }
        if (ApkukSectionService::isPlaceholder($section)) {
            return $fail(self::REASON_SECTION_DUMMY);
        }

        // Alias hanya dipakai bila nama sumber tidak dikenal, terverifikasi (AKTIF), dan khusus
        // penyulang ini; target tetap melalui seluruh pemeriksaan di bawah.
        $alias = null;
        if (! isset($this->sections[$section]) && isset($this->aliases[$canonicalPenyulang.'|'.$section])) {
            $alias = $effectiveSection;
            $section = $this->aliases[$canonicalPenyulang.'|'.$section];
        }

        $feeders = $this->sections[$section]['feeders'] ?? null;
        if ($feeders === null) {
            return $fail(self::REASON_SECTION_TIDAK_DIKENAL);
        }
        if (! isset($feeders[$canonicalPenyulang])) {
            return $fail(self::REASON_SECTION_PENYULANG_LAIN);
        }
        if (count($feeders) > 1) {
            return $fail(self::REASON_SECTION_MULTI_PENYULANG);
        }

        $pics = array_keys($feeders[$canonicalPenyulang]);
        if (count($pics) > 1) {
            return $fail(self::REASON_POSKO_AMBIGU);
        }
        if ($pics[0] === '') {
            return $fail(self::REASON_POSKO_PIC_KOSONG);
        }
        $posko = $this->poskos[$pics[0]] ?? null;
        if ($posko === null) {
            return $fail(self::REASON_POSKO_TIDAK_DIKENAL);
        }

        return ['posko' => $posko, 'reason' => null, 'section' => $this->sections[$section]['value'], 'alias' => $alias];
    }

    /**
     * Posko penanggung jawab kandidat APKUK: Section efektif (koreksi Admin B1) atau nilai sumber
     * bila kosong/DUMMY, agar alasan tertahan tetap menyebut nilai sumber. Dipakai generator dan
     * rekomendasi WO manual sehingga aturan kepemilikan wilayah hanya ada di satu tempat.
     *
     * @return array{posko: ?Posko, reason: ?string, section: ?string, alias?: ?string}
     */
    public function resolveCandidate(ApkukCandidate $candidate): array
    {
        return $this->resolve(
            PenyulangName::canonical($candidate->penyulang?->kode_penyulang),
            $candidate->sectionName ?? $candidate->apkuk->section,
        );
    }

    /**
     * Kepemilikan wilayah untuk kandidat APKUK yang valid: per kandidat (kunci = id APKUK) dan
     * ringkasannya. Kandidat tidak valid diabaikan; validitas data dan kepemilikan wilayah adalah
     * dua pemeriksaan berbeda.
     *
     * @param  iterable<int, ApkukCandidate>  $candidates
     * @return array{by_candidate: array<int, array{posko: ?Posko, reason: ?string, section: ?string, alias?: ?string}>, mapped: int, held: int, mapped_by_posko: array<string, int>, held_by_reason: array<string, int>}
     */
    public function summarizeCandidates(iterable $candidates): array
    {
        $out = ['by_candidate' => [], 'mapped' => 0, 'held' => 0, 'mapped_by_posko' => [], 'held_by_reason' => []];
        foreach ($candidates as $candidate) {
            if (! $candidate->isEligible()) {
                continue;
            }
            $resolved = $this->resolveCandidate($candidate);
            $out['by_candidate'][$candidate->apkuk->id] = $resolved;
            if ($resolved['posko'] !== null) {
                $out['mapped']++;
                $out['mapped_by_posko'][$resolved['posko']->id] = ($out['mapped_by_posko'][$resolved['posko']->id] ?? 0) + 1;
            } else {
                $out['held']++;
                $out['held_by_reason'][$resolved['reason']] = ($out['held_by_reason'][$resolved['reason']] ?? 0) + 1;
            }
        }
        arsort($out['held_by_reason']);

        return $out;
    }

    private static function poskoKey(?string $value): string
    {
        return PoskoIdentity::canonicalToken($value);
    }
}
