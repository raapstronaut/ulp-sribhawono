<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ApkukReconciliationItem;
use App\Models\IncidentReport;
use App\Models\NetworkAsset;
use App\Support\IncidentReportSchema;
use App\Support\InternalAssetSchema;
use App\Support\OperationalArea;
use App\Support\PenyulangName;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Data read-only untuk Peta Jaringan Admin. Tidak melakukan geocoding/tebakan lokasi.
 * `penyulang` berisi nama canonical (filter dan dropdown satu entri per penyulang, alias
 * TANGGAMUS → TANGGAMUS 2); `penyulang_sumber` berisi nilai mentah sumber.
 *
 * Titik dengan koordinat bernilai 0 atau di luar wilayah operasional tidak dikirim sebagai marker,
 * sehingga tidak ikut menentukan batas tampilan peta. Nilainya dilaporkan apa adanya di
 * `coordinate_issues`; database dan sumber tidak diubah.
 */
class MapDataController extends Controller
{
    public function showKeypoint(string $keypoint): View
    {
        $point = DB::table('keypoints')->where('id', $keypoint)->first();
        abort_if($point === null, 404);

        return view('admin.maps.keypoint-detail', ['point' => $point]);
    }

    public function index(): StreamedResponse
    {
        $feeder = fn (?string $raw): array => ['penyulang' => PenyulangName::canonical($raw) ?: null, 'penyulang_sumber' => $raw];
        $mappable = fn (object $point): bool => OperationalArea::issue((float) $point->latitude, (float) $point->longitude) === null;
        $issue = function (object $point) use ($feeder): array {
            $code = OperationalArea::issue((float) $point->latitude, (float) $point->longitude);

            return [
                ...$feeder($point->penyulang),
                'latitude' => (float) $point->latitude,
                'longitude' => (float) $point->longitude,
                'issue' => $code,
                'issue_label' => OperationalArea::ISSUE_LABELS[$code],
                'source_row_number' => $point->source_row_number,
            ];
        };

        [$keypointRows, $keypointIssues] = DB::table('keypoints')
            ->whereNotNull('latitude')
            ->whereNotNull('longitude')
            ->orderBy('id')
            ->get(['id', 'penyulang', 'jenis', 'nama', 'latitude', 'longitude', 'note', 'source_row_number'])
            ->partition($mappable);

        $keypoints = $keypointRows
            ->map(fn ($point): array => [
                'id' => (string) $point->id,
                ...$feeder($point->penyulang),
                'jenis' => $point->jenis,
                'nama' => $point->nama,
                'latitude' => (float) $point->latitude,
                'longitude' => (float) $point->longitude,
                'note' => $point->note,
                'detail_url' => route('admin.maps.keypoint.show', $point->id, false),
            ])
            ->values();

        // source_missing_at menandai laporan yang sudah diarsipkan (histori). Laporan yang menunggu
        // rekonsiliasi (tidak ada di snapshot sumber terakhir) tetap tampil sebagai marker bertanda,
        // tetapi tidak dihitung sebagai APKUK aktif.
        $apkukTampil = DB::table('apkuks')->whereNull('source_missing_at');
        $pending = array_flip(ApkukReconciliationItem::openApkukIds());
        $pendingTotal = $pending === [] ? 0 : (clone $apkukTampil)->whereIn('id', array_keys($pending))->count();
        $apkukTotal = (clone $apkukTampil)->count() - $pendingTotal;

        [$apkukRows, $apkukIssues] = (clone $apkukTampil)
            ->whereNotNull('latitude')
            ->whereNotNull('longitude')
            ->orderByDesc('tanggal')
            ->orderByDesc('id')
            ->get([
                'id', 'source_id', 'tanggal', 'penyulang', 'no_tiang',
                'status', 'kurang_bh', 'terpasang_bh', 'latitude', 'longitude', 'source_row_number',
            ])
            ->partition($mappable);

        $apkuks = $apkukRows
            ->map(fn ($point): array => [
                'id' => (string) $point->id,
                'reconciliation_pending' => isset($pending[(int) $point->id]),
                'source_id' => $point->source_id,
                'tanggal' => $point->tanggal,
                ...$feeder($point->penyulang),
                'no_tiang' => $point->no_tiang,
                'status' => $point->status,
                'kurang_bh' => $point->kurang_bh,
                'terpasang_bh' => $point->terpasang_bh,
                'detail_url' => route('admin.apkuk.show', $point->id, false),
                'latitude' => (float) $point->latitude,
                'longitude' => (float) $point->longitude,
            ])
            ->values();

        // Gangguan belum menyimpan koordinat. Tampilkan dalam daftar, bukan marker semu.
        $gangguanTotal = DB::table('gangguans')->count();
        $gangguans = DB::table('gangguans')
            ->orderByDesc('tanggal_kejadian')
            ->orderBy('id_gangguan')
            ->get([
                'id_gangguan', 'tanggal_kejadian', 'penyulang', 'peralatan',
                'no_tiang', 'sifat_gangguan', 'penyebab',
            ])
            ->map(fn ($row): array => [
                'id' => $row->id_gangguan,
                'tanggal' => $row->tanggal_kejadian,
                ...$feeder($row->penyulang),
                'peralatan' => $row->peralatan,
                'no_tiang' => $row->no_tiang,
                'sifat' => $row->sifat_gangguan,
                'penyebab' => $row->penyebab,
            ])
            ->values();

        // WP-08 C5: laporan gangguan internal (bukan riwayat SPS) yang punya koordinat sah. Laporan
        // DITOLAK tidak dikirim; status validasi ikut dikirim agar peta dapat memfilter. Tanpa
        // tebakan lokasi: laporan tanpa koordinat atau di luar wilayah tidak menjadi marker.
        $internalIncidents = [];
        $internalIncidentUnmapped = 0;
        if (IncidentReportSchema::ready()) {
            foreach (IncidentReport::query()->where('validation_status', '!=', IncidentReport::VALIDATION_DITOLAK)
                ->with(['penyulang:id,kode_penyulang,nama_penyulang', 'posko:id,nama_posko'])
                ->orderByDesc('occurred_at')->limit(2000)->get() as $report) {
                if ($report->latitude === null || $report->longitude === null
                    || OperationalArea::issue((float) $report->latitude, (float) $report->longitude) !== null) {
                    $internalIncidentUnmapped++;

                    continue;
                }
                $internalIncidents[] = [
                    'id' => $report->getKey(),
                    'code' => $report->code,
                    ...$feeder($report->penyulang?->kode_penyulang),
                    'posko' => $report->posko?->nama_posko,
                    'occurred_at' => IncidentReport::wib($report->occurred_at),
                    'recovered_at' => IncidentReport::wib($report->recovered_at),
                    'validation_status' => $report->validation_status,
                    'validation_label' => $report->validationLabel(),
                    'recovery_status' => $report->recovery_status,
                    'no_tiang' => $report->no_tiang,
                    'asset_label' => $report->asset_label,
                    'cause' => $report->cause_code ?? $report->cause_note,
                    'latitude' => (float) $report->latitude,
                    'longitude' => (float) $report->longitude,
                    'detail_url' => route('admin.incidents.show', $report, false),
                ];
            }
        }

        $coordinateIssues = $keypointIssues
            ->map(fn ($point): array => [
                'uid' => "keypoint-{$point->id}",
                'layer' => 'keypoint',
                'label' => $point->nama,
                'jenis' => $point->jenis,
                ...$issue($point),
            ])
            ->concat($apkukIssues->map(fn ($point): array => [
                'uid' => "apkuk-{$point->id}",
                'layer' => 'apkuk',
                'label' => $point->no_tiang ?: ($point->source_id ?: "APKUK {$point->id}"),
                'source_id' => $point->source_id,
                'no_tiang' => $point->no_tiang,
                'status' => $point->status,
                'tanggal' => $point->tanggal,
                'reconciliation_pending' => isset($pending[(int) $point->id]),
                ...$issue($point),
            ]))
            ->values();
        $apkukInvalid = $apkukIssues->reject(fn ($point) => isset($pending[(int) $point->id]))->count();

        // WP-09: registri aset internal TL (bukan SPS). Hanya koordinat sah di wilayah operasional;
        // aset tanpa koordinat dihitung, tidak ditebak lokasinya. Detail menuju halaman relasi aset.
        $internalAssets = [];
        $internalAssetUnmapped = 0;
        if (InternalAssetSchema::ready()) {
            foreach (NetworkAsset::query()->where('is_active', true)->with('penyulang:id,kode_penyulang')->orderBy('asset_type')->orderBy('asset_code')->get() as $asset) {
                if ($asset->latitude === null || $asset->longitude === null
                    || OperationalArea::issue((float) $asset->latitude, (float) $asset->longitude) !== null) {
                    $internalAssetUnmapped++;

                    continue;
                }
                $internalAssets[] = [
                    'id' => $asset->getKey(),
                    'code' => $asset->asset_code,
                    'jenis' => $asset->asset_type,
                    'name' => $asset->name,
                    ...$feeder($asset->penyulang?->kode_penyulang),
                    'origin' => $asset->origin,
                    'latitude' => (float) $asset->latitude,
                    'longitude' => (float) $asset->longitude,
                    'detail_url' => route('admin.internal-data.asset', ['no_tiang' => $asset->asset_code], false),
                ];
            }
        }

        // Respons dikirim sebagai stream: isi dan urutan JSON identik dengan versi sebelumnya, tetapi
        // ±35 ribu baris aset/JTM tidak lagi ditahan sekaligus di memori (profiling WP-09: >128 MB).
        // URL detail aset dibangun dari satu template rute (hasil sama dengan route() per baris).
        $assetUrlTemplate = route('admin.aset.show', '__ASSET__', false);
        $assetUrl = static fn (int|string $id): string => str_replace('__ASSET__', (string) $id, $assetUrlTemplate);
        $hasAssets = Schema::hasTable('asset_source_rows');
        $hasJtm = Schema::hasTable('jtm_source_rows');

        return response()->stream(function () use ($feeder, $assetUrl, $hasAssets, $hasJtm, $keypoints, $apkuks, $gangguans, $internalIncidents, $internalAssets, $internalAssetUnmapped, $coordinateIssues, $keypointIssues, $apkukTotal, $apkukInvalid, $pendingTotal, $gangguanTotal, $internalIncidentUnmapped): void {
            $emitList = static function (iterable $rows): int {
                echo '[';
                $n = 0;
                foreach ($rows as $row) {
                    echo ($n++ === 0 ? '' : ','), json_encode($row, JSON_THROW_ON_ERROR);
                }
                echo ']';

                return $n;
            };

            // Inventory snapshot only; no inferred feeder or permanent asset identity.
            $assetTotal = 0;
            $assetUnmapped = 0;
            $assetRows = function () use ($hasAssets, $feeder, $assetUrl, &$assetTotal, &$assetUnmapped): \Generator {
                if (! $hasAssets) {
                    return;
                }
                foreach (DB::table('asset_source_rows')->select(['id', 'id_aset_raw', 'nama_aset_raw', 'jenis_aset_raw', 'penyulang_raw', 'latitude_raw', 'longitude_raw', 'status_raw', 'section_raw', 'posko_raw'])->orderBy('id')->cursor() as $asset) {
                    $type = strtoupper(trim((string) $asset->jenis_aset_raw));
                    if (! in_array($type, ['TIANG_TM', 'GARDU'], true)) {
                        continue;
                    }
                    $assetTotal++;
                    if (! is_numeric($asset->latitude_raw) || ! is_numeric($asset->longitude_raw)
                        || OperationalArea::issue((float) $asset->latitude_raw, (float) $asset->longitude_raw) !== null) {
                        $assetUnmapped++;

                        continue;
                    }
                    yield [
                        'id' => (string) $asset->id,
                        'source_id' => $asset->id_aset_raw,
                        'nama' => $asset->nama_aset_raw,
                        'jenis' => $type,
                        ...$feeder($asset->penyulang_raw),
                        'latitude' => (float) $asset->latitude_raw,
                        'longitude' => (float) $asset->longitude_raw,
                        'status' => $asset->status_raw,
                        'section_raw' => $asset->section_raw,
                        'posko_raw' => $asset->posko_raw,
                        'detail_url' => $assetUrl($asset->id),
                    ];
                }
            };
            echo '{"assets":';
            $assetMapped = $emitList($assetRows());

            // Raw segment geometry, not verified electrical connectivity. Indeks ringkas: satu entri per
            // ID aset; ID yang muncul lebih dari sekali ditandai false (ambigu, tidak ditautkan).
            $assetIndex = [];
            if ($hasAssets) {
                foreach (DB::table('asset_source_rows')->select(['id', 'id_aset_raw', 'penyulang_raw', 'latitude_raw', 'longitude_raw'])->cursor() as $asset) {
                    $key = trim((string) $asset->id_aset_raw);
                    if ($key !== '') {
                        $assetIndex[$key] = array_key_exists($key, $assetIndex)
                            ? false
                            : [$asset->id, PenyulangName::canonical($asset->penyulang_raw), $asset->latitude_raw, $asset->longitude_raw];
                    }
                }
            }
            $resolveEndpoint = static function (?string $sourceId, ?string $sourceFeeder, float $latitude, float $longitude) use (&$assetIndex, $assetUrl): ?string {
                $key = trim((string) $sourceId);
                $match = $key === '' ? false : ($assetIndex[$key] ?? false);
                if ($match === false) {
                    return null;
                }
                [$id, $assetFeeder, $lat, $lng] = $match;
                $feederName = PenyulangName::canonical($sourceFeeder);
                if (! $feederName || $assetFeeder !== $feederName || ! is_numeric($lat) || ! is_numeric($lng)
                    || (float) $lat !== $latitude || (float) $lng !== $longitude) {
                    return null;
                }

                return $assetUrl($id);
            };

            $jtmTotal = 0;
            $jtmUnmapped = 0;
            $jtmRows = function () use ($hasJtm, $feeder, $resolveEndpoint, &$jtmTotal, &$jtmUnmapped): \Generator {
                if (! $hasJtm) {
                    return;
                }
                foreach (DB::table('jtm_source_rows')->orderBy('id')->cursor() as $segment) {
                    $jtmTotal++;
                    $coordinates = [$segment->latitude_awal_raw, $segment->longitude_awal_raw, $segment->latitude_akhir_raw, $segment->longitude_akhir_raw];
                    if (count(array_filter($coordinates, 'is_numeric')) !== 4) {
                        $jtmUnmapped++;

                        continue;
                    }
                    [$a, $b, $c, $d] = array_map('floatval', $coordinates);
                    if (OperationalArea::issue($a, $b) !== null
                        || OperationalArea::issue($c, $d) !== null
                        || ($a === $c && $b === $d)
                        || ! PenyulangName::canonical($segment->penyulang_raw)) {
                        $jtmUnmapped++;

                        continue;
                    }
                    yield [
                        'id' => (string) $segment->id,
                        'id_jtm' => $segment->id_jtm_raw,
                        ...$feeder($segment->penyulang_raw),
                        'start' => [$a, $b],
                        'end' => [$c, $d],
                        'start_asset_url' => $resolveEndpoint($segment->id_awal_raw, $segment->penyulang_raw, $a, $b),
                        'end_asset_url' => $resolveEndpoint($segment->id_akhir_raw, $segment->penyulang_raw, $c, $d),
                        'id_awal' => $segment->id_awal_raw,
                        'nama_awal' => $segment->nama_awal_raw,
                        'id_akhir' => $segment->id_akhir_raw,
                        'nama_akhir' => $segment->nama_akhir_raw,
                        'jenis_jaringan' => $segment->jenis_jaringan_raw,
                        'jenis_penghantar' => $segment->jenis_penghantar_raw,
                        'nilai_penghantar_raw' => $segment->panjang_jenis_penghantar_raw,
                        'jarak_raw' => $segment->jarak_raw,
                        'source_row_number' => $segment->source_row_number,
                        'snapshot' => $segment->tanggal_snapshot_raw,
                    ];
                }
            };
            echo ',"jtm_segments":';
            $jtmMapped = $emitList($jtmRows());
            $assetIndex = [];

            $apkukMapped = $apkuks->where('reconciliation_pending', false)->count();
            foreach (['keypoints' => $keypoints, 'apkuks' => $apkuks, 'gangguans' => $gangguans, 'incidents_internal' => $internalIncidents, 'assets_internal' => $internalAssets, 'coordinate_issues' => $coordinateIssues] as $name => $layer) {
                echo ',"', $name, '":', json_encode($layer, JSON_THROW_ON_ERROR);
            }
            echo ',"meta":', json_encode([
                'jtm_total' => $jtmTotal,
                'jtm_mapped' => $jtmMapped,
                'jtm_unmapped' => $jtmUnmapped,
                'asset_total' => $assetTotal,
                'asset_mapped' => $assetMapped,
                'asset_unmapped' => $assetUnmapped,
                'keypoint_mapped' => $keypoints->count(),
                'keypoint_invalid_coordinates' => $keypointIssues->count(),
                'apkuk_active_total' => $apkukTotal,
                'apkuk_mapped' => $apkukMapped,
                'apkuk_invalid_coordinates' => $apkukInvalid,
                'apkuk_without_coordinates' => $apkukTotal - $apkukMapped - $apkukInvalid,
                'operational_bounds' => OperationalArea::bounds(),
                'apkuk_pending_reconciliation' => $pendingTotal,
                'apkuk_pending_mapped' => $apkuks->count() - $apkukMapped,
                'gangguan_total' => $gangguanTotal,
                'gangguan_mapped' => 0,
                'incident_internal_mapped' => count($internalIncidents),
                'incident_internal_unmapped' => $internalIncidentUnmapped,
                'asset_internal_mapped' => count($internalAssets),
                'asset_internal_unmapped' => $internalAssetUnmapped,
                'generated_at' => now('Asia/Jakarta')->format('d/m/Y H:i').' WIB',
            ], JSON_THROW_ON_ERROR), '}';
        }, 200, ['Content-Type' => 'application/json']);
    }
}
