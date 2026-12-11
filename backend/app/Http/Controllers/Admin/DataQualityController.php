<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ApkukSyncRun;
use App\Models\Posko;
use App\Services\Apkuk\SectionPoskoMap;
use App\Services\ApkukCandidateService;
use App\Services\DataQuality\ApkukDataQuality;
use App\Services\DataQuality\SectionMappingSimulation;
use App\Services\DataQuality\VegetationDataQuality;
use App\Services\ShiftService;
use App\Services\Vegetation\ReadOnlySnapshot;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/**
 * Kualitas Data Operasional (BACA SAJA): APKUK, simulasi mapping Section, dan vegetasi.
 * Semua pembacaan berjalan dalam satu transaksi READ ONLY yang selalu di-rollback. Halaman ini
 * tidak mengubah data, tidak mengesahkan alias, dan tidak menyediakan aksi persetujuan; browser
 * hanya menerima ringkasan dan satu halaman drill-down (pagination di server).
 */
class DataQualityController extends Controller
{
    public const TABS = ['apkuk' => 'APKUK', 'mapping' => 'Mapping Section', 'vegetasi' => 'Vegetasi'];

    public const PER_PAGE = 25;

    public function index(Request $request, ApkukCandidateService $candidates, SectionMappingSimulation $simulation, VegetationDataQuality $vegetation, ShiftService $shifts): View
    {
        $tab = $this->choice($request, 'tab', array_keys(self::TABS)) ?? 'apkuk';
        $page = max(1, min(100000, (int) $request->query('page', 1)));
        $filters = [
            'penyulang' => $this->text($request, 'penyulang'),
            'posko' => $this->text($request, 'posko'),
            'q' => $this->text($request, 'q'),
            'class' => $this->choice($request, 'class', array_keys($tab === 'vegetasi' ? VegetationDataQuality::LOCATION_CLASSES : ApkukDataQuality::CLASSES)) ?? '',
            'issue' => $this->text($request, 'issue'),
        ];

        $data = ReadOnlySnapshot::run(DB::connection(), function () use ($tab, $page, $filters, $candidates, $simulation, $vegetation, $shifts): array {
            $observedAt = now();
            $base = [
                'observed_at' => $observedAt,
                'apkuk_last_sync' => ApkukSyncRun::query()->whereNotNull('finished_at')->latest('finished_at')->first(['status', 'finished_at']),
                'vegetation_imported_at' => DB::table('vegetasi_source_rows')->max('imported_at'),
                'poskoOptions' => Posko::query()->where('is_active', true)->orderBy('nama_posko')->pluck('nama_posko', 'nama_posko')->all(),
            ];

            if ($tab === 'vegetasi') {
                $report = $vegetation->report($filters, $page, self::PER_PAGE);

                return $base + ['vegetation' => $report, 'total' => $report['rows_total'], 'pageRows' => $report['rows'],
                    'penyulangOptions' => array_combine(array_keys($report['by_penyulang']), array_keys($report['by_penyulang']))];
            }

            $map = SectionPoskoMap::load();
            $simulated = ApkukDataQuality::simulatedMap();
            $rows = (new ApkukDataQuality)->classify($candidates->evaluate(), $map, $simulated);
            $penyulang = array_values(array_unique(array_filter(array_column($rows, 'penyulang_canonical'))));
            sort($penyulang);
            $base += ['summary' => ApkukDataQuality::summarize($rows), 'penyulangOptions' => array_combine($penyulang, $penyulang) ?: []];

            if ($tab === 'mapping') {
                $shift = $shifts->instanceAt($observedAt);

                return $base + ['simulation' => $simulation->run($rows, $simulated, $shift['operational_date'], $shift['code']), 'total' => 0, 'pageRows' => []];
            }

            $filtered = ApkukDataQuality::filter($rows, $filters);

            return $base + ['total' => count($filtered), 'pageRows' => array_slice($filtered, ($page - 1) * self::PER_PAGE, self::PER_PAGE)];
        });

        $paginator = new LengthAwarePaginator($data['pageRows'], $data['total'], self::PER_PAGE, $page, [
            'path' => $request->url(),
            'query' => array_filter(['tab' => $tab] + $filters, fn ($v) => $v !== ''),
        ]);

        return view('admin.data-quality.index', $data + [
            'tab' => $tab,
            'tabs' => self::TABS,
            'filters' => $filters,
            'paginator' => $paginator,
            'classOptions' => $tab === 'vegetasi' ? VegetationDataQuality::LOCATION_CLASSES : ApkukDataQuality::CLASSES,
            'issueOptions' => $this->issueOptions(),
        ]);
    }

    /** @return array<string, string> */
    private function issueOptions(): array
    {
        $options = ApkukDataQuality::ANOMALY_LABELS;
        foreach (SectionPoskoMap::LABELS as $reason => $label) {
            $options[$reason] = 'Mapping: '.$label;
        }
        foreach (ApkukCandidateService::LABELS as $issue => $label) {
            $options[$issue] ??= $label;
        }

        return $options;
    }

    private function text(Request $request, string $key): string
    {
        $value = $request->query($key);

        return is_string($value) ? mb_substr(trim($value), 0, 100) : '';
    }

    /** @param  array<int, string>  $allowed */
    private function choice(Request $request, string $key, array $allowed): ?string
    {
        $value = $request->query($key);

        return is_string($value) && in_array($value, $allowed, true) ? $value : null;
    }
}
