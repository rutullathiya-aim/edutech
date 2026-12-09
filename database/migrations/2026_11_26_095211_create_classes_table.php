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
        Schema::create('classes', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('school_id')->constrained('schools')->restrictOnDelete();
            $table->string('name', 30);
            $table->string('short_name', 10)->nullable();
            $table->unsignedSmallInteger('sort_order');
            $table->string('status', 20)->default('active');
            $table->timestamps();

            $table->unique(['school_id', 'name'], 'classes_school_name_unique');
            $table->unique(['school_id', 'sort_order'], 'classes_school_sort_unique');
            $table->unique(['school_id', 'id'], 'classes_school_id_unique');
        });

        DB::statement("ALTER TABLE classes ADD CONSTRAINT classes_status_check CHECK (status IN ('active', 'inactive'))");
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('classes');
    }
};
