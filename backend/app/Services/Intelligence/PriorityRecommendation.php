<?php

namespace App\Services\Intelligence;

use App\Models\Inspection;
use App\Services\Apkuk\Generation\ApkukShiftGenerator;
use App\Services\Row\RowDailyGenerator;
use App\Services\ShiftService;
use App\Services\Vegetation\ReadOnlySnapshot;
use App\Support\PenyulangName;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Throwable;

/**
 * WP-08 D3 — pratinjau rekomendasi prioritas pekerjaan per jalur (read-only).
 *
 * Tidak ada mesin baru: memakai pratinjau generator yang sudah ada (APKUK POSKO, ROW) di dalam
 * transaksi READ ONLY, sehingga kuota, konflik target, pemetaan Section, reschedule, kewenangan
 * POSKO dan kelayakan kandidat mengikuti aturan yang sama dengan generator. Indeks risiko
 * penyulang hanya ditampilkan sebagai konteks; tidak mengubah urutan operasional.
 *
 * - POSKO: kandidat APKUK (TL internal, temuan INSPEKSI, SPS lama yang layak) + alasan tahan.
 * - INSPEKSI: penyulang yang disarankan diprioritaskan inspeksi (indeks relatif tinggi dan
 *   jarang dikunjungi). Saran, bukan penugasan.
 * - ROW: hanya temuan INSPEKSI ROW tervalidasi; vegetasi SPS UNKNOWN tidak dijadikan kandidat.
 * - HARSUS: manual oleh TL.
 * Tidak ada WO yang diterbitkan dari halaman ini.
 */
final class PriorityRecommendation
{
    public const VERSION = 'wp08.priority_preview.v1';

    public function __construct(
        private readonly ApkukShiftGenerator $apkuk,
        private readonly RowDailyGenerator $row,
        private readonly ShiftService $shifts,
    ) {}

    /**
     * @param  array<string, mixed>  $risk  hasil FeederRiskBaseline::evaluate
     * @return array<string, mixed>
     */
    public function preview(array $risk, ?string $penyulangKey = null): array
    {
        $index = [];
        foreach ($risk['rows'] as $row) {
            $index[$row['key']] = ['relative_index' => $row['relative_index'], 'band' => $row['band'], 'rank' => $row['rank']];
        }
        $current = $this->shifts->instanceAt();

        return [
            'version' => self::VERSION,
            'status' => 'PREVIEW',
            'issues_work_orders' => false,
            'shift' => $current,
            'posko' => $this->posko($current['operational_date'], $current['code'], $index, $penyulangKey),
            'inspeksi' => $this->inspeksi($risk, $penyulangKey),
            'row' => $this->rowLane($this->shifts->today()),
            'harsus' => ['status' => 'MANUAL', 'note' => 'Pekerjaan khusus (HARSUS) tetap ditentukan TL secara manual dari aset/keypoint atau aset internal; tidak ada rekomendasi otomatis.'],
            'issued_priority_url' => Route::has('admin.priority-work-orders.index') ? route('admin.priority-work-orders.index') : null,
        ];
    }

    /** @param array<string, array<string, mixed>> $index */
    private function posko(string $date, string $shift, array $index, ?string $penyulangKey): array
    {
        try {
            $plan = ReadOnlySnapshot::run(DB::connection(), fn () => $this->apkuk->dryRun($date, $shift));
        } catch (Throwable $e) {
            return ['status' => 'TIDAK_TERSEDIA', 'reason' => $e->getMessage()];
        }
        $items = [];
        foreach ($plan['summary'] as $row) {
            foreach ($row['planned'] ?? [] as $p) {
                $key = PenyulangName::canonical($p['penyulang'] ?? null);
                if ($penyulangKey !== null && $key !== $penyulangKey) {
                    continue;
                }
                $items[] = [
                    'posko' => $row['posko'],
                    'rank' => $p['rank'] ?? null,
                    'source' => $p['source'] ?? 'SPS',
                    'no_tiang' => $p['no_tiang'] ?? null,
                    'penyulang' => $p['penyulang'] ?? null,
                    'section' => $p['section'] ?? null,
                    'quantity' => $p['kurang_bh'] ?? null,
                    'reasons' => $p['reasons'] ?? [],
                    'feeder_context' => $index[$key] ?? null,
                ];
            }
        }

        return [
            'status' => 'PREVIEW',
            'date' => $date,
            'shift' => $shift,
            'rows' => array_map(fn ($r) => ['posko' => $r['posko'], 'carry_over' => $r['carry_over'] ?? 0, 'new' => $r['new_this_run'] ?? 0, 'shortfall' => $r['shortfall'] ?? 0, 'status' => $r['status'] ?? null], $plan['summary']),
            'items' => $items,
            'held_by_reason' => collect($plan['held'])->countBy(fn ($h) => $h['reason'] ?? 'LAINNYA')->sortDesc()->all(),
            'note' => 'Urutan = urutan generator yang berlaku (temuan/kebutuhan internal dulu, lalu ranking baseline SPS). Indeks risiko penyulang hanya konteks.',
        ];
    }

    /** @param array<string, mixed> $risk */
    private function inspeksi(array $risk, ?string $penyulangKey): array
    {
        $since = CarbonImmutable::now()->subDays(90);
        $visits = Inspection::query()->whereNotNull('penyulang_id')->where('visited_at', '>=', $since)
            ->selectRaw('penyulang_id, count(*) as n, max(visited_at) as last')->groupBy('penyulang_id')->get()->keyBy('penyulang_id');
        $items = [];
        foreach ($risk['rows'] as $row) {
            if ($row['penyulang_id'] === null || ($penyulangKey !== null && $row['key'] !== $penyulangKey)) {
                continue;
            }
            $visit = $visits->get($row['penyulang_id']);
            $count = (int) ($visit->n ?? 0);
            $reasons = [];
            if ($row['band'] === 'DI_ATAS_RATA_RATA') {
                $reasons[] = "Indeks relatif {$row['relative_index']} (di atas rata-rata ULP).";
            }
            if ($row['recent'] > 0) {
                $reasons[] = "{$row['recent']} gangguan tervalidasi dalam 90 hari terakhir.";
            }
            $reasons[] = $count === 0 ? 'Belum ada kunjungan INSPEKSI tercatat dalam 90 hari.' : "{$count} kunjungan INSPEKSI dalam 90 hari.";
            $items[] = [
                'penyulang' => $row['name'],
                'key' => $row['key'],
                'relative_index' => $row['relative_index'],
                'band' => $row['band'],
                'recent' => $row['recent'],
                'inspections_90d' => $count,
                'last_inspection' => $visit?->last ? CarbonImmutable::parse($visit->last)->setTimezone(ShiftService::TIMEZONE)->toDateString() : null,
                'reasons' => $reasons,
                // Urut: indeks tinggi dulu, lalu yang paling jarang dikunjungi.
                'sort' => [$row['relative_index'], -$count],
            ];
        }
        usort($items, fn ($a, $b) => ($b['sort'][0] <=> $a['sort'][0]) ?: ($b['sort'][1] <=> $a['sort'][1]) ?: strcmp($a['key'], $b['key']));
        foreach ($items as $i => &$item) {
            $item['rank'] = $i + 1;
            unset($item['sort']);
        }
        unset($item);

        return ['status' => 'PREVIEW', 'items' => $items, 'note' => 'Saran area inspeksi per penyulang; penugasan tetap dibuat TL di menu INSPEKSI.'];
    }

    private function rowLane(string $date): array
    {
        try {
            $plan = ReadOnlySnapshot::run(DB::connection(), fn () => $this->row->dryRun($date));
        } catch (Throwable $e) {
            return ['status' => 'TIDAK_TERSEDIA', 'reason' => $e->getMessage()];
        }

        return [
            'status' => 'PREVIEW',
            'date' => $date,
            'approved_findings' => $plan['approved_row_findings'] ?? 0,
            'teams' => array_map(fn ($r) => ['team' => $r['team_code'], 'new' => $r['new'], 'shortfall' => $r['shortfall'], 'planned' => $r['planned']], $plan['rows']),
            'held_by_reason' => $plan['held_by_reason'] ?? [],
            'vegetation_source' => $plan['vegetation_source'] ?? null,
        ];
    }
}
