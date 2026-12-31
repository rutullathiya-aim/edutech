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
        Schema::create('invitation_send_counters', function (Blueprint $table): void {
            $table->ulid('school_id');
            $table->date('send_date');
            $table->string('channel', 20)->default('staff');
            $table->unsignedInteger('created_count')->default(0);
            $table->unsignedInteger('sent_count')->default(0);
            $table->timestamps();

            $table->primary(['school_id', 'send_date', 'channel'], 'inv_send_counters_pk');
            $table->foreign('school_id', 'inv_send_counters_school_fk')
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
        Schema::dropIfExists('invitation_send_counters');
    }
};
