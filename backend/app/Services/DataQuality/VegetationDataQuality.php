<?php

namespace App\Services\DataQuality;

use App\Enums\WorkOrderStatus;
use App\Models\WorkOrder;
use App\Models\WorkOrderLocationTarget;
use App\Services\Apkuk\ApkukSectionService;
use App\Services\Apkuk\SectionPoskoMap;
use App\Services\Vegetation\SpsVegetationSemantics;
use App\Services\Work\LocationTargetResolver;
use App\Support\PenyulangName;
use Illuminate\Support\Facades\DB;

/**
 * Kualitas data vegetasi (VEGETASI_RAW) untuk Admin, BACA SAJA. Memisahkan:
 * - klasifikasi mentah SPS (kondisi_raw apa adanya, bukan risiko);
 * - kualitas data (identitas, tiang, penyulang tiang, Section lewat tiang, referensi PIC, jarak);
 * - semantik risiko: tanpa konfirmasi DT-8 dan referensi resmi, risiko UNKNOWN dan tidak ada
 *   kandidat ROW sah dari vegetasi. UNKNOWN tidak pernah diubah menjadi rendah.
 *
 * Pagination dilakukan di PHP, bukan SQL: seluruh baris dibaca sekali dengan cursor (tanpa N+1)
 * agar ringkasan akurat, tetapi hanya baris halaman yang diminta yang disimpan sebagai drill-down.
 * Nilai jarak_aman dan kode pertumbuhan hanya dihitung distribusinya.
 */
final class VegetationDataQuality
{
    public const POLE_UNMATCHED = 'TIANG_TIDAK_DITEMUKAN';

    public const POLE_PENYULANG_MISMATCH = 'PENYULANG_POHON_BERBEDA_DENGAN_TIANG';

    public const SECTION_NONE = 'SECTION_TIANG_KOSONG';

    public const SECTION_AMBIGUOUS = 'SECTION_TIANG_AMBIGU';

    public const SECTION_NOT_IN_PIC = 'SECTION_TIDAK_ADA_DI_SECTION_PIC';

    public const SECTION_PIC_UNPROVEN = 'POSKO_PIC_TIDAK_TERBUKTI';

    public const SECTION_PIC_OK = 'SECTION_DAN_POSKO_PIC_TERBUKTI';

    public const IDENTITY_DUPLICATE = 'ID_POHON_GANDA';

    public const IDENTITY_EMPTY = 'ID_POHON_KOSONG';

    public const LOCATION_CLASSES = [
        self::IDENTITY_EMPTY => 'ID POHON kosong',
        self::IDENTITY_DUPLICATE => 'ID POHON ganda',
        self::POLE_UNMATCHED => 'ID tiang tidak ditemukan di ASSET_RAW',
        self::POLE_PENYULANG_MISMATCH => 'Penyulang pohon berbeda dengan penyulang tiang',
        self::SECTION_NONE => 'Tiang ditemukan, Section tiang kosong',
        self::SECTION_AMBIGUOUS => 'Tiang memiliki lebih dari satu Section',
        self::SECTION_NOT_IN_PIC => 'Section tiang tidak ada di SECTION_PIC_RAW',
        self::SECTION_PIC_UNPROVEN => 'Section dikenal, POSKO PIC tidak terbukti',
        self::SECTION_PIC_OK => 'Section tunggal dan POSKO PIC terbukti',
    ];

    public const RISK_UNKNOWN = 'UNKNOWN';

    /** Semantik terverifikasi, tetapi risiko belum dihitung di halaman ini (pakai pratinjau risiko ROW). */
    public const RISK_NOT_COMPUTED = 'BELUM_DIHITUNG';

    /** @return array<string, mixed> */
    public function report(array $filters = [], int $page = 1, int $perPage = 25): array
    {
        $map = SectionPoskoMap::load();
        $poles = [];
        $assetRows = [];
        foreach (DB::table('asset_source_rows')->select(['id_aset_raw', 'penyulang_raw', 'section_raw'])->orderBy('id')->cursor() as $asset) {
            $key = ApkukSectionService::normalize($asset->id_aset_raw);
            if ($key === '') {
                continue;
            }
            $assetRows[$key] = ($assetRows[$key] ?? 0) + 1;
            $poles[$key] ??= ['sections' => [], 'penyulang' => []];
            $poles[$key]['penyulang'][PenyulangName::canonical($asset->penyulang_raw) ?? ''] = true;
            $section = ApkukSectionService::normalize($asset->section_raw);
            if ($section !== '' && ! ApkukSectionService::isPlaceholder($section)) {
                $poles[$key]['sections'][$section] = trim((string) preg_replace('/\s+/u', ' ', (string) $asset->section_raw));
            }
        }

        $idCounts = [];
        foreach (DB::table('vegetasi_source_rows')->select('id_pohon_raw')->cursor() as $row) {
            $id = trim((string) $row->id_pohon_raw);
            $idCounts[$id] = ($idCounts[$id] ?? 0) + 1;
        }

        $semantics = SpsVegetationSemantics::fromConfig();
        $references = $this->references();
        $riskVerified = $semantics->cableDistanceStatus() === SpsVegetationSemantics::STATUS_VERIFIED && $references['verified_distance'] > 0;
        $rowRisk = $riskVerified ? self::RISK_NOT_COMPUTED : self::RISK_UNKNOWN;

        $work = $this->rowWorkHistory();
        $resolveCache = [];
        $location = array_fill_keys(array_keys(self::LOCATION_CLASSES), 0);
        $kondisi = [];
        $jarakAman = [];
        $pertumbuhan = [];
        $distance = ['jarak_pohon_saat_ini_numeric' => 0, 'jarak_pohon_numeric' => 0, 'jarak_aman_present' => 0, 'jarak_bahaya_present' => 0, 'tanggal_periksa_present' => 0];
        $byPenyulang = [];
        $rows = [];
        $matched = 0;
        $total = 0;
        $offset = max(0, ($page - 1) * $perPage);
        $q = mb_strtoupper(trim((string) ($filters['q'] ?? '')));

        $columns = ['id_pohon_raw', 'penyulang_raw', 'id_tiang_raw', 'kondisi_raw', 'jarak_aman_raw', 'jarak_bahaya_raw',
            'pertumbuhan_pohon_raw', 'jarak_pohon_raw', 'jarak_pohon_saat_ini_raw', 'tanggal_periksa_raw'];
        foreach (DB::table('vegetasi_source_rows')->select($columns)->orderBy('id')->cursor() as $tree) {
            $total++;
            $id = trim((string) $tree->id_pohon_raw);
            $penyulang = PenyulangName::canonical($tree->penyulang_raw);
            $pole = $poles[ApkukSectionService::normalize($tree->id_tiang_raw)] ?? null;
            $section = null;
            $posko = null;

            // Kepemilikan hanya terbukti bila tiang ditemukan, penyulang tiang tunggal dan sama, dan Section tunggal.
            $class = match (true) {
                $id === '' => self::IDENTITY_EMPTY,
                ($idCounts[$id] ?? 0) > 1 => self::IDENTITY_DUPLICATE,
                $pole === null => self::POLE_UNMATCHED,
                count($pole['penyulang']) !== 1 || ! isset($pole['penyulang'][$penyulang ?? '']) => self::POLE_PENYULANG_MISMATCH,
                $pole['sections'] === [] => self::SECTION_NONE,
                count($pole['sections']) > 1 => self::SECTION_AMBIGUOUS,
                default => null,
            };
            if ($class === null) {
                $section = reset($pole['sections']);
                if (! $map->knows($section)) {
                    $class = self::SECTION_NOT_IN_PIC;
                } else {
                    $resolved = $resolveCache[$penyulang.'|'.$section] ??= $map->resolve($penyulang, $section);
                    $posko = $resolved['posko']?->nama_posko;
                    $class = $posko === null ? self::SECTION_PIC_UNPROVEN : self::SECTION_PIC_OK;
                }
            }

            $location[$class]++;
            $k = trim((string) $tree->kondisi_raw) ?: '(kosong)';
            $kondisi[$k] = ($kondisi[$k] ?? 0) + 1;
            $ja = trim((string) $tree->jarak_aman_raw) ?: '(kosong)';
            $jarakAman[$ja] = ($jarakAman[$ja] ?? 0) + 1;
            $pt = trim((string) $tree->pertumbuhan_pohon_raw) ?: '(kosong)';
            $pertumbuhan[$pt] = ($pertumbuhan[$pt] ?? 0) + 1;
            $distance['jarak_pohon_saat_ini_numeric'] += self::numeric($tree->jarak_pohon_saat_ini_raw) ? 1 : 0;
            $distance['jarak_pohon_numeric'] += self::numeric($tree->jarak_pohon_raw) ? 1 : 0;
            $distance['jarak_aman_present'] += trim((string) $tree->jarak_aman_raw) !== '' ? 1 : 0;
            $distance['jarak_bahaya_present'] += trim((string) $tree->jarak_bahaya_raw) !== '' ? 1 : 0;
            $distance['tanggal_periksa_present'] += trim((string) $tree->tanggal_periksa_raw) !== '' ? 1 : 0;
            $penyulangLabel = $penyulang ?? '(tidak dikenal)';
            $byPenyulang[$penyulangLabel] = ($byPenyulang[$penyulangLabel] ?? 0) + 1;

            $match = (($filters['class'] ?? '') === '' || $filters['class'] === $class)
                && (($filters['penyulang'] ?? '') === '' || $filters['penyulang'] === $penyulangLabel)
                && (($filters['posko'] ?? '') === '' || $filters['posko'] === $posko)
                && ($q === '' || str_contains(mb_strtoupper($id), $q) || str_contains(mb_strtoupper((string) $tree->id_tiang_raw), $q));
            if (! $match) {
                continue;
            }
            // Hanya baris di jendela halaman yang disimpan; sisanya cukup dihitung.
            if ($matched >= $offset && $matched < $offset + $perPage) {
                $rows[] = [
                    'id_pohon' => $id, 'penyulang' => $penyulang, 'id_tiang' => $tree->id_tiang_raw, 'section_via_tiang' => $section,
                    'posko_pic' => $posko, 'class' => $class, 'kondisi_raw' => $tree->kondisi_raw, 'jarak_pohon_saat_ini_raw' => $tree->jarak_pohon_saat_ini_raw,
                    'jarak_aman_raw' => $tree->jarak_aman_raw, 'pertumbuhan_raw' => $tree->pertumbuhan_pohon_raw, 'tanggal_periksa_raw' => $tree->tanggal_periksa_raw,
                    'row_work' => $work['by_tree'][$id] ?? null, 'risk' => $rowRisk,
                ];
            }
            $matched++;
        }

        arsort($kondisi);
        arsort($jarakAman);
        ksort($pertumbuhan);
        ksort($byPenyulang);

        return [
            'trees' => $total,
            'unique_ids' => count(array_filter($idCounts, fn (int $n, string $id) => $id !== '' && $n === 1, ARRAY_FILTER_USE_BOTH)),
            'location' => $location,
            'by_penyulang' => $byPenyulang,
            'sps_kondisi_raw' => $kondisi,
            'distance' => $distance,
            'dt8_observed' => [
                'jarak_aman_raw' => array_slice($jarakAman, 0, 10, true),
                'pertumbuhan_pohon_raw' => $pertumbuhan,
                'note' => 'Distribusi nilai mentah saja. Makna jarak_aman dan kode pertumbuhan menunggu jawaban pemilik data (DT-8).',
            ],
            'references' => $references,
            'risk' => [
                'cable_distance_semantics' => $semantics->cableDistanceStatus(),
                'row_value' => $rowRisk,
                // Tanpa DT-8 seluruh pohon UNKNOWN dan kandidat ROW sah = 0 menurut aturan, bukan hasil hitung.
                // Bila semantik terverifikasi, angka di halaman ini null (belum dihitung), bukan nol.
                'unknown' => $riskVerified ? null : $total,
                'validated' => null,
                'row_candidates_valid' => $riskVerified ? null : 0,
                'held_reason' => $riskVerified
                    ? 'Semantik terverifikasi; risiko dihitung di pratinjau risiko ROW, tidak di halaman ini.'
                    : 'RISIKO_UNKNOWN: semantik jarak kabel (DT-8) dan referensi jarak resmi belum terverifikasi',
            ],
            'identity' => [
                'asset_ids' => count($poles),
                'asset_ids_with_multiple_rows' => count(array_filter($assetRows, fn (int $n) => $n > 1)),
                'asset_ids_with_multiple_penyulang' => count(array_filter($poles, fn (array $p) => count($p['penyulang']) > 1)),
            ],
            'row_work' => $work['summary'],
            'rows' => $rows,
            'rows_total' => $matched,
        ];
    }

    /**
     * Riwayat WO ROW per ID POHON dari target WO aplikasi (bukan riwayat pemangkasan SPS).
     * WO dibatalkan dipisah dan tidak dihitung sebagai pekerjaan aktif atau selesai.
     */
    private function rowWorkHistory(): array
    {
        $targets = DB::table('work_order_location_targets')
            ->where('target_type', WorkOrderLocationTarget::TYPE_VEGETASI)
            ->join('work_orders', 'work_orders.id', '=', 'work_order_location_targets.work_order_id')
            ->where('work_orders.team_type', WorkOrder::TEAM_ROW)
            ->get(['work_order_location_targets.target_key', 'work_orders.code', 'work_orders.status']);
        $byTree = [];
        $counts = ['done' => 0, 'active' => 0, 'cancelled' => 0];
        $trees = ['done' => [], 'active' => []];
        foreach ($targets as $t) {
            $id = substr((string) $t->target_key, strlen(LocationTargetResolver::VEGETATION_KEY_PREFIX));
            $status = WorkOrderStatus::tryFrom((string) $t->status);
            $bucket = match (true) {
                $status === WorkOrderStatus::Dibatalkan => 'cancelled',
                $status !== null && $status->isTerminal() => 'done',
                default => 'active',
            };
            $counts[$bucket]++;
            if ($bucket !== 'cancelled') {
                $trees[$bucket][$id] = true;
            }
            $byTree[$id][] = $t->code.' ('.$t->status.')';
        }

        return ['by_tree' => array_map(fn (array $codes) => implode(', ', $codes), $byTree), 'summary' => [
            'trees_with_active_row_work_order' => count($trees['active']),
            'trees_with_completed_row_work_order' => count($trees['done']),
            'work_orders_active' => $counts['active'],
            'work_orders_completed' => $counts['done'],
            'work_orders_cancelled' => $counts['cancelled'],
            'note' => 'Hanya WO ROW di aplikasi ini; WO dibatalkan tidak dihitung sebagai pekerjaan. Riwayat pemangkasan SPS tidak ada di skema VEGETASI_RAW saat ini.',
        ]];
    }

    /** @return array<string, int> */
    private function references(): array
    {
        $count = fn (string $table) => DB::getSchemaBuilder()->hasTable($table) ? [DB::table($table)->count(), DB::table($table)->where('is_verified', true)->count()] : [0, 0];
        [$growth, $growthVerified] = $count('vegetation_growth_references');
        [$dist, $distVerified] = $count('vegetation_distance_references');

        return ['growth' => $growth, 'verified_growth' => $growthVerified, 'distance' => $dist, 'verified_distance' => $distVerified];
    }

    private static function numeric(?string $value): bool
    {
        $v = str_replace(',', '.', trim((string) $value));

        return $v !== '' && is_numeric($v);
    }
}
