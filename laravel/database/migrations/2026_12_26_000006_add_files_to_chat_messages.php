<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Chat messages can carry one picture or one voice note (files live in private storage). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('chat_messages', function (Blueprint $table) {
            $table->string('kind', 8)->default('text')->after('admin_id');   // text | image | voice
            $table->string('file_path')->nullable()->after('body');
            $table->string('file_mime', 40)->nullable()->after('file_path');
            $table->unsignedInteger('file_size')->nullable()->after('file_mime');
            $table->unsignedSmallInteger('width')->nullable()->after('file_size');
            $table->unsignedSmallInteger('height')->nullable()->after('width');
            $table->unsignedSmallInteger('duration')->nullable()->after('height'); // voice, seconds
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::table('chat_messages', function (Blueprint $table) {
            $table->dropIndex(['created_at']);
            $table->dropColumn(['kind', 'file_path', 'file_mime', 'file_size', 'width', 'height', 'duration']);
        });
    }
};
