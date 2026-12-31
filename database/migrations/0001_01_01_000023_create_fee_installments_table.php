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
        Schema::create('fee_installments', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->ulid('school_id');
            $table->ulid('academic_year_id');
            $table->string('name', 60);
            $table->date('due_date');
            $table->unsignedSmallInteger('grace_days')->default(0);
            $table->unsignedBigInteger('late_fee_paise')->default(0);
            $table->string('late_fee_mode', 20)->default('flat');
            $table->unsignedBigInteger('late_fee_cap_paise')->nullable();
            $table->unsignedSmallInteger('sort_order');
            $table->timestamps();

            $table->unique(['school_id', 'academic_year_id', 'name'], 'fi_school_year_name_unique');
            $table->unique(['school_id', 'academic_year_id', 'sort_order'], 'fi_school_year_sort_unique');
            $table->unique(['school_id', 'id'], 'fi_school_id_unique');
            $table->unique(['school_id', 'academic_year_id', 'id'], 'fi_school_year_id_unique');
            $table->index(['school_id', 'academic_year_id', 'due_date'], 'fi_school_year_due_date_index');

            $table->foreign('school_id', 'fi_school_fk')
                ->references('id')
                ->on('schools')
                ->restrictOnDelete();

            $table->foreign(['school_id', 'academic_year_id'], 'fi_year_fk')
                ->references(['school_id', 'id'])
                ->on('academic_years')
                ->restrictOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('fee_installments');
    }
};
