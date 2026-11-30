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
        Schema::create('fee_receipt_allocations', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->ulid('school_id');
            $table->ulid('fee_receipt_id');
            $table->ulid('fee_charge_id');
            $table->unsignedBigInteger('amount_paise');
            $table->timestamps();

            $table->unique(['fee_receipt_id', 'fee_charge_id'], 'fra_receipt_charge_unique');
            $table->unique(['school_id', 'id'], 'fra_school_id_unique');
            $table->index(['school_id', 'fee_charge_id'], 'fra_school_charge_index');

            $table->foreign('school_id', 'fra_school_fk')
                ->references('id')
                ->on('schools')
                ->restrictOnDelete();

            $table->foreign(['school_id', 'fee_receipt_id'], 'fra_receipt_fk')
                ->references(['school_id', 'id'])
                ->on('fee_receipts')
                ->restrictOnDelete();

            $table->foreign(['school_id', 'fee_charge_id'], 'fra_charge_fk')
                ->references(['school_id', 'id'])
                ->on('fee_charges')
                ->restrictOnDelete();
        });

        if (DB::getDriverName() !== 'sqlite') {
            DB::statement('ALTER TABLE fee_receipt_allocations ADD CONSTRAINT fra_amount_check CHECK (amount_paise > 0)');
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('fee_receipt_allocations');
    }
};
