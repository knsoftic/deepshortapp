<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Every deposit, from the gateway or sent by hand with a screenshot.
 * A plan is activated only when a payment is marked paid.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('plan_id')->nullable()->constrained()->nullOnDelete();
            $table->string('plan_name', 60);                       // kept even if the plan is renamed or deleted
            $table->string('method', 10);                          // gateway | manual
            $table->string('channel', 60);                         // PKR_Easypaisa, or the account the user paid to
            $table->string('reference', 32)->unique();             // our order number (sent to the gateway)
            $table->unsignedInteger('amount');                     // whole rupees
            $table->string('status', 12)->default('pending')->index(); // pending | review | paid | rejected | failed
            $table->string('gateway_order_id', 64)->nullable();
            $table->string('transaction_id', 64)->nullable()->index(); // TID typed by the user, or the gateway's payId
            $table->string('sender_number', 30)->nullable();
            $table->string('sender_name', 80)->nullable();
            $table->string('proof_path')->nullable();              // screenshot, private disk
            $table->string('admin_note', 255)->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('reviewed_at')->nullable();
            $table->dateTime('paid_at')->nullable();
            $table->foreignId('subscription_id')->nullable()->constrained()->nullOnDelete();
            $table->string('ip_address', 45)->nullable();
            $table->json('meta')->nullable();                      // last gateway reply / callback
            $table->timestamps();
            $table->index(['user_id', 'status']);
        });

        // Gateway and manual-payment options live in settings (secret key encrypted).
        $now = now();
        foreach ([
            'pay.gateway_on' => '0',
            'pay.gateway_url' => 'https://payment.skpay.pro',
            'pay.gateway_methods' => 'PKR_Easypaisa,PKR_Jazzcash',
            'pay.callback_ip_check' => '1',
            'pay.callback_ips' => '43.204.164.219, 13.234.0.180, 13.204.112.37',
            'pay.manual_on' => '1',
            'pay.manual_proof' => '1',
        ] as $key => $value) {
            DB::table('settings')->insertOrIgnore(['key' => $key, 'value' => $value, 'created_at' => $now, 'updated_at' => $now]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('payments');
        DB::table('settings')->where('key', 'like', 'pay.%')->delete();
    }
};
