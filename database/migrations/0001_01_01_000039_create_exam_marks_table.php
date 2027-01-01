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
        Schema::create('exam_marks', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->ulid('school_id');
            $table->ulid('exam_paper_component_id');
            $table->ulid('enrollment_id');
            $table->string('status', 10);
            $table->decimal('marks', 6, 2)->nullable();
            $table->timestamps();

            $table->unique(['school_id', 'exam_paper_component_id', 'enrollment_id'], 'exam_marks_component_enrollment_unique');
            $table->index(['school_id', 'enrollment_id'], 'exam_marks_school_enrollment_index');

            $table->foreign('school_id', 'exam_marks_school_fk')
                ->references('id')
                ->on('schools')
                ->restrictOnDelete();

            $table->foreign(['school_id', 'exam_paper_component_id'], 'exam_marks_component_fk')
                ->references(['school_id', 'id'])
                ->on('exam_paper_components')
                ->restrictOnDelete();

            $table->foreign(['school_id', 'enrollment_id'], 'exam_marks_enrollment_fk')
                ->references(['school_id', 'id'])
                ->on('enrollments')
                ->restrictOnDelete();
        });

        DB::statement("ALTER TABLE exam_marks ADD CONSTRAINT exam_marks_status_check CHECK ((status = 'present' AND marks IS NOT NULL AND marks >= 0) OR (status IN ('absent', 'exempt') AND marks IS NULL))");
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('exam_marks');
    }
};
