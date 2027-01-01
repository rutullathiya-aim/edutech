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
        Schema::create('fee_receipts', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->ulid('school_id');
            $table->ulid('academic_year_id');
            $table->ulid('enrollment_id');
            $table->unsignedInteger('receipt_number');
            $table->string('receipt_number_formatted', 50);
            $table->string('idempotency_key', 64);
            $table->date('paid_on');
            $table->unsignedBigInteger('amount_paise');
            $table->string('payment_mode', 20);
            $table->string('reference', 100)->nullable();
            $table->string('bank_name', 100)->nullable();
            $table->date('cheque_date')->nullable();
            $table->string('remarks', 255)->nullable();
            $table->ulid('collected_by');
            $table->unsignedInteger('print_count')->default(0);
            $table->timestamp('first_printed_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->ulid('cancelled_by')->nullable();
            $table->string('cancel_reason', 255)->nullable();
            $table->timestamps();

            $table->unique(['school_id', 'academic_year_id', 'receipt_number'], 'fr_school_year_number_unique');
            $table->unique(['school_id', 'idempotency_key'], 'fr_school_idempotency_unique');
            $table->unique(['school_id', 'id'], 'fr_school_id_unique');
            $table->index(['school_id', 'paid_on'], 'fr_school_paid_on_index');
            $table->index(['school_id', 'academic_year_id', 'paid_on'], 'fr_school_year_paid_on_index');
            $table->index(['school_id', 'enrollment_id'], 'fr_school_enrollment_index');
            $table->index(['school_id', 'collected_by'], 'fr_school_collected_by_index');

            $table->foreign('school_id', 'fr_school_fk')
                ->references('id')
                ->on('schools')
                ->restrictOnDelete();

            $table->foreign(['school_id', 'academic_year_id'], 'fr_year_fk')
                ->references(['school_id', 'id'])
                ->on('academic_years')
                ->restrictOnDelete();

            $table->foreign(['school_id', 'enrollment_id'], 'fr_enrollment_fk')
                ->references(['school_id', 'id'])
                ->on('enrollments')
                ->restrictOnDelete();

            $table->foreign('collected_by', 'fr_collected_by_fk')
                ->references('id')
                ->on('users')
                ->restrictOnDelete();

            $table->foreign('cancelled_by', 'fr_cancelled_by_fk')
                ->references('id')
                ->on('users')
                ->restrictOnDelete();
        });

        DB::statement('ALTER TABLE fee_receipts ADD CONSTRAINT fr_amounts_check CHECK (amount_paise > 0 AND receipt_number > 0)');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('fee_receipts');
    }
};
