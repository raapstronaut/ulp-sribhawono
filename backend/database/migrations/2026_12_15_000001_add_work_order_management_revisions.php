<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * WP-04 Admin Work Order Management (aditif, tanpa backfill):
 * - revisi target WO (ganti target sebelum dikerjakan) dengan snapshot target lama;
 * - siklus kerja WO (buka kembali WO selesai) dengan riwayat penyelesaian sebelumnya;
 * - versi laporan append-only (koreksi laporan oleh TL Teknik);
 * - penanda urutan prioritas terakhir untuk WO yang targetnya diganti.
 *
 * Baris lama otomatis bernilai revisi 1 / siklus 1 lewat default kolom.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('work_orders', function (Blueprint $table): void {
            $table->unsignedInteger('target_revision')->default(1);
            $table->unsignedInteger('work_cycle')->default(1);
            $table->timestamp('priority_requeued_at')->nullable();
            $table->timestamp('reopened_at')->nullable();
        });

        Schema::create('work_order_target_revisions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('work_order_id')->constrained('work_orders')->restrictOnDelete();
            // Nomor revisi target yang berlaku SETELAH perubahan ini (revisi awal = 1).
            $table->unsignedInteger('revision');
            $table->string('target_kind', 16); // APKUK | LOCATION
            $table->json('previous_target');
            $table->json('new_target');
            $table->text('reason');
            $table->foreignId('changed_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamps();

            $table->unique(['work_order_id', 'revision']);
        });

        Schema::create('work_order_reopens', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('work_order_id')->constrained('work_orders')->restrictOnDelete();
            // Siklus kerja yang dibuka oleh peristiwa ini (siklus awal = 1).
            $table->unsignedInteger('work_cycle');
            $table->string('previous_status', 32);
            $table->timestamp('previous_started_at')->nullable();
            $table->timestamp('previous_completed_at')->nullable();
            $table->date('previous_work_date')->nullable();
            $table->string('previous_shift_code', 8)->nullable();
            $table->timestamp('previous_due_at')->nullable();
            $table->unsignedInteger('previous_installed_quantity')->nullable();
            $table->date('work_date');
            $table->string('shift_code', 8)->nullable();
            $table->timestamp('scheduled_start_at')->nullable();
            $table->timestamp('due_at')->nullable();
            $table->text('reason');
            $table->foreignId('reopened_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamps();

            $table->unique(['work_order_id', 'work_cycle']);
        });

        Schema::table('work_order_reports', function (Blueprint $table): void {
            $table->unsignedInteger('work_cycle')->default(1);
            $table->unsignedInteger('target_revision')->default(1);
            $table->unsignedInteger('report_revision')->default(1);
            $table->foreignUuid('supersedes_report_id')->nullable()->unique()->constrained('work_order_reports')->restrictOnDelete();
            $table->foreignUuid('superseded_by_report_id')->nullable()->constrained('work_order_reports')->restrictOnDelete();
            $table->timestamp('superseded_at')->nullable();
            $table->text('correction_reason')->nullable();
            $table->foreignId('corrected_by_user_id')->nullable()->constrained('users')->restrictOnDelete();

            $table->index(['work_order_id', 'work_cycle']);
        });
    }

    public function down(): void
    {
        Schema::table('work_order_reports', function (Blueprint $table): void {
            $table->dropIndex(['work_order_id', 'work_cycle']);
            $table->dropUnique(['supersedes_report_id']);
            $table->dropConstrainedForeignId('corrected_by_user_id');
            $table->dropConstrainedForeignId('superseded_by_report_id');
            $table->dropConstrainedForeignId('supersedes_report_id');
            $table->dropColumn(['work_cycle', 'target_revision', 'report_revision', 'superseded_at', 'correction_reason']);
        });
        Schema::dropIfExists('work_order_reopens');
        Schema::dropIfExists('work_order_target_revisions');
        Schema::table('work_orders', function (Blueprint $table): void {
            $table->dropColumn(['target_revision', 'work_cycle', 'priority_requeued_at', 'reopened_at']);
        });
    }
};
