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
        Schema::create('staff_profiles', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('school_id')->constrained('schools')->restrictOnDelete();
            $table->ulid('membership_id');
            $table->string('staff_code', 30);
            $table->string('status')->default('active');
            $table->date('joined_at');
            $table->string('qualification', 150)->nullable();
            $table->timestamp('disabled_at')->nullable();
            $table->json('disabled_roles')->nullable();
            $table->timestamps();

            $table->unique(['school_id', 'membership_id'], 'staff_profiles_school_id_membership_id_unique');
            // Serves Membership::staffProfile() lookups by membership alone, which the school-first indexes cannot.
            $table->unique('membership_id', 'staff_profiles_membership_id_unique');
            $table->unique(['school_id', 'staff_code']);
            $table->index(
                ['school_id', 'status', 'joined_at', 'membership_id'],
                'staff_profiles_school_status_joined_member_index',
            );
            $table->index(
                ['school_id', 'joined_at', 'membership_id'],
                'staff_profiles_school_id_joined_at_membership_id_index',
            );

            $table->foreign(['school_id', 'membership_id'], 'staff_profiles_membership_fk')
                ->references(['school_id', 'id'])
                ->on('memberships')
                ->restrictOnDelete();
        });

        DB::statement("ALTER TABLE `staff_profiles` ADD CONSTRAINT `staff_profiles_status_check` CHECK (`status` IN ('active', 'disabled'))");
        DB::statement("ALTER TABLE `staff_profiles` ADD CONSTRAINT `staff_profiles_disabled_at_check` CHECK ((`status` = 'disabled' AND `disabled_at` IS NOT NULL) OR (`status` = 'active' AND `disabled_at` IS NULL))");
        DB::statement("ALTER TABLE `staff_profiles` ADD CONSTRAINT `staff_profiles_disabled_roles_check` CHECK ((`status` = 'disabled' AND `disabled_roles` IS NOT NULL AND JSON_TYPE(`disabled_roles`) = 'ARRAY' AND JSON_LENGTH(`disabled_roles`) > 0) OR (`status` = 'active' AND `disabled_roles` IS NULL))");

        Schema::create('staff_code_sequences', function (Blueprint $table): void {
            $table->ulid('school_id')->primary();
            $table->unsignedBigInteger('last_number')->default(0);
            $table->timestamps();

            $table->foreign('school_id', 'staff_code_sequences_school_fk')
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
        Schema::dropIfExists('staff_code_sequences');
        Schema::dropIfExists('staff_profiles');
    }
};
