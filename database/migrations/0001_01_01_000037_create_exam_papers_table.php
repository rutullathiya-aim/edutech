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
        Schema::create('exam_papers', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->ulid('school_id');
            $table->ulid('academic_year_id');
            $table->ulid('exam_id');
            $table->ulid('exam_class_id');
            $table->ulid('subject_id');
            $table->date('exam_date')->nullable();
            $table->unsignedSmallInteger('pass_marks')->nullable();
            $table->timestamps();

            $table->unique(['school_id', 'exam_class_id', 'subject_id'], 'exam_papers_class_subject_unique');
            $table->unique(['school_id', 'id'], 'exam_papers_school_id_unique');
            $table->index(['school_id', 'academic_year_id', 'exam_id'], 'exam_papers_year_exam_index');
            $table->index(['school_id', 'exam_id', 'exam_class_id'], 'exam_papers_exam_class_index');
            $table->index(['school_id', 'subject_id'], 'exam_papers_school_subject_index');
            $table->index(['school_id', 'academic_year_id', 'exam_date'], 'exam_papers_year_date_index');

            $table->foreign('school_id', 'exam_papers_school_fk')
                ->references('id')
                ->on('schools')
                ->restrictOnDelete();

            $table->foreign(['school_id', 'academic_year_id', 'exam_id'], 'exam_papers_exam_fk')
                ->references(['school_id', 'academic_year_id', 'id'])
                ->on('exams')
                ->cascadeOnDelete();

            $table->foreign(['school_id', 'exam_id', 'exam_class_id'], 'exam_papers_exam_class_fk')
                ->references(['school_id', 'exam_id', 'id'])
                ->on('exam_classes')
                ->cascadeOnDelete();

            $table->foreign(['school_id', 'subject_id'], 'exam_papers_subject_fk')
                ->references(['school_id', 'id'])
                ->on('subjects')
                ->restrictOnDelete();
        });

        DB::statement('ALTER TABLE exam_papers ADD CONSTRAINT exam_papers_pass_marks_check CHECK (pass_marks IS NULL OR pass_marks >= 1)');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('exam_papers');
    }
};
