<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vegetation_growth_references', function (Blueprint $table): void {
            $table->id();

            // Data asli REF_VEGETASI.
            $table->string('tree_name_raw')->nullable();
            $table->string('growth_cm_per_day_raw')->nullable();
            $table->string('status_raw')->nullable();

            // Identitas baris sumber tetap dicatat.
            $table->unsignedInteger('source_row_number')->nullable();
            $table->timestamp('imported_at')->nullable();

            // Belum boleh dipakai otomatis sebelum diverifikasi.
            $table->boolean('is_verified')->default(false);

            $table->timestamps();

            $table->index('tree_name_raw');
            $table->index('status_raw');
        });

        Schema::create('vegetation_distance_references', function (Blueprint $table): void {
            $table->id();

            // Rentang sumber dalam meter.
            // Contoh: Baik 3.01 sampai 100.
            $table->string('upper_distance_m_raw')->nullable();
            $table->string('lower_distance_m_raw')->nullable();
            $table->string('category_raw')->nullable();

            $table->unsignedInteger('source_row_number')->nullable();
            $table->timestamp('imported_at')->nullable();
            $table->boolean('is_verified')->default(false);

            $table->timestamps();

            $table->index('category_raw');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vegetation_distance_references');
        Schema::dropIfExists('vegetation_growth_references');
    }
};