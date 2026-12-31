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
        Schema::create('exam_paper_components', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->ulid('school_id');
            $table->ulid('exam_paper_id');
            $table->string('name', 30);
            $table->unsignedSmallInteger('max_marks');
            $table->unsignedSmallInteger('pass_marks')->nullable();
            $table->unsignedTinyInteger('sort_order');
            $table->timestamps();

            $table->unique(['school_id', 'exam_paper_id', 'name'], 'epc_paper_name_unique');
            $table->unique(['school_id', 'id'], 'epc_school_id_unique');

            $table->foreign('school_id', 'epc_school_fk')
                ->references('id')
                ->on('schools')
                ->restrictOnDelete();

            $table->foreign(['school_id', 'exam_paper_id'], 'epc_paper_fk')
                ->references(['school_id', 'id'])
                ->on('exam_papers')
                ->cascadeOnDelete();
        });

        DB::statement('ALTER TABLE exam_paper_components ADD CONSTRAINT epc_max_marks_check CHECK (max_marks >= 1 AND max_marks <= 1000)');
        DB::statement('ALTER TABLE exam_paper_components ADD CONSTRAINT epc_pass_marks_check CHECK (pass_marks IS NULL OR (pass_marks >= 1 AND pass_marks <= max_marks))');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('exam_paper_components');
    }
};
