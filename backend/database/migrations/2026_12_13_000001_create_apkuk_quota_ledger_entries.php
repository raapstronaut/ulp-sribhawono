<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Append-only provenance for the six routine APKUK slots.
 *
 * This is intentionally additive. Existing WO, allocation, reschedule, and audit history remain
 * authoritative; the service has a legacy read fallback until this migration is activated.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('apkuk_quota_ledger_entries', function (Blueprint $table): void {
            $table->id();
            $table->foreignUuid('work_order_id')->nullable()->constrained('work_orders')->restrictOnDelete();
            $table->foreignUuid('reschedule_id')->nullable()->constrained('work_order_reschedules')->restrictOnDelete();
            $table->foreignUuid('posko_id')->constrained('poskos')->restrictOnDelete();
            $table->date('operational_date');
            $table->string('shift_code', 1);
            $table->string('allocation_type', 32); // GENERATOR | RESCHEDULE | MANUAL | P0 | REOPEN | TARGET_REPLACEMENT
            $table->unsignedSmallInteger('quantity')->default(1);
            $table->boolean('counts_toward_routine')->default(false);
            $table->string('event_key', 191)->unique();
            $table->json('metadata')->nullable();
            $table->timestamp('allocated_at');
            $table->timestamps();

            $table->index(['posko_id', 'operational_date', 'shift_code', 'counts_toward_routine'], 'apkuk_quota_ledger_slot_idx');
            $table->index(['work_order_id', 'allocation_type'], 'apkuk_quota_ledger_wo_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('apkuk_quota_ledger_entries');
    }
};
