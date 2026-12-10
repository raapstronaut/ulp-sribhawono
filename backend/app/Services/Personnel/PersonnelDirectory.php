<?php

namespace App\Services\Personnel;

use Illuminate\Support\Facades\DB;

/**
 * Read-only lookup of the operational master (field_personnel, field_teams,
 * poskos, account links). Four queries, independent of the source size.
 */
final class PersonnelDirectory
{
    /**
     * @param  array<int, array<string, mixed>>  $personnel  id, field_team_id, personnel_code, name, is_active
     * @param  array<int, array<string, mixed>>  $teams  id, code, name, role, posko_id, is_active
     * @param  array<int, array<string, mixed>>  $poskos  id, kode_posko, nama_posko, is_active
     * @param  array<int, string>  $personnelWithAccount  field_personnel ids linked to a login account
     */
    public function __construct(
        public readonly array $personnel,
        public readonly array $teams,
        public readonly array $poskos,
        public readonly array $personnelWithAccount = [],
    ) {}

    public static function load(): self
    {
        $rows = fn (string $table, array $columns) => DB::table($table)->orderBy('id')->get($columns)
            ->map(fn ($row) => (array) $row)->all();

        return new self(
            $rows('field_personnel', ['id', 'field_team_id', 'personnel_code', 'name', 'is_active']),
            $rows('field_teams', ['id', 'code', 'name', 'role', 'posko_id', 'is_active']),
            $rows('poskos', ['id', 'kode_posko', 'nama_posko', 'is_active']),
            DB::table('users')->whereNotNull('field_personnel_id')->pluck('field_personnel_id')->map(fn ($id) => (string) $id)->all(),
        );
    }
}
