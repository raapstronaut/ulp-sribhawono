<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Penyulang;
use App\Services\Incident\IncidentReader;
use App\Services\Intelligence\DataReadinessSummary;
use App\Services\Intelligence\FeederRiskBaseline;
use App\Services\Intelligence\MaintenanceEffectiveness;
use App\Services\Intelligence\PriorityRecommendation;
use App\Services\Ml\Dataset\DatasetParameters;
use App\Services\ShiftService;
use App\Support\PenyulangName;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * WP-08 — Intelligence Engine (Web Admin). Seluruh halaman baca saja: tidak menerbitkan WO,
 * tidak mengubah ranking operasional, tidak melatih model.
 */
class IntelligenceController extends Controller
{
    public const TABS = [
        'risiko' => 'Risiko Penyulang',
        'histori' => 'Histori Gangguan',
        'prioritas' => 'Rekomendasi Prioritas',
        'efektivitas' => 'Evaluasi Pemeliharaan',
        'kesiapan' => 'Kesiapan & Kualitas Data',
        'penjelasan' => 'Penjelasan Metode',
    ];

    public function index(Request $request): View
    {
        $tab = array_key_exists((string) $request->query('tab'), self::TABS) ? (string) $request->query('tab') : 'risiko';
        $today = CarbonImmutable::now(ShiftService::TIMEZONE)->startOfDay();
        $to = self::date($request->query('to')) ?? $today;
        $from = self::date($request->query('from')) ?? $to->subDays(364);
        if ($from->gt($to)) {
            [$from, $to] = [$to, $from];
        }
        $penyulangs = Penyulang::query()->where('is_active', true)->orderBy('nama_penyulang')->get(['id', 'kode_penyulang', 'nama_penyulang']);
        $penyulang = $penyulangs->firstWhere('id', (string) $request->query('penyulang_id'));
        $penyulangKey = $penyulang ? PenyulangName::canonical($penyulang->kode_penyulang) : null;

        $data = ['tab' => $tab, 'tabs' => self::TABS, 'from' => $from, 'to' => $to, 'penyulangs' => $penyulangs, 'penyulang' => $penyulang];
        $data += match ($tab) {
            'risiko' => ['risk' => app(FeederRiskBaseline::class)->evaluate($to, $penyulang?->id)],
            'histori' => $this->history($from, $to, $penyulang),
            'prioritas' => ['priority' => app(PriorityRecommendation::class)->preview(app(FeederRiskBaseline::class)->evaluate($today), $penyulangKey)],
            'efektivitas' => ['effectiveness' => app(MaintenanceEffectiveness::class)->evaluate($from, $to, $penyulang?->id)],
            'kesiapan' => ['readiness' => app(DataReadinessSummary::class)->summarize()],
            default => ['method' => ['baseline' => FeederRiskBaseline::class, 'horizon' => (new DatasetParameters)->horizonDays]],
        };

        return view('admin.intelligence.index', $data);
    }

    /** @return array<string, mixed> */
    private function history(CarbonImmutable $from, CarbonImmutable $to, ?Penyulang $penyulang): array
    {
        $reader = app(IncidentReader::class);
        $filters = ['from' => $from->toDateString(), 'to' => $to->toDateString()] + ($penyulang ? ['penyulang_id' => $penyulang->id] : []);

        return [
            'summary' => $reader->summary($filters),
            'perMonth' => $reader->breakdown($filters, 'month'),
            'perCause' => $reader->breakdown($filters, 'cause'),
            'perPenyulang' => $penyulang ? [] : $reader->breakdown($filters, 'penyulang'),
        ];
    }

    private static function date(mixed $value): ?CarbonImmutable
    {
        return is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) ? CarbonImmutable::parse($value, ShiftService::TIMEZONE)->startOfDay() : null;
    }
}
