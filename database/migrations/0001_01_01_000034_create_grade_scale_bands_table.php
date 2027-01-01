<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('grade_scale_bands', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->ulid('school_id');
            $table->ulid('grade_scale_id');
            $table->string('grade', 5);
            $table->decimal('min_percent', 5, 2);
            $table->timestamps();

            $table->unique(['school_id', 'grade_scale_id', 'grade'], 'gsb_scale_grade_unique');
            $table->unique(['school_id', 'grade_scale_id', 'min_percent'], 'gsb_scale_min_percent_unique');

            $table->foreign('school_id', 'gsb_school_fk')
                ->references('id')
                ->on('schools')
                ->restrictOnDelete();

            $table->foreign(['school_id', 'grade_scale_id'], 'gsb_scale_fk')
                ->references(['school_id', 'id'])
                ->on('grade_scales')
                ->cascadeOnDelete();
        });

        DB::statement('ALTER TABLE grade_scale_bands ADD CONSTRAINT gsb_min_percent_check CHECK (min_percent >= 0 AND min_percent <= 100)');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('grade_scale_bands');
    }
};
