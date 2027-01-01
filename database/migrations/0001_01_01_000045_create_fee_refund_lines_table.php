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
        Schema::create('fee_refund_lines', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->ulid('school_id');
            $table->ulid('fee_refund_id');
            $table->ulid('fee_charge_id');
            $table->unsignedBigInteger('amount_paise');
            $table->timestamps();

            $table->unique(['fee_refund_id', 'fee_charge_id'], 'frl_refund_charge_unique');
            $table->unique(['school_id', 'id'], 'frl_school_id_unique');
            $table->index(['school_id', 'fee_charge_id'], 'frl_school_charge_index');

            $table->foreign('school_id', 'frl_school_fk')
                ->references('id')
                ->on('schools')
                ->restrictOnDelete();

            $table->foreign(['school_id', 'fee_refund_id'], 'frl_refund_fk')
                ->references(['school_id', 'id'])
                ->on('fee_refunds')
                ->restrictOnDelete();

            $table->foreign(['school_id', 'fee_charge_id'], 'frl_charge_fk')
                ->references(['school_id', 'id'])
                ->on('fee_charges')
                ->restrictOnDelete();
        });

        DB::statement('ALTER TABLE fee_refund_lines ADD CONSTRAINT frl_amount_check CHECK (amount_paise > 0)');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('fee_refund_lines');
    }
};
