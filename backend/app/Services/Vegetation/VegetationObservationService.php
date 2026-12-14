<?php

namespace App\Services\Vegetation;

use App\Models\VegetationObservation;
use App\Support\FeatureSchemaUnavailable;
use App\Support\InspectionRowSchema;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Pencatatan observasi vegetasi internal (WP-05), append-only per ID POHON.
 *
 * - Identitas = ID POHON stabil (bukan id baris staging).
 * - Jarak: nilai mentah disimpan bersama satuan eksplisit (M/CM) yang dipilih petugas; tidak ada
 *   konversi, tidak ada ambang jarak aman, tidak ada laju pertumbuhan atau tanggal bahaya.
 * - Kondisi sebelumnya disalin ke previous_snapshot: observasi internal terakhir, atau bila belum
 *   ada, baris SPS mentah apa adanya. Raw SPS tidak pernah diubah.
 * - Pemanggil wajib berada di dalam transaksi bisnis (laporan WO / kunjungan inspeksi).
 */
final class VegetationObservationService
{
    public const ID_POHON_MAX_LENGTH = 64;

    /** Snapshot SPS dibatasi agar ID POHON ganda di staging tidak membengkakkan baris. */
    private const SPS_SNAPSHOT_ROWS = 5;

    /** Kolom audit staging yang tidak termasuk kondisi pohon. */
    private const SPS_SKIP = ['id', 'source_sync_run_id', 'created_at', 'updated_at', 'imported_at'];

    /**
     * Normalisasi + validasi field vegetasi dari klien. Mengembalikan null bila tidak ada field
     * vegetasi sama sekali (klien lama), agar kiriman lama tetap diterima tanpa perubahan.
     *
     * @param  array<string, mixed>  $input  kunci: id_pohon, condition_note, distance_value, distance_unit
     * @return array{id_pohon: ?string, condition_note: ?string, distance_raw: ?string, distance_value: ?string, distance_unit: ?string}|null
     */
    public static function normalize(array $input, string $errorPrefix = 'vegetation'): ?array
    {
        $idPohon = trim((string) ($input['id_pohon'] ?? ''));
        $note = trim((string) ($input['condition_note'] ?? ''));
        $rawDistance = trim((string) ($input['distance_value'] ?? ''));
        $unit = mb_strtoupper(trim((string) ($input['distance_unit'] ?? '')));

        if ($idPohon === '' && $note === '' && $rawDistance === '' && $unit === '') {
            return null;
        }
        if (mb_strlen($idPohon) > self::ID_POHON_MAX_LENGTH) {
            throw ValidationException::withMessages(["{$errorPrefix}_id_pohon" => 'ID POHON terlalu panjang.']);
        }
        if (($rawDistance === '') !== ($unit === '')) {
            throw ValidationException::withMessages(["{$errorPrefix}_distance_unit" => 'Jarak ukur wajib disertai satuan (M atau CM), dan satuan hanya diisi bila ada jarak.']);
        }
        $value = null;
        if ($rawDistance !== '') {
            if (! in_array($unit, VegetationObservation::UNITS, true)) {
                throw ValidationException::withMessages(["{$errorPrefix}_distance_unit" => 'Satuan jarak harus M atau CM.']);
            }
            $normalized = str_replace(',', '.', $rawDistance);
            if (! preg_match('/^\d{1,6}(\.\d{1,3})?$/', $normalized)) {
                throw ValidationException::withMessages(["{$errorPrefix}_distance_value" => 'Jarak ukur harus angka positif (maksimal 3 desimal).']);
            }
            $value = $normalized;
        }

        return [
            'id_pohon' => $idPohon === '' ? null : $idPohon,
            'condition_note' => $note === '' ? null : mb_substr($note, 0, 2000),
            'distance_raw' => $rawDistance === '' ? null : mb_substr($rawDistance, 0, 32),
            'distance_value' => $value,
            'distance_unit' => $rawDistance === '' ? null : $unit,
        ];
    }

    /**
     * @param  array{id_pohon: string, condition_note: ?string, distance_raw: ?string, distance_value: ?string, distance_unit: ?string}  $fields
     * @param  array<string, mixed>  $links  source, work_order_id, work_order_report_id, inspection_id, inspection_finding_id, field_team_id, recorded_by_user_id, action_type, latitude, longitude
     */
    public function record(array $fields, array $links, CarbonInterface $observedAt): VegetationObservation
    {
        self::assertAvailable();

        $idPohon = (string) $fields['id_pohon'];
        // Serialisasi per ID POHON agar rantai previous_observation_id tidak bercabang (PostgreSQL).
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::select('select pg_advisory_xact_lock(?, hashtext(?))', [210_005, $idPohon]);
        }

        $previous = VegetationObservation::query()->where('id_pohon', $idPohon)
            ->orderByDesc('observed_at')->orderByDesc('created_at')->orderByDesc('id')->first();

        return VegetationObservation::create([
            'id_pohon' => $idPohon,
            'observed_at' => $observedAt,
            'condition_note' => $fields['condition_note'],
            'distance_raw' => $fields['distance_raw'],
            'distance_value' => $fields['distance_value'],
            'distance_unit' => $fields['distance_unit'],
            'previous_observation_id' => $previous?->getKey(),
            'previous_snapshot' => $previous !== null ? self::internalSnapshot($previous) : self::spsSnapshot($idPohon),
        ] + array_intersect_key($links, array_flip([
            'source', 'work_order_id', 'work_order_report_id', 'inspection_id', 'inspection_finding_id',
            'field_team_id', 'recorded_by_user_id', 'action_type', 'latitude', 'longitude',
        ])));
    }

    /**
     * Dipanggil SEBELUM menyimpan apa pun bila klien mengirim field vegetasi: tanpa skema WP-05
     * kiriman ditolak 503 (dapat dikirim ulang), bukan diterima sambil membuang data vegetasi.
     */
    public static function assertAvailable(): void
    {
        if (! InspectionRowSchema::ready()) {
            throw new FeatureSchemaUnavailable(
                'Server belum siap mencatat data vegetasi. Simpan kiriman ini dan kirim ulang nanti dengan client_request_id yang sama.',
                'VEGETATION_SCHEMA_UNAVAILABLE',
            );
        }
    }

    /** @return array<string, mixed> */
    private static function internalSnapshot(VegetationObservation $previous): array
    {
        return [
            'origin' => 'INTERNAL',
            'observation_id' => $previous->getKey(),
            'source' => $previous->source,
            'observed_at' => $previous->observed_at?->toIso8601String(),
            'action_type' => $previous->action_type,
            'condition_note' => $previous->condition_note,
            'distance_raw' => $previous->distance_raw,
            'distance_value' => $previous->distance_value,
            'distance_unit' => $previous->distance_unit,
        ];
    }

    /** Baris SPS mentah apa adanya (tanpa tafsir satuan/DT8/kondisi). @return array<string, mixed> */
    private static function spsSnapshot(string $idPohon): array
    {
        $rows = DB::table('vegetasi_source_rows')->where('id_pohon_raw', $idPohon)
            ->orderBy('id')->limit(self::SPS_SNAPSHOT_ROWS)->get();

        return [
            'origin' => $rows->isEmpty() ? 'NONE' : 'SPS_RAW',
            'note' => 'Nilai SPS disalin apa adanya; satuan dan makna kolom belum dikonfirmasi PLN.',
            'rows' => $rows->map(fn (object $row) => array_diff_key((array) $row, array_flip(self::SPS_SKIP)) + ['staging_id' => $row->id])->all(),
        ];
    }
}
