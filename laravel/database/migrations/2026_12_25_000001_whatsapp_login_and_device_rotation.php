<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Accounts log in with a WhatsApp number and password; email is removed.
 * The device token now rotates, so a copied device cookie is caught.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('whatsapp', 20)->nullable()->unique()->after('name');
            // The next device token (hash) waiting for the browser to confirm it,
            // the previous one, and how many times a copied device was caught.
            $table->string('device_next_hash', 64)->nullable()->after('device_fp_hash');
            $table->string('device_prev_hash', 64)->nullable()->after('device_next_hash');
            $table->string('device_rotation_ip', 45)->nullable()->after('device_prev_hash');
            $table->timestamp('device_rotated_at')->nullable()->after('device_bound_at');
            $table->unsignedSmallInteger('device_flags')->default(0)->after('device_rotated_at');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique(['email']);
            $table->dropColumn(['email', 'email_verified_at']);
        });

        Schema::table('login_activities', function (Blueprint $table) {
            $table->string('login', 32)->nullable()->index()->after('user_id');
        });

        Schema::table('login_activities', function (Blueprint $table) {
            $table->dropIndex(['email']);
            $table->dropColumn('email');
        });
    }

    public function down(): void
    {
        Schema::table('login_activities', function (Blueprint $table) {
            $table->string('email', 191)->nullable()->index();
            $table->dropIndex(['login']);
            $table->dropColumn('login');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->string('email')->nullable()->unique();
            $table->timestamp('email_verified_at')->nullable();
            $table->dropUnique(['whatsapp']);
            $table->dropColumn(['whatsapp', 'device_next_hash', 'device_prev_hash', 'device_rotation_ip', 'device_rotated_at', 'device_flags']);
        });
    }
};
