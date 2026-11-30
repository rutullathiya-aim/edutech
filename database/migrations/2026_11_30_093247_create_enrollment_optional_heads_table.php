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
        Schema::create('enrollment_optional_heads', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->ulid('school_id');
            $table->ulid('enrollment_id');
            $table->ulid('fee_head_id');
            $table->unsignedBigInteger('amount_paise')->nullable();
            $table->timestamps();

            $table->unique(['school_id', 'enrollment_id', 'fee_head_id'], 'eoh_school_enrollment_head_unique');
            $table->unique(['school_id', 'id'], 'eoh_school_id_unique');

            $table->foreign('school_id', 'eoh_school_fk')
                ->references('id')
                ->on('schools')
                ->restrictOnDelete();

            $table->foreign(['school_id', 'enrollment_id'], 'eoh_enrollment_fk')
                ->references(['school_id', 'id'])
                ->on('enrollments')
                ->restrictOnDelete();

            $table->foreign(['school_id', 'fee_head_id'], 'eoh_fee_head_fk')
                ->references(['school_id', 'id'])
                ->on('fee_heads')
                ->restrictOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('enrollment_optional_heads');
    }
};
