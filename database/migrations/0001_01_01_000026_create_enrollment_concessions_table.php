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
        Schema::create('enrollment_concessions', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->ulid('school_id');
            $table->ulid('enrollment_id');
            $table->ulid('concession_type_id');
            $table->string('reason', 150);
            $table->ulid('approved_by');
            $table->timestamps();

            $table->unique(['enrollment_id', 'concession_type_id'], 'ec_enrollment_concession_unique');
            $table->unique(['school_id', 'id'], 'ec_school_id_unique');

            $table->foreign('school_id', 'ec_school_fk')
                ->references('id')
                ->on('schools')
                ->restrictOnDelete();

            $table->foreign(['school_id', 'enrollment_id'], 'ec_enrollment_fk')
                ->references(['school_id', 'id'])
                ->on('enrollments')
                ->restrictOnDelete();

            $table->foreign(['school_id', 'concession_type_id'], 'ec_concession_type_fk')
                ->references(['school_id', 'id'])
                ->on('concession_types')
                ->restrictOnDelete();

            $table->foreign('approved_by', 'ec_approved_by_fk')
                ->references('id')
                ->on('users')
                ->restrictOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('enrollment_concessions');
    }
};
