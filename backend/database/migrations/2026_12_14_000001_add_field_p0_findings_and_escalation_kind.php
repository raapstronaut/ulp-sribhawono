<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * WP-03 — P0 lapangan, temuan lapangan POSKO, dan klasifikasi limpahan. Aditif.
 *
 * - p0_items.pasila_session_id menjadi nullable: P0 lapangan dari WO harian tidak memiliki sesi
 *   PASILA (tidak boleh ada sesi fiktif). Baris lama tetap memiliki sesi. Kolom baru mencatat
 *   sumber WO harian, tim, hari operasional/shift, waktu kejadian, titik, dan client_request_id.
 *   workflow_version NULL = P0 legacy (usulan SYSTEM / manual Admin dari sesi PASILA).
 * - field_findings: temuan lapangan POSKO (P0 tidak tuntas) yang divalidasi TL Teknik dan
 *   ditindaklanjuti ke POSKO/ROW/HARSUS. Satu temuan per P0 (p0_item_id unik).
 * - work_order_media.field_finding_id: bukti parsial yang dikirim saat konversi P0 → temuan;
 *   media tetap milik WO P0 asal (histori tidak dipindahkan).
 * - work_escalations.escalation_kind: UTAMA | INDEPENDEN; NULL = limpahan legacy (tidak ditebak).
 *   Titik temuan independen (opsional) dicatat pada limpahan itu.
 *
 * Rollback: down() menghapus kolom/tabel baru. Bila sudah ada P0 lapangan tanpa sesi PASILA,
 * temuan lapangan, atau limpahan berklasifikasi, rollback MENGHILANGKAN provenance tersebut dan
 * gagal pada NOT NULL pasila_session_id; jangan rollback setelah fitur dipakai tanpa ekspor.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('field_findings', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('code', 80)->unique();
            $table->string('kind', 32); // P0_TIDAK_TUNTAS
            $table->foreignUuid('p0_item_id')->nullable()->unique()->constrained('p0_items')->restrictOnDelete();
            $table->foreignUuid('source_work_order_id')->nullable()->constrained('work_orders')->restrictOnDelete();
            $table->foreignUuid('origin_work_order_id')->nullable()->constrained('work_orders')->restrictOnDelete();
            $table->foreignUuid('pasila_session_id')->nullable()->constrained('pasila_sessions')->restrictOnDelete();
            $table->foreignUuid('posko_id')->constrained('poskos')->restrictOnDelete();
            $table->foreignUuid('field_team_id')->nullable()->constrained('field_teams')->restrictOnDelete();
            $table->foreignUuid('penyulang_id')->nullable()->constrained('penyulangs')->restrictOnDelete();
            $table->string('section_name')->nullable();
            $table->date('operational_date');
            $table->string('shift_code', 1);
            $table->timestamp('occurred_at');
            $table->text('reason');
            $table->text('notes')->nullable();
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->string('asset_label')->nullable();
            $table->json('target_snapshot')->nullable();
            $table->string('validation_status', 24); // MENUNGGU_VALIDASI | DISETUJUI | DITOLAK
            $table->foreignId('validated_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('validated_at')->nullable();
            $table->text('validation_note')->nullable();
            $table->string('follow_up_team_type', 24)->nullable();
            $table->foreignUuid('follow_up_work_order_id')->nullable()->unique()->constrained('work_orders')->restrictOnDelete();
            $table->string('client_request_id', 64)->nullable()->unique();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamps();

            $table->index(['validation_status', 'created_at']);
            $table->index(['posko_id', 'operational_date', 'shift_code']);
        });

        Schema::table('p0_items', function (Blueprint $table): void {
            $table->uuid('pasila_session_id')->nullable()->change();
            $table->string('workflow_version', 16)->nullable(); // NULL = legacy | FIELD_V1
            $table->foreignUuid('source_work_order_id')->nullable()->constrained('work_orders')->restrictOnDelete();
            $table->foreignUuid('field_team_id')->nullable()->constrained('field_teams')->restrictOnDelete();
            // P0 tindak lanjut POSKO yang diterbitkan Admin dari temuan lapangan (bukan P0 yang dikonversi;
            // P0 yang dikonversi ditunjuk oleh field_findings.p0_item_id).
            $table->foreignUuid('field_finding_id')->nullable()->constrained('field_findings')->restrictOnDelete();
            $table->date('operational_date')->nullable();
            $table->string('shift_code', 1)->nullable();
            $table->timestamp('occurred_at')->nullable();
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->string('asset_label')->nullable();
            $table->string('client_request_id', 64)->nullable()->unique();

            $table->index(['posko_id', 'operational_date', 'shift_code']);
            $table->index('source_work_order_id');
        });

        Schema::table('work_order_media', function (Blueprint $table): void {
            $table->foreignUuid('field_finding_id')->nullable()->constrained('field_findings')->restrictOnDelete();
            $table->index('field_finding_id');
        });

        Schema::table('work_escalations', function (Blueprint $table): void {
            $table->string('escalation_kind', 16)->nullable(); // UTAMA | INDEPENDEN; NULL = legacy
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->string('asset_label')->nullable();
            $table->index(['source_work_order_id', 'escalation_kind', 'status']);
        });
    }

    public function down(): void
    {
        Schema::table('work_escalations', function (Blueprint $table): void {
            $table->dropIndex(['source_work_order_id', 'escalation_kind', 'status']);
            $table->dropColumn(['escalation_kind', 'latitude', 'longitude', 'asset_label']);
        });

        Schema::table('work_order_media', function (Blueprint $table): void {
            $table->dropForeign(['field_finding_id']);
            $table->dropIndex(['field_finding_id']);
            $table->dropColumn('field_finding_id');
        });

        Schema::table('p0_items', function (Blueprint $table): void {
            $table->dropForeign(['source_work_order_id']);
            $table->dropForeign(['field_team_id']);
            $table->dropForeign(['field_finding_id']);
            $table->dropUnique(['client_request_id']);
            $table->dropIndex(['posko_id', 'operational_date', 'shift_code']);
            $table->dropIndex(['source_work_order_id']);
            $table->dropColumn(['workflow_version', 'source_work_order_id', 'field_team_id', 'field_finding_id', 'operational_date',
                'shift_code', 'occurred_at', 'latitude', 'longitude', 'asset_label', 'client_request_id']);
        });

        Schema::dropIfExists('field_findings');

        Schema::table('p0_items', function (Blueprint $table): void {
            $table->uuid('pasila_session_id')->nullable(false)->change();
        });
    }
};
