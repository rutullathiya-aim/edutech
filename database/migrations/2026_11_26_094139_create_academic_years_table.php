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
        Schema::create('academic_years', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('school_id')->constrained('schools')->restrictOnDelete();
            $table->string('name', 20);
            $table->date('starts_on');
            $table->date('ends_on');
            $table->boolean('is_current')->default(false);
            $table->tinyInteger('current_flag')
                ->nullable()
                ->storedAs('CASE WHEN is_current = 1 THEN 1 ELSE NULL END');
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();

            $table->unique(['school_id', 'name'], 'ay_school_name_unique');
            $table->unique(['school_id', 'current_flag'], 'ay_school_current_unique');
            $table->unique(['school_id', 'id'], 'ay_school_id_unique');
            $table->index(['school_id', 'starts_on', 'ends_on'], 'ay_school_starts_ends_index');
        });

        DB::statement('ALTER TABLE academic_years ADD CONSTRAINT ay_dates_check CHECK (ends_on > starts_on)');
        DB::statement('ALTER TABLE academic_years ADD CONSTRAINT ay_closed_not_current_check CHECK (closed_at IS NULL OR is_current = 0)');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('academic_years');
    }
};
