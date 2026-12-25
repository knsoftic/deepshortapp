<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Categories can show an uploaded picture or logo (instead of the icon) and a short line under the name. */
    public function up(): void
    {
        Schema::table('categories', function (Blueprint $table) {
            $table->string('image', 120)->nullable()->after('tone');
            $table->string('subtitle', 80)->nullable()->after('name');
        });
    }

    public function down(): void
    {
        Schema::table('categories', function (Blueprint $table) {
            $table->dropColumn(['image', 'subtitle']);
        });
    }
};
