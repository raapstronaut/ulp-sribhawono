<?php

namespace App\Services\Ml\Dataset;

use App\Services\Apkuk\ApkukSectionService;
use App\Services\Apkuk\SectionPoskoMap;
use App\Support\PenyulangName;
use Illuminate\Support\Facades\DB;

/**
 * Membaca sumber untuk dataset ML-01. Dipanggil di dalam ReadOnlySnapshot (READ ONLY,
 * REPEATABLE READ) oleh command; kelas ini sendiri tidak pernah menulis.
 *
 * Minimisasi data: hanya kolom di SELECT eksplisit di bawah yang dibaca. Kolom nama petugas
 * (apkuks.petugas, vegetasi user_*), foto, uraian bebas, dan seluruh tabel akun/transaksi
 * operasional (WO, PASILA, INSPEKSI, laporan) TIDAK dibaca, sehingga data simulasi seperti
 * WO "UJI INTEGRASI" atau "[DEMO]" tidak mungkin masuk dataset.
 *
 * Section kejadian diambil dari `gangguans.keypoint_pusat` (pemutus yang bekerja) yang dicocokkan
 * dengan referensi Section pada penyulang yang SAMA. Hanya entri SectionPoskoMap tanpa alasan
 * ditahan (reason === null) yang sah: Section ambigu/multi-penyulang, penyulang tidak dikenal,
 * Posko PIC belum terverifikasi, dan alias (USULAN maupun AKTIF) TIDAK dihitung valid hanya
 * karena namanya cocok. Interpretasi ini perlu disahkan di ML-0; metodenya dicatat per kejadian.
 */
final class DatasetSourceReader
{
    /** Sumber gangguan yang sah untuk label/fitur. Sumber lain dikecualikan dan dihitung. */
    public const ALLOWED_GANGGUAN_SOURCES = ['PLN_PUSAT'];

    public const RESOLVED = 'RESOLVED_KEYPOINT_PUSAT';

    public const UNKNOWN_SECTION = 'UNKNOWN_SECTION';

    public const PENYULANG_MISMATCH = 'PENYULANG_MISMATCH';

    public const EMPTY_KEYPOINT = 'EMPTY_KEYPOINT';

    public const SECTION_NOT_VERIFIED = 'SECTION_REFERENCE_NOT_VERIFIED';

    /**
     * @return array{
     *   events: array<int, array{event_id: string, date: string, cause: string, section_id: ?string, penyulang: string, resolution: string}>,
     *   sections: array<int, array{section_id: string, section_key: string, penyulang: string}>,
     *   data_through: ?string,
     *   provenance: array<string, mixed>,
     *   source_quality: array<string, mixed>
     * }
     */
    public function read(SectionPoskoMap $map): array
    {
        ['sections' => $sections, 'index' => $index, 'held' => $held, 'held_by_reason' => $heldByReason] = self::sectionIndex($map);

        $raw = DB::table('gangguans')
            ->orderBy('id_gangguan')
            ->get(['id_gangguan', 'tanggal_kejadian', 'penyulang', 'penyebab', 'keypoint_pusat', 'no_tiang', 'sumber_data', 'last_synced_at', 'created_at']);

        $events = [];
        $excluded = ['source_not_allowed' => [], 'missing_date' => 0];
        $resolution = [];
        $resolutionBinatang = [];
        $duplicates = [];
        $availability = ['recorded_after_event_date' => 0, 'recorded_on_or_before_event_date' => 0, 'record_time_missing' => 0];
        foreach ($raw as $r) {
            if (! in_array((string) $r->sumber_data, self::ALLOWED_GANGGUAN_SOURCES, true)) {
                $excluded['source_not_allowed'][(string) $r->sumber_data] = ($excluded['source_not_allowed'][(string) $r->sumber_data] ?? 0) + 1;

                continue;
            }
            if ($r->tanggal_kejadian === null) {
                $excluded['missing_date']++;

                continue;
            }

            $penyulang = PenyulangName::canonical($r->penyulang);
            $cause = self::causeClass($r->penyebab);
            [$sectionId, $how] = self::resolveSection($index, $held, $r->keypoint_pusat, $penyulang);

            $date = substr((string) $r->tanggal_kejadian, 0, 10);
            $recorded = $r->created_at !== null ? substr((string) $r->created_at, 0, 10) : null;
            $availability[match (true) {
                $recorded === null => 'record_time_missing',
                $recorded > $date => 'recorded_after_event_date',
                default => 'recorded_on_or_before_event_date',
            }]++;
            $events[] = ['event_id' => (string) $r->id_gangguan, 'date' => $date, 'cause' => $cause, 'section_id' => $sectionId, 'penyulang' => $penyulang, 'resolution' => $how];
            $resolution[$how] = ($resolution[$how] ?? 0) + 1;
            if ($cause === SectionWeekDatasetBuilder::CAUSE_BINATANG) {
                $resolutionBinatang[$how] = ($resolutionBinatang[$how] ?? 0) + 1;
            }
            $dupKey = $date.'|'.$penyulang.'|'.ApkukSectionService::normalize($r->no_tiang);
            $duplicates[$dupKey] = ($duplicates[$dupKey] ?? 0) + 1;
        }
        ksort($resolution);
        ksort($resolutionBinatang);
        $dupGroups = array_filter($duplicates, fn (int $n) => $n > 1);

        $lastSynced = DB::table('gangguans')->max('last_synced_at');
        $digestInput = implode("\n", array_map(fn (array $e) => implode('|', [$e['event_id'], $e['date'], $e['cause'], $e['penyulang'], $e['section_id'] ?? '']), $events));

        return [
            'events' => $events,
            'sections' => array_values($sections),
            'data_through' => $lastSynced !== null ? substr((string) $lastSynced, 0, 10) : null,
            'provenance' => [
                'gangguans' => [
                    'table' => 'gangguans',
                    'rows_total' => $raw->count(),
                    'rows_used' => count($events),
                    'allowed_sources' => self::ALLOWED_GANGGUAN_SOURCES,
                    'last_synced_at_max' => $lastSynced !== null ? (string) $lastSynced : null,
                    'event_date_min' => $events === [] ? null : min(array_column($events, 'date')),
                    'event_date_max' => $events === [] ? null : max(array_column($events, 'date')),
                    'columns_read' => ['id_gangguan', 'tanggal_kejadian', 'penyulang', 'penyebab', 'keypoint_pusat', 'no_tiang', 'sumber_data', 'last_synced_at', 'created_at'],
                    'content_sha256' => hash('sha256', $digestInput),
                ],
                'section_reference' => [
                    'source' => 'SectionPoskoMap: entri section_pic_source_rows tanpa alasan ditahan (alias tidak dipakai)',
                    'section_entries' => count($sections),
                    'held_entries_by_reason' => $heldByReason,
                    'content_sha256' => hash('sha256', implode("\n", array_keys($sections))),
                ],
                'apkuk_sync_runs' => $this->apkukSyncHistory(),
            ],
            'source_quality' => [
                'excluded' => $excluded,
                'availability' => $availability + [
                    'record_created_at_min' => $raw->min('created_at') !== null ? (string) $raw->min('created_at') : null,
                    'record_created_at_max' => $raw->max('created_at') !== null ? (string) $raw->max('created_at') : null,
                    'point_in_time_valid' => false,
                    'note' => 'created_at adalah waktu baris dimuat ke sistem ini, bukan waktu penyebab/Section diketahui. Tidak ada tanggal ketersediaan yang dapat dipercaya; tidak ada yang dikarang. Dataset hanya untuk riset retrospektif.',
                ],
                'coverage' => [
                    'verified' => false,
                    'note' => 'last_synced_at hanya waktu sinkronisasi terakhir, bukan bukti seluruh gangguan periode itu tercatat. Bulan tanpa kejadian berstatus COVERAGE_UNKNOWN dan menghentikan kematangan label.',
                ],
                'section_resolution_all' => $resolution,
                'section_resolution_binatang' => $resolutionBinatang,
                'unresolved_keypoints' => $this->unresolvedKeypoints($raw, $index),
                'duplicate_groups_date_penyulang_pole' => ['groups' => count($dupGroups), 'rows' => array_sum($dupGroups), 'handling' => 'Tidak dihapus: id_gangguan unik; label biner tidak berubah, hitungan fitur memakai semua kejadian.'],
                'cause_distribution' => $this->causeDistribution($events),
                'pole_level' => $this->poleLevelProfile($events),
            ],
        ];
    }

    /**
     * Referensi Section sah (entri SectionPoskoMap tanpa alasan ditahan) dan indeksnya. Dipakai
     * bersama oleh dataset ML-01 dan capture point-in-time agar aturan resolusinya satu.
     *
     * @return array{sections: array<string, array{section_id: string, section_key: string, penyulang: string}>, index: array<string, array<string, string>>, held: array<string, true>, held_by_reason: array<string, int>}
     */
    public static function sectionIndex(SectionPoskoMap $map): array
    {
        $sections = [];
        $index = [];
        $held = [];
        $heldByReason = [];
        foreach ($map->entries() as $entry) {
            if ($entry['reason'] !== null) {
                $held[$entry['key']] = true;
                $heldByReason[$entry['reason']] = ($heldByReason[$entry['reason']] ?? 0) + 1;

                continue;
            }
            $id = $entry['key'].'|'.$entry['penyulang'];
            $sections[$id] = ['section_id' => $id, 'section_key' => $entry['key'], 'penyulang' => $entry['penyulang']];
            $index[$entry['key']][$entry['penyulang']] = $id;
        }
        ksort($sections);
        ksort($heldByReason);

        return ['sections' => $sections, 'index' => $index, 'held' => $held, 'held_by_reason' => $heldByReason];
    }

    /**
     * Section kejadian dari keypoint_pusat pada penyulang canonical yang sama.
     *
     * @param  array<string, array<string, string>>  $index
     * @param  array<string, true>  $held
     * @return array{0: ?string, 1: string} [section_id, metode resolusi]
     */
    public static function resolveSection(array $index, array $held, ?string $keypoint, ?string $penyulang): array
    {
        $key = ApkukSectionService::normalize($keypoint);

        return match (true) {
            $key === '' => [null, self::EMPTY_KEYPOINT],
            isset($held[$key]) && ! isset($index[$key][$penyulang]) => [null, self::SECTION_NOT_VERIFIED],
            ! isset($index[$key]) => [null, self::UNKNOWN_SECTION],
            ! isset($index[$key][$penyulang]) => [null, self::PENYULANG_MISMATCH],
            default => [$index[$key][$penyulang], self::RESOLVED],
        };
    }

    public static function causeClass(?string $penyebab): string
    {
        $value = ApkukSectionService::normalize($penyebab);

        return match (true) {
            $value === '' => SectionWeekDatasetBuilder::CAUSE_UNLABELED,
            $value === 'BINATANG' => SectionWeekDatasetBuilder::CAUSE_BINATANG,
            default => SectionWeekDatasetBuilder::CAUSE_OTHER,
        };
    }

    /** @return array<string, mixed> */
    private function apkukSyncHistory(): array
    {
        $runs = DB::table('apkuk_sync_runs')->orderBy('id')->get(['id', 'status', 'snapshot_accepted', 'source_digest', 'started_at']);

        return [
            'runs' => $runs->count(),
            'accepted_runs' => $runs->where('snapshot_accepted', true)->count(),
            'first_started_at' => $runs->first()?->started_at !== null ? (string) $runs->first()->started_at : null,
            'last_started_at' => $runs->last()?->started_at !== null ? (string) $runs->last()->started_at : null,
            'note' => 'Tabel apkuks diperbarui di tempat (status, kurang_bh, section). Tidak ada histori versi per tanggal, sehingga kolom tersebut TIDAK dipakai sebagai fitur.',
        ];
    }

    /** @return array<string, int> */
    private function unresolvedKeypoints(iterable $raw, array $index): array
    {
        $out = [];
        foreach ($raw as $r) {
            if (! in_array((string) $r->sumber_data, self::ALLOWED_GANGGUAN_SOURCES, true)) {
                continue;
            }
            $key = ApkukSectionService::normalize($r->keypoint_pusat);
            if ($r->tanggal_kejadian === null) {
                continue;
            }
            if (! isset($index[$key][PenyulangName::canonical($r->penyulang)])) {
                $label = $key === '' ? '(kosong)' : $key;
                $out[$label] = ($out[$label] ?? 0) + 1;
            }
        }
        arsort($out);

        return $out;
    }

    /** @return array<string, array<string, int>> */
    private function causeDistribution(array $events): array
    {
        $out = [];
        foreach ($events as $event) {
            $month = substr($event['date'], 0, 7);
            $out[$month][$event['cause']] = ($out[$month][$event['cause']] ?? 0) + 1;
        }
        ksort($out);

        return $out;
    }

    /**
     * Profil kelayakan grain per tiang (hanya angka agregat; tidak ada daftar tiang di artefak).
     *
     * @return array<string, mixed>
     */
    private function poleLevelProfile(array $events): array
    {
        $assetKeys = [];
        foreach (DB::table('asset_source_rows')->where('jenis_aset_raw', 'TIANG_TM')->get(['id_aset_raw', 'nama_aset_raw']) as $a) {
            foreach ([$a->id_aset_raw, $a->nama_aset_raw] as $k) {
                $k = ApkukSectionService::normalize($k);
                if ($k !== '') {
                    $assetKeys[$k] = true;
                }
            }
        }
        $poleTotal = DB::table('asset_source_rows')->where('jenis_aset_raw', 'TIANG_TM')->count();

        $byId = array_column($events, null, 'event_id');
        $binatangPoles = [];
        $withPole = 0;
        $matchedAsset = 0;
        foreach (DB::table('gangguans')->whereIn('sumber_data', self::ALLOWED_GANGGUAN_SOURCES)->get(['id_gangguan', 'no_tiang']) as $g) {
            $event = $byId[(string) $g->id_gangguan] ?? null;
            if ($event === null || $event['cause'] !== SectionWeekDatasetBuilder::CAUSE_BINATANG) {
                continue;
            }
            $pole = ApkukSectionService::normalize($g->no_tiang);
            if ($pole === '') {
                continue;
            }
            $withPole++;
            if (isset($assetKeys[$pole])) {
                $matchedAsset++;
                $binatangPoles[$pole] = true;
            }
        }

        return [
            'tiang_tm_assets' => $poleTotal,
            'binatang_events_with_pole' => $withPole,
            'binatang_events_matched_to_asset' => $matchedAsset,
            'distinct_poles_with_binatang' => count($binatangPoles),
            'share_of_poles_ever_positive' => $poleTotal > 0 ? round(count($binatangPoles) / $poleTotal, 5) : null,
        ];
    }
}
