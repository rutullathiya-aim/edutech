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
        Schema::create('sections', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('school_id');
            $table->ulid('academic_year_id');
            $table->ulid('class_id');
            $table->string('name', 10);
            $table->string('room', 30)->nullable();
            $table->ulid('class_teacher_user_id')->nullable();
            $table->timestamps();

            $table->unique(['school_id', 'academic_year_id', 'class_id', 'name'], 'sections_name_unique');
            $table->unique(['school_id', 'id'], 'sections_school_id_unique');
            $table->unique(['school_id', 'academic_year_id', 'id'], 'sections_school_year_id_unique');
            // A teacher is class teacher of at most one section per year; unassigned (NULL) sections never collide.
            $table->unique(['school_id', 'academic_year_id', 'class_teacher_user_id'], 'sections_class_teacher_unique');
            $table->index(['school_id', 'class_teacher_user_id'], 'sections_school_teacher_index');

            $table->foreign('school_id', 'sections_school_fk')
                ->references('id')
                ->on('schools')
                ->restrictOnDelete();

            $table->foreign(['school_id', 'academic_year_id'], 'sections_year_fk')
                ->references(['school_id', 'id'])
                ->on('academic_years')
                ->restrictOnDelete();

            $table->foreign(['school_id', 'class_id'], 'sections_class_fk')
                ->references(['school_id', 'id'])
                ->on('classes')
                ->restrictOnDelete();

            $table->foreign(['school_id', 'class_teacher_user_id'], 'sections_class_teacher_fk')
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
        Schema::dropIfExists('sections');
    }
};
