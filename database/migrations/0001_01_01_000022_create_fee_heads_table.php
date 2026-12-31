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
        Schema::create('fee_heads', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->ulid('school_id');
            $table->string('name', 60);
            $table->string('code', 10);
            $table->string('applies_to', 20)->default('all');
            $table->string('category', 20)->default('other');
            $table->boolean('is_optional')->default(false);
            $table->boolean('is_refundable')->default(false);
            $table->unsignedSmallInteger('sort_order');
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['school_id', 'name'], 'fh_school_name_unique');
            $table->unique(['school_id', 'code'], 'fh_school_code_unique');
            $table->unique(['school_id', 'id'], 'fh_school_id_unique');
            $table->index(['school_id', 'sort_order'], 'fh_school_sort_index');

            $table->foreign('school_id', 'fh_school_fk')
                ->references('id')
                ->on('schools')
                ->restrictOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('fee_heads');
    }
};
