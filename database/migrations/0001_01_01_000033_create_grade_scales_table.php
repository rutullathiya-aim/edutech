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
        Schema::create('grade_scales', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->ulid('school_id');
            $table->string('name', 40);
            $table->boolean('is_default')->default(false);
            $table->tinyInteger('default_flag')
                ->nullable()
                ->storedAs('CASE WHEN is_default = 1 THEN 1 ELSE NULL END');
            $table->timestamps();

            $table->unique(['school_id', 'name'], 'gs_school_name_unique');
            $table->unique(['school_id', 'default_flag'], 'gs_school_default_unique');
            $table->unique(['school_id', 'id'], 'gs_school_id_unique');

            $table->foreign('school_id', 'gs_school_fk')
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
        Schema::dropIfExists('grade_scales');
    }
};
