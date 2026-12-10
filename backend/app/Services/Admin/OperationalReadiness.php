<?php

namespace App\Services\Admin;

use App\Models\FieldTeam;
use App\Models\ReferenceCode;

/**
 * Read-only checklist of the CONFIGURATION prerequisites that block field workflows when missing
 * (reference codes per role scope, team accounts with a matching role, active personnel, PASILA
 * opener). A complete checklist is not evidence that a workflow works end to end; the dashboard
 * says so explicitly.
 */
final class OperationalReadiness
{
    public const FIELD_ROLES = ['POSKO', 'ROW', 'HARSUS', 'INSPEKSI'];

    /**
     * Roles whose transactions validate each category (same role argument the services pass to
     * ReferenceCode::isValid): reschedule/escalation use the WO team type; INSPEKSI findings use
     * INSPEKSI; PASILA findings use POSKO.
     */
    public const CATEGORY_ROLES = [
        ReferenceCode::CATEGORY_RESCHEDULE_REASON => ['POSKO', 'ROW', 'HARSUS'],
        ReferenceCode::CATEGORY_ESCALATION_REASON => ['POSKO', 'ROW', 'HARSUS'],
        ReferenceCode::CATEGORY_INSPECTION_FINDING => ['INSPEKSI'],
        ReferenceCode::CATEGORY_PASILA_FINDING => ['POSKO'],
    ];

    private const IMPACT = [
        ReferenceCode::CATEGORY_RESCHEDULE_REASON => 'Reschedule WO tidak dapat diajukan oleh tim tanpa kode.',
        ReferenceCode::CATEGORY_ESCALATION_REASON => 'Limpahan WO tidak dapat diajukan oleh tim tanpa kode.',
        ReferenceCode::CATEGORY_INSPECTION_FINDING => 'Temuan INSPEKSI tidak dapat dicatat (kunjungan tanpa temuan tetap bisa).',
        ReferenceCode::CATEGORY_PASILA_FINDING => 'Temuan PASILA tidak dapat dicatat (laporan nihil tetap bisa).',
    ];

    /** @return array{state: string, config_complete: bool, items: array<int, array{key: string, label: string, ok: bool, detail: string, impact: string, url: ?string}>} */
    public function check(): array
    {
        $items = [];

        foreach (self::CATEGORY_ROLES as $category => $roles) {
            $counts = [];
            foreach ($roles as $role) {
                // Same scope the validators use: active, role_scope null or equal to the role.
                $counts[$role] = ReferenceCode::query()->activeFor($category, $role)->count();
            }
            $missing = array_keys(array_filter($counts, fn (int $n) => $n === 0));
            $items[] = [
                'key' => 'codes.'.$category,
                'label' => 'Kode referensi: '.(ReferenceCode::CATEGORIES[$category] ?? $category),
                'ok' => $missing === [],
                'detail' => collect($counts)->map(fn (int $n, string $role) => "{$role} {$n}")->implode(' · ').' kode aktif',
                'impact' => self::IMPACT[$category].($missing !== [] ? ' Tanpa kode: '.implode(', ', $missing).'.' : ''),
                'url' => route('admin.master-data.index'),
            ];
        }

        $teams = FieldTeam::query()->where('is_active', true)->whereIn('role', self::FIELD_ROLES)
            ->withCount([
                'personnel as active_personnel_count' => fn ($q) => $q->where('is_active', true),
                // Only accounts whose role matches the team role can work for the team.
                'users as matching_account_count' => fn ($q) => $q->where('is_active', true)->whereColumn('users.role', 'field_teams.role'),
            ])->get(['id', 'role']);
        foreach (self::FIELD_ROLES as $role) {
            $roleTeams = $teams->where('role', $role);
            $withAccount = $roleTeams->where('matching_account_count', '>', 0)->count();
            $withoutPersonnel = $roleTeams->where('active_personnel_count', 0)->count();
            $items[] = [
                'key' => 'accounts.'.$role,
                'label' => "Akun login tim {$role}",
                'ok' => $roleTeams->isNotEmpty() && $withAccount === $roleTeams->count() && $withoutPersonnel === 0,
                'detail' => "{$withAccount}/{$roleTeams->count()} tim punya akun aktif ber-role {$role}".($withoutPersonnel > 0 ? " · {$withoutPersonnel} tim tanpa petugas aktif" : ''),
                'impact' => "Tim {$role} tanpa akun yang sesuai tidak dapat login ke aplikasi lapangan.",
                'url' => route('admin.users.index'),
            ];
        }

        $full = (bool) config('pasila.opener.enabled', false);
        $manual = (bool) config('pasila.opener.manual_enabled', false);
        $items[] = [
            'key' => 'pasila.opener',
            'label' => 'Pembuka sesi PASILA (tombol Admin)',
            'ok' => $full || $manual,
            'detail' => $full ? 'Aktif (termasuk jalur scheduler bila schedule:run berjalan)' : ($manual ? 'Aktif manual Admin saja (scheduler tidak terdaftar)' : 'Nonaktif'),
            'impact' => 'Sesi PASILA shift berjalan tidak dapat dibuka, sehingga temuan PASILA dan P0 dari PASILA belum tersedia.',
            'url' => route('admin.pasila.index'),
        ];

        $complete = collect($items)->every(fn (array $item) => $item['ok']);

        return [
            // Header badge only: "partial" while any prerequisite is missing. Never a workflow verdict.
            'state' => $complete ? 'live' : 'partial',
            'config_complete' => $complete,
            'items' => $items,
        ];
    }
}
