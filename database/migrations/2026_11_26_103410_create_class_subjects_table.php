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
        Schema::create('class_subjects', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('school_id');
            $table->ulid('class_id');
            $table->ulid('subject_id');
            $table->boolean('is_optional')->default(false);
            $table->unsignedSmallInteger('sort_order');
            $table->timestamps();

            $table->unique(['school_id', 'class_id', 'subject_id'], 'cs_school_class_subject_unique');
            $table->unique(['school_id', 'id'], 'cs_school_id_unique');

            $table->foreign('school_id', 'cs_school_fk')
                ->references('id')
                ->on('schools')
                ->restrictOnDelete();

            $table->foreign(['school_id', 'class_id'], 'cs_class_fk')
                ->references(['school_id', 'id'])
                ->on('classes')
                ->restrictOnDelete();

            $table->foreign(['school_id', 'subject_id'], 'cs_subject_fk')
                ->references(['school_id', 'id'])
                ->on('subjects')
                ->restrictOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('class_subjects');
    }
};
