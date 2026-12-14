<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Email notifications: confirmed-email binding (uses users.email + email_verified_at),
 * "link your email" banner snooze, once-only due-date reminders, and one-time email
 * password-reset links. Existing data is untouched; any stored email stays unconfirmed.
 */
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasColumn('users', 'email_prompt_snoozed_until')) {
            Schema::table('users', function (Blueprint $table) {
                $table->timestamp('email_prompt_snoozed_until')->nullable();
            });
        }

        // No address was ever confirmed through the new flow, so nobody is emailed until they confirm.
        DB::table('users')->whereNotNull('email_verified_at')->update(['email_verified_at' => null]);

        if (!Schema::hasTable('due_reminders')) {
            Schema::create('due_reminders', function (Blueprint $table) {
                $table->id();
                $table->string('remindable_type', 30);
                $table->unsignedBigInteger('remindable_id');
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->unsignedTinyInteger('days_before');
                $table->timestamp('sent_at');
                $table->unique(['remindable_type', 'remindable_id', 'user_id', 'days_before'], 'due_reminders_once');
            });
        }

        if (!Schema::hasTable('password_reset_links')) {
            Schema::create('password_reset_links', function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->string('token_hash', 64)->unique();
                $table->timestamp('expires_at');
                $table->timestamp('used_at')->nullable();
                $table->string('requested_ip', 45)->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('password_reset_links');
        Schema::dropIfExists('due_reminders');
        if (Schema::hasColumn('users', 'email_prompt_snoozed_until')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropColumn('email_prompt_snoozed_until');
            });
        }
    }
};
