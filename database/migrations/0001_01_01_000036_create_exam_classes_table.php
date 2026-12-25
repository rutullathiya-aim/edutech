<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('exam_classes', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->ulid('school_id');
            $table->ulid('exam_id');
            $table->ulid('class_id');
            $table->ulid('grade_scale_id');
            $table->timestamps();

            $table->unique(['school_id', 'exam_id', 'class_id'], 'exam_classes_exam_class_unique');
            $table->unique(['school_id', 'exam_id', 'id'], 'exam_classes_exam_id_unique');
            $table->unique(['school_id', 'id'], 'exam_classes_school_id_unique');
            $table->index(['school_id', 'class_id'], 'exam_classes_school_class_index');
            $table->index(['school_id', 'grade_scale_id'], 'exam_classes_school_scale_index');

            $table->foreign('school_id', 'exam_classes_school_fk')
                ->references('id')
                ->on('schools')
                ->restrictOnDelete();

            $table->foreign(['school_id', 'exam_id'], 'exam_classes_exam_fk')
                ->references(['school_id', 'id'])
                ->on('exams')
                ->cascadeOnDelete();

            $table->foreign(['school_id', 'class_id'], 'exam_classes_class_fk')
                ->references(['school_id', 'id'])
                ->on('classes')
                ->restrictOnDelete();

            $table->foreign(['school_id', 'grade_scale_id'], 'exam_classes_scale_fk')
                ->references(['school_id', 'id'])
                ->on('grade_scales')
                ->restrictOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('exam_classes');
    }
};
