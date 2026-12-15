<?php

namespace App\Support;

use App\Models\WorkOrder;

/**
 * Satu sumber navigasi Web Admin (desktop + mobile).
 * POSKO hanya satu item di sidebar; WO APKUK / PASILA / P0 / Kuota Shift
 * adalah subhalaman melalui tab di masing-masing halaman POSKO.
 */
final class AdminNavigation
{
    /** @return array<int, array<string, mixed>> */
    public static function sections(): array
    {
        return [
            [
                'label' => null,
                'items' => [
                    [
                        'label' => 'Dashboard',
                        'route' => 'admin.dashboard',
                        'active' => 'admin.dashboard',
                        'svg' => ['M4 6a2 2 0 012-2h2a2 2 0 012 2v2a2 2 0 01-2 2H6a2 2 0 01-2-2V6zm10 0a2 2 0 012-2h2a2 2 0 012 2v2a2 2 0 01-2 2h-2a2 2 0 01-2-2V6zM4 16a2 2 0 012-2h2a2 2 0 012 2v2a2 2 0 01-2 2H6a2 2 0 01-2-2v-2zm10 0a2 2 0 012-2h2a2 2 0 012 2v2a2 2 0 01-2 2h-2a2 2 0 01-2-2V6z'],
                    ],
                ],
            ],
            [
                'label' => 'Pekerjaan',
                'items' => [
                    [
                        'label' => 'POSKO',
                        'route' => 'admin.work-orders.index',
                        'active' => self::workOrderActiveRoutes(WorkOrder::TEAM_POSKO),
                        'related_routes' => ['admin.pasila.index', 'admin.p0.index', 'admin.shift-quota.index'],
                        'icon' => 'PO',
                    ],
                    ['label' => 'ROW', 'route' => 'admin.row.index', 'active' => self::workOrderActiveRoutes(WorkOrder::TEAM_ROW, 'admin.row.*', 'admin.vegetation-observations.*'), 'icon' => 'RW'],
                    ['label' => 'HARSUS', 'route' => 'admin.harsus.index', 'active' => self::workOrderActiveRoutes(WorkOrder::TEAM_HARSUS, 'admin.harsus.*'), 'icon' => 'HS'],
                    ['label' => 'INSPEKSI', 'route' => 'admin.inspeksi.index', 'active' => ['admin.inspeksi.index', 'admin.inspeksi.create', 'admin.inspeksi.show', 'admin.inspeksi.findings.*', 'admin.inspeksi.candidates'], 'icon' => 'IN'],
                    ['label' => 'Antrean Temuan ACC', 'route' => 'admin.inspeksi.queue', 'active' => 'admin.inspeksi.queue', 'icon' => 'AT'],
                    ['label' => 'Laporan Gangguan', 'route' => 'admin.incidents.index', 'active' => 'admin.incidents.*', 'icon' => 'GG'],
                ],
            ],
            [
                'label' => 'Data',
                'items' => [
                    ['label' => 'APKUK — Data Sumber', 'route' => 'admin.apkuk.index', 'active' => 'admin.apkuk.*', 'icon' => 'AP'],
                    ['label' => 'Master Data', 'route' => 'admin.master-data.index', 'active' => 'admin.master-data.*', 'icon' => 'MD'],
                    ['label' => 'Data Internal', 'route' => 'admin.internal-data.index', 'active' => 'admin.internal-data.*', 'icon' => 'DI'],
                    ['label' => 'Katalog Aset (Sumber)', 'route' => 'admin.aset.index', 'active' => 'admin.aset.*', 'icon' => 'AS'],
                    ['label' => 'Rekonsiliasi APKUK', 'route' => 'admin.apkuk-reconciliation.index', 'active' => 'admin.apkuk-reconciliation.*', 'icon' => 'RK'],
                    ['label' => 'Kualitas Data', 'route' => 'admin.data-quality.index', 'active' => 'admin.data-quality.*', 'icon' => 'KD'],
                ],
            ],
            [
                'label' => 'Kontrol',
                'items' => [
                    ['label' => 'Peta Jaringan', 'route' => 'admin.maps.index', 'active' => 'admin.maps.*', 'icon' => 'PJ'],
                    ['label' => 'Review & Validasi', 'route' => 'admin.reviews.index', 'active' => 'admin.reviews.*', 'icon' => 'RV'],
                    ['label' => 'Special Case', 'route' => 'admin.special-case.index', 'active' => 'admin.special-case.*', 'icon' => 'SC'],
                    // Read-only priority & distribution preview; shown only when its flag is on (otherwise the route is 404).
                    ...(self::priorityPreviewEnabled()
                        ? [['label' => 'Prioritas & Distribusi WO', 'route' => 'admin.priority-work-orders.index', 'active' => 'admin.priority-work-orders.*', 'icon' => 'PD']]
                        : []),
                ],
            ],
            [
                'label' => 'Analitik',
                'items' => [
                    ['label' => 'Analitik', 'route' => 'admin.analytics.index', 'active' => 'admin.analytics.*', 'icon' => 'AN'],
                    ['label' => 'Intelligence Engine', 'route' => 'admin.intelligence.index', 'active' => 'admin.intelligence.*', 'icon' => 'IE'],
                ],
            ],
            [
                'label' => 'Pengaturan & Admin',
                'items' => [
                    ['label' => 'User & Hak Akses', 'route' => 'admin.users.index', 'active' => 'admin.users.*', 'icon' => 'UA'],
                    ['label' => 'Audit Log', 'route' => 'admin.audit-logs.index', 'active' => 'admin.audit-logs.*', 'icon' => 'AL'],
                    ['label' => 'Rekonsiliasi Kiriman', 'route' => 'admin.submission-reconciliation.index', 'active' => 'admin.submission-reconciliation.*', 'icon' => 'RK'],
                    [
                        'label' => 'Pengaturan Akun',
                        'route' => 'admin.account.edit',
                        'active' => 'admin.account.*',
                        'svg' => [
                            'M10.325 4.317c.426-1.756 2.924-1.756 3.35 0a1.724 1.724 0 002.573 1.066c1.543-.94 3.31.826 2.37 2.37a1.724 1.724 0 001.065 2.572c1.756.426 1.756 2.924 0 3.35a1.724 1.724 0 00-1.066 2.573c.94 1.543-.826 3.31-2.37 2.37a1.724 1.724 0 00-2.572 1.065c-.426 1.756-2.924 1.756-3.35 0a1.724 1.724 0 00-2.573-1.066c-1.543.94-3.31-.826-2.37-2.37a1.724 1.724 0 00-1.065-2.572c-1.756-.426-1.756-2.924 0-3.35a1.724 1.724 0 001.066-2.573c-.94-1.543.826-3.31 2.37-2.37.996.608 2.296.07 2.572-1.065z',
                            'M15 12a3 3 0 11-6 0 3 3 0 016 0z',
                        ],
                    ],
                ],
            ],
        ];
    }

    private static function priorityPreviewEnabled(): bool
    {
        // Unit tests may build the menu without a booted application.
        return app()->bound('config') && (bool) config('ml.web_admin.priority_preview', false);
    }

    /** @return array<int, string> */
    public static function routeNames(): array
    {
        return collect(self::sections())
            ->flatMap(fn (array $section): array => $section['items'])
            ->flatMap(fn (array $item): array => array_merge([$item['route']], $item['related_routes'] ?? []))
            ->unique()
            ->values()
            ->all();
    }

    /** @return array<int, string> */
    private static function workOrderActiveRoutes(string $team, string ...$base): array
    {
        $routes = $base;
        if ($team === WorkOrder::TEAM_POSKO) {
            $routes = array_merge($routes, ['admin.work-orders.index', 'admin.work-orders.create', 'admin.pasila.*', 'admin.p0.*', 'admin.shift-quota.*']);
        }
        // Form WO manual ROW/HARSUS memakai route generik {team}/create; aktifkan menu tim yang sesuai.
        if (self::boundTeamParameter() === strtolower($team)) {
            $routes[] = 'admin.team-work-orders.*';
        }

        // Detail/edit WO memakai route generik. Resolusi aktif harus mengikuti WO
        // yang sudah di-bind, bukan mengaktifkan POSKO untuk semua detail.
        if (self::boundWorkOrderTeam() === $team) {
            $routes = array_merge($routes, ['admin.work-orders.show', 'admin.work-orders.edit']);
        }

        return $routes;
    }

    private static function boundTeamParameter(): ?string
    {
        if (! app()->bound('request') || request()->route() === null) {
            return null;
        }
        $team = request()->route('team');

        return is_string($team) ? strtolower($team) : null;
    }

    private static function boundWorkOrderTeam(): ?string
    {
        if (! app()->bound('request')) {
            return null;
        }

        $workOrder = request()->route('workOrder');

        return $workOrder instanceof WorkOrder ? $workOrder->team_type : null;
    }
}
