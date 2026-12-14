<?php

namespace App\Services\MasterData;

use App\Models\NetworkAsset;
use App\Models\Penyulang;
use App\Models\User;
use App\Support\InternalAssetSchema;
use App\Support\OperationalArea;
use App\Support\PenyulangName;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * Registri aset jaringan internal (tiang, gardu, keypoint) yang dikelola TL Teknik.
 *
 * - Identitas stabil: (jenis, kode) unik; jenis dan kode tidak dapat diganti setelah dipakai
 *   WO/kebutuhan APKUK. Data yang dipakai hanya dapat dinonaktifkan.
 * - Provenance: bila kode yang sama ada di data sinkronisasi (ASSET_RAW untuk tiang/gardu,
 *   KEYPOINT untuk recloser/LBSM/FCO), aset dicatat SPS_REF + referensi barisnya. Penyulang
 *   sumber harus cocok; perbedaan dianggap konflik identitas, bukan diselesaikan diam-diam.
 *   Data sinkronisasi tidak pernah diubah.
 * - Tidak ada atribut teknis yang dikarang.
 */
class NetworkAssetService
{
    public function __construct(private readonly InternalMasterDataService $master) {}

    /** @param array{asset_type: string, asset_code: string, penyulang_id: string, name?: ?string, latitude?: mixed, longitude?: mixed, reference?: ?string, note?: ?string, is_active?: bool} $data */
    public function save(User $admin, ?NetworkAsset $asset, array $data, ?string $reason): NetworkAsset
    {
        InternalAssetSchema::assertAvailable();
        $type = mb_strtoupper(trim((string) $data['asset_type']));
        if (! array_key_exists($type, NetworkAsset::TYPES)) {
            throw ValidationException::withMessages(['asset_type' => 'Jenis aset tidak dikenal.']);
        }
        $code = self::normalizeCode((string) $data['asset_code']);
        if ($code === '' || mb_strlen($code) > 100) {
            throw ValidationException::withMessages(['asset_code' => 'Kode aset wajib, maksimal 100 karakter.']);
        }
        if (NetworkAsset::query()->where('asset_type', $type)->where('asset_code', $code)->when($asset, fn ($q) => $q->whereKeyNot($asset->getKey()))->exists()) {
            throw ValidationException::withMessages(['asset_code' => 'Aset dengan jenis dan kode ini sudah terdaftar.']);
        }
        if ($asset !== null && ($asset->asset_code !== $code || $asset->asset_type !== $type) && $this->inUse($asset)) {
            throw ValidationException::withMessages(['asset_code' => 'Jenis/kode aset yang sudah dipakai WO atau kebutuhan APKUK tidak dapat diganti. Nonaktifkan dan buat aset baru.']);
        }
        $penyulang = Penyulang::query()->whereKey($data['penyulang_id'] ?? null)->first();
        if ($penyulang === null) {
            throw ValidationException::withMessages(['penyulang_id' => 'Penyulang tidak ditemukan.']);
        }
        if ($asset !== null && $asset->penyulang_id !== $penyulang->getKey() && $this->inUse($asset)) {
            throw ValidationException::withMessages(['penyulang_id' => 'Penyulang aset yang sudah dipakai tidak dapat dipindah.']);
        }
        [$lat, $lng] = $this->coordinates($data['latitude'] ?? null, $data['longitude'] ?? null);
        [$origin, $sourceTable, $sourceRef] = $this->provenance($type, $code, $penyulang);

        return DB::transaction(fn () => $this->master->persist($admin, $asset ?? new NetworkAsset, [
            'asset_type' => $type,
            'asset_code' => $code,
            'penyulang_id' => $penyulang->getKey(),
            'name' => filled($data['name'] ?? null) ? trim((string) $data['name']) : null,
            'latitude' => $lat,
            'longitude' => $lng,
            'origin' => $origin,
            'source_table' => $sourceTable,
            'source_ref' => $sourceRef,
            'reference' => filled($data['reference'] ?? null) ? trim((string) $data['reference']) : null,
            'note' => filled($data['note'] ?? null) ? trim((string) $data['note']) : null,
            'is_active' => (bool) ($data['is_active'] ?? true),
            'created_by_user_id' => $asset?->created_by_user_id ?? $admin->getKey(),
        ], 'network_asset', fn (NetworkAsset $a) => $a->asset_type.' '.$a->asset_code, $reason));
    }

    public function inUse(NetworkAsset $asset): bool
    {
        if (DB::table('work_order_location_targets')->whereIn('target_key', array_unique([$asset->targetKey(), 'ASET:'.$asset->asset_type.':'.$asset->asset_code]))->exists()) {
            return true;
        }

        return Schema::hasTable('apkuk_internal_needs') && DB::table('apkuk_internal_needs')->where('network_asset_id', $asset->getKey())->exists();
    }

    public static function normalizeCode(string $code): string
    {
        return mb_strtoupper(preg_replace('/\s+/u', ' ', trim($code)) ?? '');
    }

    /** @return array{0: string, 1: ?string, 2: ?string} */
    private function provenance(string $type, string $code, Penyulang $penyulang): array
    {
        $names = PenyulangName::sourceNames($penyulang);
        if (in_array($type, NetworkAsset::KEYPOINT_TYPES, true)) {
            $rows = DB::table('keypoints')->whereRaw('upper(trim(jenis)) = ?', [$type])->whereRaw('upper(trim(nama)) = ?', [$code])->get(['id', 'penyulang']);
            $table = 'keypoints';
        } else {
            $rows = Schema::hasTable('asset_source_rows')
                ? DB::table('asset_source_rows')->whereRaw('upper(trim(jenis_aset_raw)) = ?', [$type])->whereRaw('upper(trim(id_aset_raw)) = ?', [$code])->get(['id', 'penyulang_raw as penyulang'])
                : collect();
            $table = 'asset_source_rows';
        }
        if ($rows->isEmpty()) {
            return [NetworkAsset::ORIGIN_INTERNAL, null, null];
        }
        if ($rows->count() > 1) {
            throw ValidationException::withMessages(['asset_code' => "Kode ini muncul {$rows->count()} kali di data sinkronisasi ({$table}); identitas ambigu, tidak dapat dirujuk."]);
        }
        $row = $rows->first();
        if (! in_array(PenyulangName::normalize($row->penyulang), $names, true)) {
            throw ValidationException::withMessages(['penyulang_id' => "Kode ini ada di data sinkronisasi dengan penyulang '{$row->penyulang}'. Konflik identitas: periksa kembali penyulang atau kode."]);
        }

        return [NetworkAsset::ORIGIN_SPS_REF, $table, (string) $row->id];
    }

    /** @return array{0: ?string, 1: ?string} */
    private function coordinates(mixed $lat, mixed $lng): array
    {
        if (! filled($lat) && ! filled($lng)) {
            return [null, null];
        }
        if (! filled($lat) || ! filled($lng) || ! is_numeric($lat) || ! is_numeric($lng)) {
            throw ValidationException::withMessages(['latitude' => 'Koordinat harus berpasangan dan berupa angka.']);
        }
        if (($issue = OperationalArea::issue((float) $lat, (float) $lng)) !== null) {
            throw ValidationException::withMessages(['latitude' => 'Koordinat tidak sah: '.OperationalArea::ISSUE_LABELS[$issue].'.']);
        }

        return [(string) $lat, (string) $lng];
    }
}
