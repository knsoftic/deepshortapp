<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('categories', function (Blueprint $table) {
            $table->id();
            $table->string('name', 60);
            $table->string('slug', 80)->unique();
            $table->string('icon', 30)->default('sparkle');
            $table->string('tone', 20)->default('violet');
            $table->unsignedInteger('sort')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        // Uploaded images and fonts. Files live in storage/app/private/assets (never public).
        Schema::create('assets', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 10)->index(); // image | font
            $table->string('name', 120);
            $table->string('path', 255);
            $table->string('mime', 60);
            $table->unsignedInteger('width')->nullable();
            $table->unsignedInteger('height')->nullable();
            $table->unsignedInteger('size');
            $table->timestamps();
        });

        // A main template (parent_id null) and its variants (parent_id = main template).
        Schema::create('templates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('parent_id')->nullable()->constrained('templates')->cascadeOnDelete();
            $table->foreignId('category_id')->nullable()->constrained()->nullOnDelete();
            $table->string('name', 120);
            $table->string('slug', 140)->unique();
            $table->string('description', 255)->nullable();
            $table->unsignedSmallInteger('width');
            $table->unsignedSmallInteger('height');
            $table->string('background', 9)->default('#ffffff');
            $table->json('layers');
            $table->string('status', 12)->default('draft')->index(); // draft | published
            $table->unsignedInteger('sort')->default(0);
            $table->timestamps();
        });

        // Images users generated from a template.
        Schema::create('designs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('template_id')->nullable()->constrained()->nullOnDelete();
            $table->string('title', 120);
            $table->json('values');
            $table->string('path', 255);
            $table->unsignedSmallInteger('width');
            $table->unsignedSmallInteger('height');
            $table->boolean('watermarked')->default(false);
            $table->timestamps();
        });

        $now = now();
        DB::table('categories')->insert(array_map(fn ($c) => $c + ['created_at' => $now, 'updated_at' => $now], [
            ['name' => 'Birthday', 'slug' => 'birthday', 'icon' => 'cake', 'tone' => 'pink', 'sort' => 1],
            ['name' => 'Eid', 'slug' => 'eid', 'icon' => 'moon', 'tone' => 'green', 'sort' => 2],
            ['name' => 'Wedding', 'slug' => 'wedding', 'icon' => 'heart', 'tone' => 'red', 'sort' => 3],
            ['name' => 'Quotes', 'slug' => 'quotes', 'icon' => 'quote', 'tone' => 'violet', 'sort' => 4],
            ['name' => 'Business', 'slug' => 'business', 'icon' => 'briefcase', 'tone' => 'blue', 'sort' => 5],
            ['name' => 'App UI', 'slug' => 'app-ui', 'icon' => 'phone', 'tone' => 'amber', 'sort' => 6],
        ]));
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('designs');
        Schema::dropIfExists('templates');
        Schema::dropIfExists('assets');
        Schema::dropIfExists('categories');
    }
};
