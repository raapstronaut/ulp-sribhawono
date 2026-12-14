<?php

namespace App\Services\MasterData;

use App\Models\AuditLog;
use App\Models\NetworkAsset;
use App\Models\Penyulang;
use App\Models\Posko;
use App\Models\User;
use App\Models\VegetationTree;
use App\Services\Audit\AuditLogger;
use App\Support\DataIndependenceSchema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * WP-07 — master yang dikelola TL tanpa SPS: POSKO, penyulang (+ relasi POSKO), identitas pohon.
 *
 * - Identitas stabil: kode/ID POHON tidak dapat diganti setelah dipakai riwayat; nonaktifkan dan
 *   buat data baru bila perlu.
 * - Data yang punya riwayat (WO, laporan, gangguan, observasi, relasi) tidak dapat dihapus;
 *   hanya dinonaktifkan. Hapus permanen hanya untuk entri tanpa riwayat.
 * - Setiap perubahan material tercatat di Audit Log (sebelum/sesudah + alasan).
 * - Baris yang disentuh TL ditandai managed_internally sehingga sinkronisasi topologi transisi
 *   tidak menimpanya.
 * - Tidak ada atribut teknis yang dikarang: hanya kolom yang sudah ada di master.
 */
class InternalMasterDataService
{
    public function __construct(private readonly AuditLogger $audit) {}

    /** @param array{kode_posko: string, nama_posko: string, is_active?: bool} $data */
    public function savePosko(User $admin, ?Posko $posko, array $data, ?string $reason): Posko
    {
        DataIndependenceSchema::assertAvailable();
        $kode = mb_strtoupper(trim($data['kode_posko']));
        $nama = trim($data['nama_posko']);
        $this->assertCode($kode, 'kode_posko');
        if (Posko::query()->where('kode_posko', $kode)->when($posko, fn ($q) => $q->whereKeyNot($posko->getKey()))->exists()) {
            throw ValidationException::withMessages(['kode_posko' => 'Kode POSKO sudah dipakai.']);
        }
        if ($posko !== null && $posko->kode_posko !== $kode && $this->poskoInUse($posko)) {
            throw ValidationException::withMessages(['kode_posko' => 'Kode POSKO yang sudah punya riwayat tidak dapat diganti.']);
        }

        return DB::transaction(fn () => $this->persist($admin, $posko ?? new Posko, [
            'kode_posko' => $kode,
            'nama_posko' => $nama,
            'is_active' => (bool) ($data['is_active'] ?? true),
            'managed_internally' => true,
        ], 'posko', fn (Posko $p) => $p->kode_posko.' · '.$p->nama_posko, $reason));
    }

    /** @param array{kode_penyulang: string, nama_penyulang: string, gardu_induk?: ?string, is_active?: bool, posko_ids?: array<int, string>} $data */
    public function savePenyulang(User $admin, ?Penyulang $penyulang, array $data, ?string $reason): Penyulang
    {
        DataIndependenceSchema::assertAvailable();
        $kode = mb_strtoupper(trim($data['kode_penyulang']));
        $this->assertCode($kode, 'kode_penyulang');
        if (Penyulang::query()->where('kode_penyulang', $kode)->when($penyulang, fn ($q) => $q->whereKeyNot($penyulang->getKey()))->exists()) {
            throw ValidationException::withMessages(['kode_penyulang' => 'Kode penyulang sudah dipakai.']);
        }
        if ($penyulang !== null && $penyulang->kode_penyulang !== $kode && $this->penyulangInUse($penyulang)) {
            throw ValidationException::withMessages(['kode_penyulang' => 'Kode penyulang yang sudah punya riwayat tidak dapat diganti.']);
        }
        $poskoIds = array_values(array_unique(array_filter((array) ($data['posko_ids'] ?? []))));
        if (count($poskoIds) !== Posko::query()->whereKey($poskoIds)->count()) {
            throw ValidationException::withMessages(['posko_ids' => 'POSKO tidak ditemukan.']);
        }

        return DB::transaction(function () use ($admin, $penyulang, $data, $kode, $poskoIds, $reason): Penyulang {
            $beforePoskos = $penyulang?->poskos()->pluck('poskos.id')->sort()->values()->all() ?? [];
            $model = $this->persist($admin, $penyulang ?? new Penyulang, [
                'kode_penyulang' => $kode,
                'nama_penyulang' => trim($data['nama_penyulang']),
                'gardu_induk' => filled($data['gardu_induk'] ?? null) ? trim((string) $data['gardu_induk']) : null,
                'is_active' => (bool) ($data['is_active'] ?? true),
                'managed_internally' => true,
            ], 'penyulang', fn (Penyulang $p) => $p->kode_penyulang.' · '.$p->nama_penyulang, $reason);
            sort($poskoIds);
            if ($poskoIds !== $beforePoskos) {
                $model->poskos()->sync($poskoIds);
                $this->audit->record('penyulang', $model->getKey(), $model->kode_penyulang, AuditLog::ACTION_UPDATED, ['posko_ids' => $beforePoskos], ['posko_ids' => $poskoIds], $admin, $reason ?: 'Relasi POSKO diubah');
            }

            return $model;
        });
    }

    /** @param array{id_pohon: string, penyulang_id?: ?string, label?: ?string, no_tiang_terdekat?: ?string, latitude?: mixed, longitude?: mixed, is_active?: bool, note?: ?string} $data */
    public function saveTree(User $admin, ?VegetationTree $tree, array $data, ?string $reason): VegetationTree
    {
        DataIndependenceSchema::assertAvailable();
        $id = trim($data['id_pohon']);
        if ($id === '' || mb_strlen($id) > 64) {
            throw ValidationException::withMessages(['id_pohon' => 'ID POHON wajib, maksimal 64 karakter.']);
        }
        if (VegetationTree::query()->where('id_pohon', $id)->when($tree, fn ($q) => $q->whereKeyNot($tree->getKey()))->exists()) {
            throw ValidationException::withMessages(['id_pohon' => 'ID POHON sudah terdaftar.']);
        }
        if ($tree !== null && $tree->id_pohon !== $id && $this->treeInUse($tree->id_pohon)) {
            throw ValidationException::withMessages(['id_pohon' => 'ID POHON yang sudah punya observasi/WO tidak dapat diganti.']);
        }
        $penyulangId = filled($data['penyulang_id'] ?? null) ? $data['penyulang_id'] : null;
        if ($penyulangId !== null && ! Penyulang::query()->whereKey($penyulangId)->exists()) {
            throw ValidationException::withMessages(['penyulang_id' => 'Penyulang tidak ditemukan.']);
        }
        $lat = $data['latitude'] ?? null;
        $lng = $data['longitude'] ?? null;
        if (filled($lat) xor filled($lng)) {
            throw ValidationException::withMessages(['latitude' => 'Koordinat harus berpasangan.']);
        }
        $origin = $tree?->origin ?? (DB::table('vegetasi_source_rows')->where('id_pohon_raw', $id)->exists() ? VegetationTree::ORIGIN_SPS_REF : VegetationTree::ORIGIN_INTERNAL);

        return DB::transaction(fn () => $this->persist($admin, $tree ?? new VegetationTree, [
            'id_pohon' => $id,
            'penyulang_id' => $penyulangId,
            'label' => filled($data['label'] ?? null) ? trim((string) $data['label']) : null,
            'no_tiang_terdekat' => filled($data['no_tiang_terdekat'] ?? null) ? trim((string) $data['no_tiang_terdekat']) : null,
            'latitude' => filled($lat) ? $lat : null,
            'longitude' => filled($lng) ? $lng : null,
            'origin' => $origin,
            'is_active' => (bool) ($data['is_active'] ?? true),
            'note' => filled($data['note'] ?? null) ? trim((string) $data['note']) : null,
            'created_by_user_id' => $tree?->created_by_user_id ?? $admin->getKey(),
        ], 'vegetation_tree', fn (VegetationTree $t) => $t->id_pohon, $reason));
    }

    /** Hapus permanen hanya bila tanpa riwayat; selain itu nonaktifkan. */
    public function delete(User $admin, Model $model, string $reason): void
    {
        DataIndependenceSchema::assertAvailable();
        $reason = trim($reason);
        if (mb_strlen($reason) < 5) {
            throw ValidationException::withMessages(['reason' => 'Alasan penghapusan wajib diisi (minimal 5 karakter).']);
        }
        [$entity, $label, $inUse] = match (true) {
            $model instanceof Posko => ['posko', $model->kode_posko, $this->poskoInUse($model)],
            $model instanceof Penyulang => ['penyulang', $model->kode_penyulang, $this->penyulangInUse($model)],
            $model instanceof VegetationTree => ['vegetation_tree', $model->id_pohon, $this->treeInUse($model->id_pohon)],
            $model instanceof NetworkAsset => ['network_asset', $model->asset_type.' '.$model->asset_code, app(NetworkAssetService::class)->inUse($model)],
            default => throw new \InvalidArgumentException('Jenis data tidak dikenal.'),
        };
        if ($inUse) {
            throw ValidationException::withMessages(['delete' => 'Data sudah punya riwayat (WO, laporan, gangguan, observasi, atau relasi). Nonaktifkan sebagai gantinya.']);
        }
        DB::transaction(function () use ($admin, $model, $entity, $label, $reason): void {
            $before = $model->getOriginal();
            $id = $model->getKey();
            $model->delete();
            $this->audit->record($entity, $id, $label, AuditLog::ACTION_DELETED, $before, null, $admin, $reason);
        });
    }

    public function poskoInUse(Posko $posko): bool
    {
        $id = $posko->getKey();

        return $this->any([
            ['field_teams', 'posko_id', $id],
            ['work_orders', 'posko_id', $id],
            ['posko_penyulang', 'posko_id', $id],
            ['pasila_sessions', 'posko_id', $id],
            ['p0_items', 'posko_id', $id],
            ['incident_reports', 'posko_id', $id],
            ['apkuk_shift_allocations', 'posko_id', $id],
        ]);
    }

    public function penyulangInUse(Penyulang $penyulang): bool
    {
        $id = $penyulang->getKey();

        return $this->any([
            ['work_orders', 'penyulang_id', $id],
            ['inspections', 'penyulang_id', $id],
            ['posko_penyulang', 'penyulang_id', $id],
            ['p0_items', 'penyulang_id', $id],
            ['incident_reports', 'penyulang_id', $id],
            ['vegetation_trees', 'penyulang_id', $id],
        ]);
    }

    public function treeInUse(string $idPohon): bool
    {
        return $this->any([
            ['vegetation_observations', 'id_pohon', $idPohon],
            ['work_order_location_targets', 'target_key', 'POHON:'.$idPohon],
        ]);
    }

    /** @param array<int, array{0: string, 1: string, 2: mixed}> $checks */
    private function any(array $checks): bool
    {
        foreach ($checks as [$table, $column, $value]) {
            if (Schema::hasTable($table) && Schema::hasColumn($table, $column) && DB::table($table)->where($column, $value)->exists()) {
                return true;
            }
        }

        return false;
    }

    private function assertCode(string $code, string $field): void
    {
        if ($code === '' || mb_strlen($code) > 50 || ! preg_match('/^[A-Z0-9_\-\. ]+$/u', $code)) {
            throw ValidationException::withMessages([$field => 'Kode wajib, maksimal 50 karakter (huruf, angka, spasi, _ - .).']);
        }
    }

    /**
     * @template T of Model
     *
     * @param  T  $model
     * @param  array<string, mixed>  $attributes
     * @param  callable(T): string  $label
     * @return T
     */
    public function persist(User $admin, Model $model, array $attributes, string $entity, callable $label, ?string $reason): Model
    {
        $creating = ! $model->exists;
        $original = $creating ? [] : $model->getOriginal();
        $model->forceFill($attributes);
        if (! $creating && ! $model->isDirty()) {
            return $model;
        }
        $activeChanged = ! $creating && $model->isDirty('is_active');
        $model->save();

        if ($creating) {
            $this->audit->record($entity, $model->getKey(), $label($model), AuditLog::ACTION_CREATED, null, $attributes, $admin, $reason);
        } else {
            $changes = $model->getChanges();
            unset($changes['updated_at']);
            $action = $activeChanged && count(array_diff_key($changes, ['managed_internally' => 1])) === 1
                ? ($model->getAttribute('is_active') ? AuditLog::ACTION_ACTIVATED : AuditLog::ACTION_DEACTIVATED)
                : AuditLog::ACTION_UPDATED;
            $this->audit->record($entity, $model->getKey(), $label($model), $action, array_intersect_key($original, $changes), $changes, $admin, $reason);
        }

        return $model;
    }
}
