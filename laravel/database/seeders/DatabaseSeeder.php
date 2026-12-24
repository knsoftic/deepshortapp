<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database.
     *
     * Creates the demo account from DEMO_EMAIL / DEMO_PASSWORD in .env,
     * on a local machine only. Its device binds on first login.
     */
    public function run(): void
    {
        $email = env('DEMO_EMAIL');
        $password = env('DEMO_PASSWORD');

        if (! app()->environment('local') || ! $email || ! $password) {
            $this->command?->warn('Skipped demo user (local only, needs DEMO_EMAIL and DEMO_PASSWORD).');

            return;
        }

        User::updateOrCreate(
            ['email' => strtolower($email)],
            ['name' => 'Demo User', 'password' => $password],
        );
    }
}
