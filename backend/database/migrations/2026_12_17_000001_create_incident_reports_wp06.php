<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * WP-06 — Laporan gangguan internal (POSKO) tanpa SPS/AppSheet.
 *
 * Aditif: tiga tabel baru, tanpa mengubah `gangguans` (riwayat SPS, diisi sinkronisasi upsert)
 * dan tanpa backfill. Laporan internal sengaja TIDAK disimpan di `gangguans`: sinkronisasi SPS
 * membandingkan seluruh isi tabel itu dengan sumber, dan dataset ML membacanya sebagai label.
 * Pembaca gabungan (IncidentReader) menyatukan keduanya tanpa hitung ganda.
 *
 * Rollback: down() menghapus tiga tabel baru beserta isinya (laporan internal ikut hilang);
 * jalankan hanya sebelum ada data operasional.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('incident_reports', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('code', 40)->unique();
            $table->string('source', 16)->default('INTERNAL');
            $table->string('entry_channel', 16); // MOBILE | ADMIN
            $table->foreignUuid('posko_id')->constrained('poskos')->restrictOnDelete();
            $table->foreignUuid('field_team_id')->nullable()->constrained('field_teams')->nullOnDelete();
            $table->foreignUuid('penyulang_id')->constrained('penyulangs')->restrictOnDelete();
            $table->string('section_name')->nullable();
            $table->string('section_source', 16)->nullable(); // TL | KEYPOINT
            $table->string('no_tiang', 64)->nullable();
            $table->foreignId('keypoint_id')->nullable()->constrained('keypoints')->restrictOnDelete();
            $table->string('asset_label')->nullable();
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->decimal('gps_accuracy_m', 10, 2)->nullable();
            $table->timestamp('occurred_at');
            $table->timestamp('recovered_at')->nullable();
            $table->string('recovery_status', 16); // BELUM_PULIH | PULIH
            $table->string('cause_code', 64)->nullable();
            $table->text('cause_note')->nullable();
            $table->text('description');
            $table->text('actions_taken')->nullable();
            $table->string('apkt_number', 64)->nullable();
            $table->string('validation_status', 24)->default('MENUNGGU');
            $table->text('validation_note')->nullable();
            $table->foreignId('validated_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('validated_at')->nullable();
            $table->string('linked_gangguan_id', 100)->nullable();
            $table->foreignUuid('follow_up_work_order_id')->nullable()->constrained('work_orders')->nullOnDelete();
            $table->foreignId('reported_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('client_request_id', 64)->nullable()->unique();
            $table->timestamp('received_at');
            $table->timestamps();

            $table->index(['posko_id', 'occurred_at']);
            $table->index(['penyulang_id', 'occurred_at']);
            $table->index(['validation_status', 'occurred_at']);
            $table->index('apkt_number');
            $table->index('linked_gangguan_id');
        });

        Schema::create('incident_report_events', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('incident_report_id')->constrained('incident_reports')->restrictOnDelete();
            $table->string('event_type', 32);
            $table->foreignId('actor_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUuid('actor_team_id')->nullable()->constrained('field_teams')->nullOnDelete();
            $table->text('note')->nullable();
            $table->json('before')->nullable();
            $table->json('after')->nullable();
            $table->string('client_request_id', 64)->nullable()->unique();
            $table->timestamp('created_at')->nullable();

            $table->index(['incident_report_id', 'created_at']);
        });

        Schema::create('incident_report_media', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('incident_report_id')->constrained('incident_reports')->restrictOnDelete();
            $table->foreignUuid('incident_report_event_id')->nullable()->constrained('incident_report_events')->restrictOnDelete();
            $table->string('photo_type', 16); // KEJADIAN | PEMULIHAN | KOREKSI
            $table->string('capture_source', 16);
            $table->string('disk', 32);
            $table->string('storage_path', 512)->unique();
            $table->string('sha256', 64)->nullable();
            $table->string('mime_type', 100)->nullable();
            $table->unsignedBigInteger('size_bytes')->nullable();
            $table->foreignId('uploaded_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('uploaded_at')->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index('incident_report_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('incident_report_media');
        Schema::dropIfExists('incident_report_events');
        Schema::dropIfExists('incident_reports');
    }
};
