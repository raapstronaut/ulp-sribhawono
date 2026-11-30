<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('master_posko_source_rows', function (Blueprint $table): void {
            $table->id();
            $table->string('posko_id_raw');
            $table->string('posko_raw');
            $table->string('status_raw')->nullable();
            $table->unsignedInteger('source_row_number');
            $table->timestamp('imported_at')->nullable();
            $table->timestamps();

            $table->unique('posko_id_raw');
            $table->unique('posko_raw');
        });

        Schema::create('posko_external_identifiers', function (Blueprint $table): void {
            $table->id();
            $table->foreignUuid('posko_id')->constrained('poskos')->restrictOnDelete();
            $table->string('source_system');
            $table->string('external_code');
            $table->string('external_name');
            $table->string('normalized_name');
            $table->string('status_raw')->nullable();
            $table->unsignedInteger('source_row_number')->nullable();
            $table->timestamps();

            $table->unique(['source_system', 'external_code']);
            $table->unique(['source_system', 'posko_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('posko_external_identifiers');
        Schema::dropIfExists('master_posko_source_rows');
    }
};
