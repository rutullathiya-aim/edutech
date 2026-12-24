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
        Schema::create('holidays', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('school_id');
            $table->ulid('academic_year_id');
            $table->date('starts_on');
            $table->date('ends_on');
            $table->string('name', 100);
            $table->string('type', 20)->default('general');
            $table->timestamps();

            $table->unique(['school_id', 'id'], 'holidays_school_id_unique');
            $table->index(['school_id', 'starts_on', 'ends_on'], 'holidays_school_range_index');
            $table->index(['school_id', 'academic_year_id', 'starts_on', 'ends_on'], 'holidays_school_year_range_index');

            $table->foreign('school_id', 'holidays_school_fk')
                ->references('id')
                ->on('schools')
                ->restrictOnDelete();

            $table->foreign(['school_id', 'academic_year_id'], 'holidays_year_fk')
                ->references(['school_id', 'id'])
                ->on('academic_years')
                ->restrictOnDelete();
        });

        DB::statement('ALTER TABLE holidays ADD CONSTRAINT holidays_dates_check CHECK (ends_on >= starts_on)');
        DB::statement("ALTER TABLE holidays ADD CONSTRAINT holidays_type_check CHECK (type IN ('general', 'vacation'))");
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('holidays');
    }
};
