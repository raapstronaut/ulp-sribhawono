<?php

namespace App\Services\Topology;

use App\Models\MasterPoskoSourceRow;
use App\Models\Posko;
use App\Models\PoskoExternalIdentifier;
use App\Support\PoskoIdentity;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class PoskoIdentityReconciler
{
    private const POSTGRES_LOCK_KEY = 861_724_031;

    public function __construct(private readonly MasterPoskoSnapshot $snapshot) {}

    /** @return array{success: bool, mode: string, message: string, changes: list<string>, errors: list<string>} */
    public function dryRun(): array
    {
        return $this->inspect(false);
    }

    /** @return array{success: bool, mode: string, message: string, changes: list<string>, errors: list<string>} */
    public function apply(): array
    {
        try {
            return DB::transaction(function (): array {
                if (DB::getDriverName() === 'pgsql') {
                    DB::select('SELECT pg_advisory_xact_lock(?)', [self::POSTGRES_LOCK_KEY]);
                }

                // Row locks supplement the PostgreSQL transaction advisory lock and serialize
                // updates against callers that cooperate through the same tables.
                Posko::query()->lockForUpdate()->get();
                PoskoExternalIdentifier::query()->lockForUpdate()->get();

                $plan = $this->inspect(true);
                if (! $plan['success']) {
                    return $plan;
                }

                $snapshot = $this->validatedSnapshot();
                if ($plan['mode'] === 'BOOTSTRAP') {
                    foreach (PoskoIdentity::DEFINITIONS as $definition) {
                        Posko::query()->create([
                            'kode_posko' => $definition['legacy_code'],
                            'nama_posko' => $definition['legacy_name'],
                            'is_active' => true,
                        ]);
                    }
                }

                $poskos = Posko::query()->get()->keyBy('kode_posko');
                foreach ($snapshot['rows'] as $code => $row) {
                    $definition = PoskoIdentity::DEFINITIONS[$code];
                    $posko = $poskos->get($definition['legacy_code']);
                    PoskoExternalIdentifier::query()->updateOrCreate(
                        ['source_system' => PoskoIdentity::SOURCE_SYSTEM, 'external_code' => $code],
                        [
                            'posko_id' => $posko->id,
                            'external_name' => $row['external_name'],
                            'normalized_name' => PoskoIdentity::normalize($row['external_name']),
                            'status_raw' => $row['status_raw'],
                            'source_row_number' => $row['source_row_number'],
                        ]
                    );
                }

                return [
                    'success' => true,
                    'mode' => $plan['mode'],
                    'message' => 'Rekonsiliasi identitas Posko diterapkan secara atomik.',
                    'changes' => $plan['changes'],
                    'errors' => [],
                ];
            }, 3);
        } catch (\Throwable $e) {
            return [
                'success' => false,
                'mode' => 'CONFLICT',
                'message' => 'Rekonsiliasi dibatalkan; transaksi di-rollback.',
                'changes' => [],
                'errors' => [$e->getMessage()],
            ];
        }
    }

    /**
     * @return array{success: bool, mode: string, message: string, changes: list<string>, errors: list<string>}
     */
    private function inspect(bool $insideApply): array
    {
        if (! Schema::hasTable('master_posko_source_rows') || ! Schema::hasTable('posko_external_identifiers')) {
            return $this->failure('Schema V2C.1 belum tersedia.');
        }

        $snapshot = $this->validatedSnapshot();
        if (! $snapshot['valid']) {
            return $this->failure('Snapshot MASTER_POSKO ditolak.', $snapshot['errors']);
        }

        $poskos = Posko::query()->orderBy('kode_posko')->get();
        if ($poskos->isEmpty()) {
            $mode = 'BOOTSTRAP';
        } elseif ($poskos->count() === count(PoskoIdentity::DEFINITIONS)) {
            $mode = 'PRESERVE_EXISTING';
            $byCode = $poskos->keyBy('kode_posko');
            $errors = [];
            foreach (PoskoIdentity::DEFINITIONS as $definition) {
                $posko = $byCode->get($definition['legacy_code']);
                if ($posko === null) {
                    $errors[] = 'Posko internal hilang: '.$definition['legacy_code'].'.';
                } elseif (PoskoIdentity::normalize($posko->nama_posko) !== $definition['legacy_name']) {
                    $errors[] = "Identitas internal {$definition['legacy_code']} ambigu: nama {$posko->nama_posko}.";
                }
            }
            if ($errors !== []) {
                return $this->failure('Master Posko parsial, ekstra, atau ambigu; tidak ada penulisan.', $errors);
            }
        } else {
            return $this->failure('Master Posko parsial atau memiliki baris ekstra; tidak ada penulisan.', [
                'Ditemukan '.$poskos->count().' Posko internal; diharapkan 0 atau tepat 6 Posko resmi.',
            ]);
        }

        $expectedIds = $poskos->keyBy('kode_posko');
        $existingMappings = PoskoExternalIdentifier::query()
            ->where('source_system', PoskoIdentity::SOURCE_SYSTEM)
            ->get();
        $errors = [];
        foreach ($existingMappings as $mapping) {
            $definition = PoskoIdentity::DEFINITIONS[$mapping->external_code] ?? null;
            if ($definition === null) {
                $errors[] = "External code existing {$mapping->external_code} tidak disetujui.";

                continue;
            }
            $expected = $expectedIds->get($definition['legacy_code']);
            if ($expected !== null && (string) $mapping->posko_id !== (string) $expected->id) {
                $errors[] = "{$mapping->external_code} sudah menunjuk UUID berbeda; remap otomatis ditolak.";
            }
            $otherForPosko = $existingMappings->first(fn ($item) => (string) $item->posko_id === (string) $mapping->posko_id && $item->external_code !== $mapping->external_code);
            if ($otherForPosko !== null) {
                $errors[] = "UUID {$mapping->posko_id} memiliki external code konflik {$mapping->external_code}/{$otherForPosko->external_code}.";
            }
        }
        if ($errors !== []) {
            return $this->failure('Konflik external identifier; tidak ada penulisan.', $errors);
        }

        $changes = [];
        if ($mode === 'BOOTSTRAP') {
            $changes[] = 'Buat enam Posko internal dengan kode legacy resmi dan UUID baru.';
        } else {
            $changes[] = 'Pertahankan enam UUID, kode, nama, dan is_active Posko existing.';
        }
        foreach (array_keys(PoskoIdentity::DEFINITIONS) as $code) {
            $mapping = $existingMappings->firstWhere('external_code', $code);
            $definition = PoskoIdentity::DEFINITIONS[$code];
            $target = $expectedIds->get($definition['legacy_code']);
            if ($mapping === null) {
                $changes[] = $target === null
                    ? "Tambah mapping {$code} -> {$definition['legacy_code']} (UUID dibuat saat bootstrap)."
                    : "Tambah mapping {$code} -> UUID {$target->id}.";

                continue;
            }

            $row = $snapshot['rows'][$code];
            $metadataChanged = $mapping->external_name !== $row['external_name']
                || $mapping->normalized_name !== PoskoIdentity::normalize($row['external_name'])
                || $mapping->status_raw !== $row['status_raw']
                || $mapping->source_row_number !== $row['source_row_number'];
            $changes[] = $metadataChanged
                ? "Perbarui metadata {$code}; UUID tetap {$mapping->posko_id}."
                : "Tidak berubah: {$code} -> UUID {$mapping->posko_id}.";
        }

        return [
            'success' => true,
            'mode' => $mode,
            'message' => $insideApply ? 'Rencana tervalidasi di dalam transaksi.' : 'DRY-RUN read-only; tidak ada penulisan.',
            'changes' => $changes,
            'errors' => [],
        ];
    }

    /** @return array{valid: bool, errors: list<string>, rows: array} */
    private function validatedSnapshot(): array
    {
        return $this->snapshot->validate(MasterPoskoSourceRow::query()->orderBy('source_row_number')->orderBy('id')->get());
    }

    /** @param list<string> $errors */
    private function failure(string $message, array $errors = []): array
    {
        return ['success' => false, 'mode' => 'CONFLICT', 'message' => $message, 'changes' => [], 'errors' => $errors];
    }
}
