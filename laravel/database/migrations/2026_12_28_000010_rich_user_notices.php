<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Richer notifications from admins: a style (offer, update, alert…), a longer message,
 * a picture, a button, one plan or one person as the audience, a popup on the next
 * app open, and an end date after which an offer disappears.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('user_notices', function (Blueprint $table) {
            $table->string('style', 10)->default('info')->after('kind');
            $table->text('details')->nullable()->after('body');
            $table->string('image', 60)->nullable()->after('details');
            $table->string('button', 30)->nullable()->after('url');
            $table->foreignId('plan_id')->nullable()->after('audience')->constrained()->nullOnDelete();
            $table->boolean('popup')->default(false)->after('button');
            $table->timestamp('expires_at')->nullable()->after('popup');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->unsignedBigInteger('popup_seen_id')->default(0)->after('notice_seen_id');
        });
    }

    public function down(): void
    {
        Schema::table('user_notices', function (Blueprint $table) {
            $table->dropConstrainedForeignId('plan_id');
            $table->dropColumn(['style', 'details', 'image', 'button', 'popup', 'expires_at']);
        });
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('popup_seen_id'));
    }
};
