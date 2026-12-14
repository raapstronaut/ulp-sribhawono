<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * WP-07 — kemandirian data (SPS/AppSheet menjadi sumber historis/transisi).
 *
 * Aditif:
 * - poskos/penyulangs.managed_internally (default false): baris yang sudah dikelola TL tidak
 *   ditimpa sinkronisasi topologi transisi (nama, status aktif, relasi POSKO).
 * - section_alias_decisions: keputusan eksplisit TL atas alias Section (setujui/tolak), append-only,
 *   dengan snapshot dampak. Tidak ada keputusan yang dibuat oleh migration.
 * - vegetation_trees: identitas pohon internal (ID POHON stabil) yang dikelola TL tanpa mengubah
 *   data SPS mentah.
 *
 * Tanpa backfill. Rollback: down() menghapus tabel/kolom baru; keputusan alias dan identitas pohon
 * internal ikut hilang.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('poskos', function (Blueprint $table): void {
            $table->boolean('managed_internally')->default(false);
        });
        Schema::table('penyulangs', function (Blueprint $table): void {
            $table->boolean('managed_internally')->default(false);
        });

        Schema::create('section_alias_decisions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('penyulang', 120);
            $table->string('alias', 255);
            $table->string('canonical', 255);
            $table->string('decision', 16); // APPROVED | REJECTED | REVOKED
            $table->string('reference', 255);
            $table->text('note')->nullable();
            $table->json('impact')->nullable();
            $table->foreignId('decided_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->nullable();

            $table->index(['penyulang', 'alias', 'created_at']);
        });

        Schema::create('vegetation_trees', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('id_pohon', 64)->unique();
            $table->foreignUuid('penyulang_id')->nullable()->constrained('penyulangs')->restrictOnDelete();
            $table->string('label')->nullable();
            $table->string('no_tiang_terdekat', 64)->nullable();
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->string('origin', 16); // INTERNAL | SPS_REF
            $table->boolean('is_active')->default(true);
            $table->text('note')->nullable();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['penyulang_id', 'is_active']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vegetation_trees');
        Schema::dropIfExists('section_alias_decisions');
        Schema::table('penyulangs', function (Blueprint $table): void {
            $table->dropColumn('managed_internally');
        });
        Schema::table('poskos', function (Blueprint $table): void {
            $table->dropColumn('managed_internally');
        });
    }
};
