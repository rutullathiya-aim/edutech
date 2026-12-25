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
        Schema::create('teaching_assignments', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->ulid('school_id');
            $table->ulid('section_id');
            $table->ulid('subject_id');
            $table->ulid('teacher_user_id');
            $table->timestamps();

            $table->unique(['school_id', 'section_id', 'subject_id'], 'ta_section_subject_unique');
            $table->unique(['school_id', 'id'], 'ta_school_id_unique');
            $table->index(['school_id', 'subject_id'], 'ta_school_subject_index');
            $table->index(['school_id', 'teacher_user_id'], 'ta_school_teacher_index');

            $table->foreign('school_id', 'ta_school_fk')
                ->references('id')
                ->on('schools')
                ->restrictOnDelete();

            $table->foreign(['school_id', 'section_id'], 'ta_section_fk')
                ->references(['school_id', 'id'])
                ->on('sections')
                ->cascadeOnDelete();

            $table->foreign(['school_id', 'subject_id'], 'ta_subject_fk')
                ->references(['school_id', 'id'])
                ->on('subjects')
                ->restrictOnDelete();

            $table->foreign(['school_id', 'teacher_user_id'], 'ta_teacher_fk')
                ->references(['school_id', 'user_id'])
                ->on('memberships')
                ->restrictOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('teaching_assignments');
    }
};
