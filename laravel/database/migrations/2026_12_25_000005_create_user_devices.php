<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Extra devices an admin allowed for an account (the first device stays on the users row).
 * Each one has its own rotating device token and its own single live session.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_devices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('device_hash', 64)->index();
            $table->string('device_fp_hash', 64)->nullable();
            $table->string('device_next_hash', 64)->nullable();
            $table->string('device_prev_hash', 64)->nullable();
            $table->string('device_rotation_ip', 45)->nullable();
            $table->string('device_label', 120)->nullable();
            $table->timestamp('device_bound_at')->nullable();
            $table->timestamp('device_rotated_at')->nullable();
            $table->string('session_key', 64)->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::table('device_change_requests', function (Blueprint $table) {
            $table->string('type', 10)->default('move')->after('status');
        });
    }

    public function down(): void
    {
        Schema::table('device_change_requests', function (Blueprint $table) {
            $table->dropColumn('type');
        });
        Schema::dropIfExists('user_devices');
    }
};
