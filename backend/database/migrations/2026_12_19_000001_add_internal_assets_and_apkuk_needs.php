<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * WP-07 lanjutan (aditif): registri aset jaringan internal dan kebutuhan APKUK yang dicatat TL
 * tanpa SPS. Tabel sinkronisasi (`keypoints`, `asset_source_rows`, `apkuks`) tidak disentuh.
 * Tidak ada backfill.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('network_assets', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('asset_type', 16);
            $table->string('asset_code', 100);
            $table->foreignUuid('penyulang_id')->constrained('penyulangs')->restrictOnDelete();
            $table->string('name')->nullable();
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            // Provenance: INTERNAL (dicatat TL) atau SPS_REF (kode yang sama ada di data sinkronisasi).
            $table->string('origin', 16);
            $table->string('source_table', 32)->nullable();
            $table->string('source_ref', 100)->nullable();
            $table->string('reference')->nullable();
            $table->text('note')->nullable();
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['asset_type', 'asset_code']);
            $table->index(['penyulang_id', 'asset_type', 'is_active']);
        });

        Schema::create('apkuk_internal_needs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('penyulang_id')->constrained('penyulangs')->restrictOnDelete();
            $table->string('no_tiang', 100);
            $table->foreignUuid('network_asset_id')->nullable()->constrained('network_assets')->restrictOnDelete();
            $table->unsignedSmallInteger('quantity');
            $table->text('reason');
            $table->string('reference')->nullable();
            $table->string('section_name')->nullable();
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->string('status', 16)->default('TERBUKA');
            $table->foreignUuid('follow_up_work_order_id')->nullable()->constrained('work_orders')->restrictOnDelete();
            // Laporan SPS lama tiang yang sama yang digantikan kebutuhan ini (jejak, bukan tautan FK).
            $table->json('superseded_legacy')->nullable();
            $table->text('cancel_reason')->nullable();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['penyulang_id', 'no_tiang', 'status']);
            $table->unique('follow_up_work_order_id');
        });

        Schema::table('work_order_apkuk_targets', function (Blueprint $table) {
            $table->foreignUuid('apkuk_internal_need_id')->nullable()->constrained('apkuk_internal_needs')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('work_order_apkuk_targets', function (Blueprint $table) {
            $table->dropConstrainedForeignId('apkuk_internal_need_id');
        });
        Schema::dropIfExists('apkuk_internal_needs');
        Schema::dropIfExists('network_assets');
    }
};
