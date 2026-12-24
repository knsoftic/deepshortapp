<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * - templates.fields: the inputs a user fills in (name, phone, address, photo…).
 *   Text layers use them as {{key}}; photo/image layers are bound to image inputs.
 * - template_versions: a snapshot on every save, so the admin can go back.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('templates', function (Blueprint $table) {
            $table->json('fields')->nullable()->after('background');
        });

        Schema::create('template_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('template_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->char('hash', 40);
            $table->longText('design');
            $table->timestamp('created_at')->nullable();

            $table->index(['template_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('template_versions');

        Schema::table('templates', function (Blueprint $table) {
            $table->dropColumn('fields');
        });
    }
};
