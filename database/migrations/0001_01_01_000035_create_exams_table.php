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
        Schema::create('exams', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->ulid('school_id');
            $table->ulid('academic_year_id');
            $table->string('name', 60);
            $table->string('term', 10)->nullable();
            $table->timestamp('locked_at')->nullable();
            $table->ulid('locked_by')->nullable();
            $table->timestamps();

            $table->unique(['school_id', 'academic_year_id', 'name'], 'exams_year_name_unique');
            $table->unique(['school_id', 'id'], 'exams_school_id_unique');
            $table->unique(['school_id', 'academic_year_id', 'id'], 'exams_school_year_id_unique');

            $table->foreign('school_id', 'exams_school_fk')
                ->references('id')
                ->on('schools')
                ->restrictOnDelete();

            $table->foreign(['school_id', 'academic_year_id'], 'exams_year_fk')
                ->references(['school_id', 'id'])
                ->on('academic_years')
                ->restrictOnDelete();

            $table->foreign('locked_by', 'exams_locked_by_fk')
                ->references('id')
                ->on('users')
                ->restrictOnDelete();
        });

        DB::statement('ALTER TABLE exams ADD CONSTRAINT exams_lock_check CHECK ((locked_at IS NULL) = (locked_by IS NULL))');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('exams');
    }
};
