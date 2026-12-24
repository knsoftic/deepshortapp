<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Notifications for users: personal ones (chat replies, payments, devices, plan ending)
 * and ones an admin sends to a group (everyone, paid or free users).
 * Phones are woken in small batches; progress is kept so a long send can continue later.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_notices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->cascadeOnDelete(); // null: sent to a group
            $table->string('audience', 8)->default('user');   // user | all | paid | free
            $table->string('kind', 12);                        // chat | payment | device | plan | promo
            $table->string('title', 80);
            $table->string('body', 240);
            $table->string('url', 255);
            $table->foreignId('sent_by')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedInteger('phones')->default(0);     // phones to wake
            $table->unsignedInteger('woken')->default(0);      // phones the push service accepted
            $table->unsignedBigInteger('progress_id')->default(0);
            $table->timestamp('done_at')->nullable()->index();
            $table->timestamp('created_at')->nullable()->index();
            $table->index(['user_id', 'id']);
        });

        Schema::table('push_subscriptions', function (Blueprint $table) {
            $table->string('auth_hash', 64)->nullable()->after('endpoint');       // proves the request comes from that browser
            $table->unsignedBigInteger('slot_id')->default(0)->after('device');   // 0 = first device, else user_devices.id
            $table->timestamp('slot_bound_at')->nullable()->after('slot_id');     // device moved or removed: stop
            $table->unsignedBigInteger('last_notice_id')->default(0)->after('last_alert_id');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->unsignedBigInteger('notice_seen_id')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('notice_seen_id'));
        Schema::table('push_subscriptions', fn (Blueprint $table) => $table->dropColumn(['auth_hash', 'slot_id', 'slot_bound_at', 'last_notice_id']));
        Schema::dropIfExists('user_notices');
    }
};
