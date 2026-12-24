<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Plans are managed by the admin: price, length and which templates they include.
 * The Free plan is given to every account without payment; its templates are free.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('plans', function (Blueprint $table) {
            $table->id();
            $table->string('name', 60);
            $table->string('slug', 60)->unique();
            $table->unsignedInteger('price')->default(0);       // whole rupees
            $table->unsignedSmallInteger('days')->default(30);  // 0 = never ends (Free plan)
            $table->boolean('is_free')->default(false);
            $table->boolean('is_active')->default(true);
            $table->boolean('watermark')->default(false);       // images made through this plan carry a watermark
            $table->text('features')->nullable();               // one per line
            $table->unsignedSmallInteger('sort')->default(0);
            $table->timestamps();
        });

        Schema::create('plan_template', function (Blueprint $table) {
            $table->foreignId('plan_id')->constrained()->cascadeOnDelete();
            $table->foreignId('template_id')->constrained()->cascadeOnDelete();
            $table->primary(['plan_id', 'template_id']);
        });

        Schema::table('subscriptions', function (Blueprint $table) {
            $table->foreignId('plan_id')->nullable()->after('user_id')->constrained()->nullOnDelete();
        });

        // Start with the plans the app had before, so nothing changes for current subscribers.
        $price = function (string $key, int $fallback): int {
            $value = DB::table('settings')->where('key', $key)->value('value');
            $digits = preg_replace('/\D/', '', (string) $value);

            return $digits !== '' ? (int) $digits : $fallback;
        };
        $now = now();
        $features = "All templates in this plan\nHD downloads without a watermark\n2x and 3x sizes\nDesigns saved in your account";

        DB::table('plans')->insert([
            ['name' => 'Free', 'slug' => 'free', 'price' => 0, 'days' => 0, 'is_free' => true, 'is_active' => true, 'watermark' => true,
                'features' => "Free templates\nWatermarked images", 'sort' => 0, 'created_at' => $now, 'updated_at' => $now],
            ['name' => 'Weekly', 'slug' => 'weekly', 'price' => $price('plans.weekly_price', 299), 'days' => 7, 'is_free' => false, 'is_active' => true, 'watermark' => false,
                'features' => $features, 'sort' => 1, 'created_at' => $now, 'updated_at' => $now],
            ['name' => 'Monthly', 'slug' => 'monthly', 'price' => $price('plans.monthly_price', 899), 'days' => 30, 'is_free' => false, 'is_active' => true, 'watermark' => false,
                'features' => $features, 'sort' => 2, 'created_at' => $now, 'updated_at' => $now],
        ]);

        $paid = DB::table('plans')->where('is_free', false)->pluck('id', 'slug');
        foreach ($paid as $slug => $id) {
            DB::table('subscriptions')->where('plan', $slug)->update(['plan_id' => $id]);
        }

        // Existing templates stay available to paying users; the admin picks the free ones.
        $templates = DB::table('templates')->whereNull('parent_id')->pluck('id');
        foreach ($paid as $id) {
            DB::table('plan_template')->insert($templates->map(fn ($t) => ['plan_id' => $id, 'template_id' => $t])->all());
        }
    }

    public function down(): void
    {
        Schema::table('subscriptions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('plan_id');
        });
        Schema::dropIfExists('plan_template');
        Schema::dropIfExists('plans');
    }
};
