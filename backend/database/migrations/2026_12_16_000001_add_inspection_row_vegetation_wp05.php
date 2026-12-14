<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * WP-05 (aditif): audit run generator ROW harian, alokasi kuota per tim ROW per hari (klaim
 * idempoten), dan observasi vegetasi internal append-only per ID POHON. Tidak mengubah tabel
 * existing, tidak menyalin/menimpa data SPS, tidak ada backfill.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('row_generation_runs', function (Blueprint $table): void {
            $table->id();
            $table->date('operational_date');
            $table->string('mode', 16);      // PREVIEW | GENERATE
            $table->string('status', 16);    // COMPLETED | EMPTY | ALREADY_DONE | REFUSED | NOT_YET | CUTOFF | FAILED
            $table->string('trigger', 16);   // CLI | SCHEDULER | ADMIN_WEB
            $table->string('strategy', 64);
            $table->string('strategy_version', 16);
            $table->string('app_environment', 32)->nullable();
            $table->foreignId('triggered_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->json('summary')->nullable();
            $table->json('held')->nullable();
            $table->text('message')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
            $table->index(['operational_date', 'mode']);
        });

        Schema::create('row_daily_allocations', function (Blueprint $table): void {
            $table->id();
            $table->date('operational_date');
            $table->foreignUuid('field_team_id')->constrained('field_teams')->restrictOnDelete();
            $table->foreignId('generation_run_id')->constrained('row_generation_runs')->restrictOnDelete();
            $table->unsignedSmallInteger('target_count');
            $table->unsignedSmallInteger('system_existing_count');
            $table->unsignedSmallInteger('manual_count');
            $table->unsignedSmallInteger('generated_count');
            $table->unsignedSmallInteger('shortfall_count');
            $table->json('created_work_order_ids')->nullable();
            $table->timestamp('generated_at');
            $table->timestamps();
            // Klaim unik: eksekusi ulang/paralel generator untuk tim + hari yang sama ditolak.
            $table->unique(['operational_date', 'field_team_id']);
        });

        Schema::create('vegetation_observations', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('id_pohon', 64);
            $table->string('source', 24); // INSPEKSI | ROW_LAPORAN
            $table->foreignUuid('work_order_id')->nullable()->constrained('work_orders')->restrictOnDelete();
            $table->foreignUuid('work_order_report_id')->nullable()->unique()->constrained('work_order_reports')->restrictOnDelete();
            $table->foreignUuid('inspection_id')->nullable()->constrained('inspections')->restrictOnDelete();
            $table->foreignUuid('inspection_finding_id')->nullable()->unique()->constrained('inspection_findings')->restrictOnDelete();
            $table->foreignUuid('field_team_id')->nullable()->constrained('field_teams')->restrictOnDelete();
            $table->foreignId('recorded_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('observed_at');
            $table->string('action_type', 16)->nullable(); // RABAS | PANGKAS | TEBANG, hanya dari jenis WO
            $table->text('condition_note')->nullable();
            // Nilai ukur mentah + satuan eksplisit; tidak ada konversi dari data legacy.
            $table->string('distance_raw', 32)->nullable();
            $table->decimal('distance_value', 10, 3)->nullable();
            $table->string('distance_unit', 4)->nullable(); // M | CM
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->uuid('previous_observation_id')->nullable();
            // Snapshot kondisi sebelumnya (observasi internal terakhir, atau baris SPS mentah apa adanya).
            $table->json('previous_snapshot')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->index(['id_pohon', 'observed_at']);
        });

        // FK ke tabel sendiri dipasang setelah primary key ada (PostgreSQL menolak FK sebelum PK).
        Schema::table('vegetation_observations', function (Blueprint $table): void {
            $table->foreign('previous_observation_id')->references('id')->on('vegetation_observations')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vegetation_observations');
        Schema::dropIfExists('row_daily_allocations');
        Schema::dropIfExists('row_generation_runs');
    }
};
