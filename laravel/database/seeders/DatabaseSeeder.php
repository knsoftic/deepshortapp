<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database.
     *
     * Creates the demo account from DEMO_WHATSAPP / DEMO_PASSWORD in .env,
     * on a local machine only. Its device binds on first login.
     */
    public function run(): void
    {
        $number = \App\Support\Phone::normalize(env('DEMO_WHATSAPP'));
        $password = env('DEMO_PASSWORD');

        if (! app()->environment('local') || ! $number || ! $password) {
            $this->command?->warn('Skipped demo user (local only, needs DEMO_WHATSAPP and DEMO_PASSWORD).');

            return;
        }

        User::updateOrCreate(
            ['whatsapp' => $number],
            ['name' => 'Demo User', 'password' => $password],
        );
    }
}
