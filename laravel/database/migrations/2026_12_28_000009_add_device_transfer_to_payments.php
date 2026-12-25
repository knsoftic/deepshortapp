<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A payment can buy a plan or a device transfer: the user pays the transfer fee
 * and the account moves to the new device as soon as the payment is confirmed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->string('purpose', 20)->default('plan')->after('user_id'); // plan | device_transfer
            $table->foreignId('device_change_request_id')->nullable()->after('plan_name')->constrained()->nullOnDelete();
        });

        DB::table('settings')->insertOrIgnore(['key' => 'device.transfer_fee', 'value' => '0', 'created_at' => now(), 'updated_at' => now()]);
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('device_change_request_id');
            $table->dropColumn('purpose');
        });
        DB::table('settings')->where('key', 'device.transfer_fee')->delete();
    }
};
