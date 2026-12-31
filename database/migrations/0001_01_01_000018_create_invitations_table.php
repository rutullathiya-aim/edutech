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
        Schema::create('invitations', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('school_id')->constrained('schools')->restrictOnDelete();
            $table->string('name');
            $table->string('email')->nullable();
            $table->string('mobile', 20)->nullable();
            $table->string('role');
            $table->foreignUlid('guardian_id')
                ->nullable()
                ->constrained('guardians')
                ->nullOnDelete();
            $table->char('token_hash', 64)->unique();
            $table->foreignUlid('invited_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('last_sent_at')->nullable();
            $table->unsignedSmallInteger('resend_count')->default(0);
            $table->timestamp('expires_at')->nullable();
            // Joining date entered when inviting staff; the staff profile uses it on acceptance, else the acceptance date.
            $table->date('staff_joined_at')->nullable();
            $table->timestamp('accepted_at')->nullable();
            $table->foreignUlid('accepted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('revoked_at')->nullable();
            $table->tinyInteger('open_flag')
                ->nullable()
                ->storedAs('CASE WHEN accepted_at IS NULL AND revoked_at IS NULL THEN 1 ELSE NULL END');
            $table->timestamps();

            $table->unique(['school_id', 'email', 'open_flag'], 'inv_school_email_open_unique');
            $table->unique(['school_id', 'guardian_id', 'open_flag'], 'inv_school_guardian_open_unique');
            $table->index(['school_id', 'mobile', 'open_flag'], 'inv_school_mobile_open_index');
            $table->index(
                ['school_id', 'guardian_id', 'created_at'],
                'inv_school_guardian_created_at_index',
            );
            $table->index(
                ['school_id', 'open_flag', 'guardian_id', 'role', 'expires_at'],
                'inv_school_open_guardian_role_expires_index',
            );
            $table->index(
                ['school_id', 'open_flag', 'guardian_id', 'name', 'id'],
                'inv_school_open_guardian_name_id_index',
            );
            $table->index(
                ['school_id', 'open_flag', 'guardian_id', 'created_at', 'id'],
                'inv_school_open_guardian_created_id_index',
            );
        });

        DB::statement('ALTER TABLE `invitations` ADD CONSTRAINT `invitations_accepted_revoked_exclusive_check` CHECK (NOT (`accepted_at` IS NOT NULL AND `revoked_at` IS NOT NULL))');
        DB::statement('ALTER TABLE `invitations` ADD CONSTRAINT `invitations_contact_present_check` CHECK ((`email` IS NOT NULL OR `mobile` IS NOT NULL))');
        DB::statement("ALTER TABLE `invitations` ADD CONSTRAINT `invitations_role_check` CHECK (`role` IN ('Admin', 'Accountant', 'Teacher', 'Parent'))");
        DB::statement("ALTER TABLE `invitations` ADD CONSTRAINT `invitations_staff_joined_at_check` CHECK (`staff_joined_at` IS NULL OR `role` <> 'Parent')");
        // Note: MySQL 8+ forbids CHECK constraints referencing `guardian_id` because
        // `invitations_guardian_id_foreign` uses ON DELETE SET NULL (error 3823).
        // The `guardian_id IS NULL OR role = 'Parent'` invariant is enforced in Actions/Policies.
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('invitations');
    }
};
