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
        Schema::create('subjects', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('school_id');
            $table->string('name', 60);
            $table->string('code', 20)->nullable();
            $table->string('kind', 20);
            $table->string('status', 20)->default('active');
            $table->timestamps();

            $table->unique(['school_id', 'name'], 'subjects_school_name_unique');
            $table->unique(['school_id', 'code'], 'subjects_school_code_unique');
            $table->unique(['school_id', 'id'], 'subjects_school_id_unique');

            $table->foreign('school_id', 'subjects_school_fk')
                ->references('id')
                ->on('schools')
                ->restrictOnDelete();
        });

        DB::statement("ALTER TABLE subjects ADD CONSTRAINT subjects_status_check CHECK (status IN ('active', 'inactive'))");
        DB::statement("ALTER TABLE subjects ADD CONSTRAINT subjects_kind_check CHECK (kind IN ('scholastic', 'co_scholastic'))");
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('subjects');
    }
};
