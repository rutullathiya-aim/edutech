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
        if (! collect(Schema::getIndexes('enrollments'))->contains('name', 'enr_school_year_id_unique')) {
            Schema::table('enrollments', static function (Blueprint $table): void {
                $table->unique(['school_id', 'academic_year_id', 'id'], 'enr_school_year_id_unique');
            });
        }

        Schema::create('fee_charges', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->ulid('school_id');
            $table->ulid('academic_year_id');
            $table->ulid('enrollment_id');
            $table->ulid('fee_head_id');
            $table->ulid('fee_installment_id')->nullable();
            $table->string('kind', 20);
            $table->unsignedBigInteger('amount_paise');
            $table->unsignedBigInteger('concession_paise')->default(0);
            $table->unsignedBigInteger('paid_paise')->default(0);
            $table->date('due_date');
            $table->string('description', 150)->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->ulid('cancelled_by')->nullable();
            $table->string('cancel_reason', 255)->nullable();
            $table->ulid('created_by');
            $table->timestamps();

            $table->unique(
                ['school_id', 'enrollment_id', 'fee_head_id', 'fee_installment_id', 'kind'],
                'fc_unique',
            );
            $table->unique(['school_id', 'id'], 'fc_school_id_unique');
            $table->index(['school_id', 'academic_year_id', 'fee_installment_id'], 'fc_school_year_inst_index');
            $table->index(['school_id', 'enrollment_id'], 'fc_school_enrollment_index');
            $table->index(['school_id', 'due_date'], 'fc_school_due_date_index');

            $table->foreign('school_id', 'fc_school_fk')
                ->references('id')
                ->on('schools')
                ->restrictOnDelete();

            $table->foreign(['school_id', 'academic_year_id'], 'fc_year_fk')
                ->references(['school_id', 'id'])
                ->on('academic_years')
                ->restrictOnDelete();

            $table->foreign(['school_id', 'academic_year_id', 'enrollment_id'], 'fc_enrollment_fk')
                ->references(['school_id', 'academic_year_id', 'id'])
                ->on('enrollments')
                ->restrictOnDelete();

            $table->foreign(['school_id', 'fee_head_id'], 'fc_head_fk')
                ->references(['school_id', 'id'])
                ->on('fee_heads')
                ->restrictOnDelete();

            $table->foreign(['school_id', 'academic_year_id', 'fee_installment_id'], 'fc_installment_fk')
                ->references(['school_id', 'academic_year_id', 'id'])
                ->on('fee_installments')
                ->restrictOnDelete();

            $table->foreign('created_by', 'fc_created_by_fk')
                ->references('id')
                ->on('users')
                ->restrictOnDelete();

            $table->foreign('cancelled_by', 'fc_cancelled_by_fk')
                ->references('id')
                ->on('users')
                ->restrictOnDelete();
        });

        if (DB::getDriverName() !== 'sqlite') {
            DB::statement('ALTER TABLE fee_charges ADD CONSTRAINT fc_amounts_check CHECK (amount_paise > 0 AND concession_paise <= amount_paise AND (concession_paise + paid_paise) <= amount_paise)');
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('fee_charges');
    }
};
