<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Raw JTM segment snapshot.
 * ID JTM identifies a network, not a unique segment.
 */
final class JtmSourceRow extends Model
{
    protected $fillable = [
        'no_raw',
        'id_jtm_raw',
        'penyulang_raw',
        'id_awal_raw',
        'nama_awal_raw',
        'latitude_awal_raw',
        'longitude_awal_raw',
        'id_akhir_raw',
        'nama_akhir_raw',
        'latitude_akhir_raw',
        'longitude_akhir_raw',
        'jenis_jaringan_raw',
        'jenis_penghantar_raw',
        'panjang_jenis_penghantar_raw',
        'jarak_raw',
        'file_penyulang_raw',
        'baris_excel_raw',
        'tanggal_snapshot_raw',
        'source_row_number',
        'imported_at',
    ];

    protected function casts(): array
    {
        return [
            'source_row_number' => 'integer',
            'imported_at' => 'datetime',
        ];
    }
}
