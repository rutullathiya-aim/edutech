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
        Schema::create('fee_structure_lines', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->ulid('school_id');
            $table->ulid('academic_year_id');
            $table->ulid('grade_id');
            $table->ulid('fee_head_id');
            $table->ulid('fee_installment_id');
            $table->unsignedBigInteger('amount_paise');
            $table->timestamps();

            $table->unique(
                ['school_id', 'academic_year_id', 'grade_id', 'fee_head_id', 'fee_installment_id'],
                'fsl_unique',
            );
            $table->unique(['school_id', 'id'], 'fsl_school_id_unique');

            $table->foreign('school_id', 'fsl_school_fk')
                ->references('id')
                ->on('schools')
                ->restrictOnDelete();

            $table->foreign(['school_id', 'academic_year_id'], 'fsl_year_fk')
                ->references(['school_id', 'id'])
                ->on('academic_years')
                ->restrictOnDelete();

            $table->foreign(['school_id', 'grade_id'], 'fsl_grade_fk')
                ->references(['school_id', 'id'])
                ->on('grades')
                ->restrictOnDelete();

            $table->foreign(['school_id', 'fee_head_id'], 'fsl_head_fk')
                ->references(['school_id', 'id'])
                ->on('fee_heads')
                ->restrictOnDelete();

            $table->foreign(['school_id', 'academic_year_id', 'fee_installment_id'], 'fsl_installment_fk')
                ->references(['school_id', 'academic_year_id', 'id'])
                ->on('fee_installments')
                ->restrictOnDelete();
        });

        if (DB::getDriverName() !== 'sqlite') {
            DB::statement('ALTER TABLE fee_structure_lines ADD CONSTRAINT fsl_positive_amount_check CHECK (amount_paise > 0)');
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('fee_structure_lines');
    }
};
