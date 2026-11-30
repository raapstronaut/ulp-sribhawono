<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('jtm_source_rows', function (Blueprint $table): void {
            $table->id();

            foreach ([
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
            ] as $column) {
                $table->text($column)->nullable();
            }

            $table->unsignedInteger('source_row_number')->unique();
            $table->timestamp('imported_at')->nullable();
            $table->timestamps();

            $table->index('id_jtm_raw');
            $table->index('penyulang_raw');
            $table->index('id_awal_raw');
            $table->index('id_akhir_raw');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('jtm_source_rows');
    }
};
