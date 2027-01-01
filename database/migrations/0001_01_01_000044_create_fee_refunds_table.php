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
        Schema::create('fee_refunds', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->ulid('school_id');
            $table->ulid('academic_year_id');
            $table->ulid('enrollment_id');
            $table->unsignedInteger('refund_number');
            $table->string('refund_number_formatted', 50);
            $table->string('idempotency_key', 64);
            $table->date('refunded_on');
            $table->unsignedBigInteger('amount_paise');
            $table->string('payment_mode', 20);
            $table->string('reference', 100)->nullable();
            $table->string('reason', 255);
            $table->ulid('refunded_by');
            $table->timestamp('cancelled_at')->nullable();
            $table->ulid('cancelled_by')->nullable();
            $table->string('cancel_reason', 255)->nullable();
            $table->timestamps();

            $table->unique(['school_id', 'academic_year_id', 'refund_number'], 'frf_school_year_number_unique');
            $table->unique(['school_id', 'idempotency_key'], 'frf_school_idempotency_unique');
            $table->unique(['school_id', 'id'], 'frf_school_id_unique');
            $table->index(['school_id', 'refunded_on'], 'frf_school_refunded_on_index');
            $table->index(['school_id', 'enrollment_id'], 'frf_school_enrollment_index');

            $table->foreign('school_id', 'frf_school_fk')
                ->references('id')
                ->on('schools')
                ->restrictOnDelete();

            $table->foreign(['school_id', 'academic_year_id'], 'frf_year_fk')
                ->references(['school_id', 'id'])
                ->on('academic_years')
                ->restrictOnDelete();

            $table->foreign(['school_id', 'enrollment_id'], 'frf_enrollment_fk')
                ->references(['school_id', 'id'])
                ->on('enrollments')
                ->restrictOnDelete();

            $table->foreign('refunded_by', 'frf_refunded_by_fk')
                ->references('id')
                ->on('users')
                ->restrictOnDelete();

            $table->foreign('cancelled_by', 'frf_cancelled_by_fk')
                ->references('id')
                ->on('users')
                ->restrictOnDelete();
        });

        DB::statement('ALTER TABLE fee_refunds ADD CONSTRAINT frf_amounts_check CHECK (amount_paise > 0 AND refund_number > 0)');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('fee_refunds');
    }
};
