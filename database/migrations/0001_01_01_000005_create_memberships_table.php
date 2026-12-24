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
        Schema::create('memberships', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('school_id')->constrained('schools')->restrictOnDelete();
            $table->foreignUlid('user_id')->constrained('users')->restrictOnDelete();
            $table->string('status')->default('active');
            $table->timestamp('joined_at')->useCurrent();
            $table->timestamp('disabled_at')->nullable();
            $table->timestamps();

            $table->unique(['school_id', 'user_id']);
            $table->unique(['school_id', 'id'], 'memberships_school_id_unique');
            $table->index(['user_id', 'status'], 'memberships_user_id_status_index');
        });

        if (Schema::getConnection()->getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE `memberships` ADD CONSTRAINT `memberships_status_check` CHECK (`status` IN ('active', 'disabled'))");
            DB::statement("ALTER TABLE `memberships` ADD CONSTRAINT `memberships_disabled_at_check` CHECK ((`status` = 'disabled' AND `disabled_at` IS NOT NULL) OR (`status` = 'active' AND `disabled_at` IS NULL))");
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('memberships');
    }
};
