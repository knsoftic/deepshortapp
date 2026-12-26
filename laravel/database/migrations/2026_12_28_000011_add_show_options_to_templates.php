<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** The admin chooses per template whether users get the "Show 6 options" button. */
    public function up(): void
    {
        Schema::table('templates', function (Blueprint $table) {
            $table->boolean('show_options')->default(true)->after('status');
        });
    }

    public function down(): void
    {
        Schema::table('templates', function (Blueprint $table) {
            $table->dropColumn('show_options');
        });
    }
};