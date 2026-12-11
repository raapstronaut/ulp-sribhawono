<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Riwayat eksekusi gangguan:sync dan keypoint:sync (termasuk dry-run), pola yang sama dengan
        // apkuk_sync_runs. Hanya metadata eksekusi: tidak ada isi baris sumber, kredensial, URL
        // database, atau pesan exception mentah (alasan gagal disaring SyncErrorSanitizer).
        Schema::create('source_sync_runs', function (Blueprint $table): void {
            $table->id();
            $table->string('source', 16)->comment('GANGGUAN | KEYPOINT');
            $table->string('mode', 16)->comment('APPLY | DRY_RUN');
            $table->string('status', 16)->index()->comment('STARTED | SUCCESS | FAILED | DRY_RUN; STARTED lama = status akhir tidak diketahui');
            $table->string('failure_stage', 32)->nullable()->comment('CONFIG | SOURCE_READ | SOURCE_VALIDATION | SNAPSHOT_GUARD | PREVIEW_BINDING | AUDIT | DATABASE');
            $table->string('failure_reason', 500)->nullable()->comment('Sudah disaring; tanpa kredensial, token, URL database, atau path');
            $table->string('source_fingerprint', 64)->nullable()->comment('SHA-256 isi sumber ternormalisasi');
            $table->string('preview_fingerprint', 64)->nullable()->comment('SHA-256 sumber + selisih + keadaan tujuan + kebijakan; ditampilkan dry-run');
            $table->string('approved_preview', 64)->nullable()->comment('Fingerprint preview yang disetujui operator untuk eksekusi ini');
            $table->json('counts')->nullable()->comment('valid, tidak valid, baru, berubah, klasifikasi, identitas hilang/ambigu, dampak pekerjaan');
            $table->timestamp('source_observed_at')->nullable()->comment('Waktu sumber selesai dibaca (bukan waktu sumber diubah)');
            $table->timestamp('started_at');
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
            $table->index(['source', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('source_sync_runs');
    }
};
