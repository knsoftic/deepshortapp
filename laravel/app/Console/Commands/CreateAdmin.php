<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Support\Admins;
use App\Support\Phone;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;

/**
 * Create the first admin (used by install.sh). Asks for a name, WhatsApp number and password;
 * the password is typed hidden and never shown or logged. The first admin becomes the main admin.
 */
class CreateAdmin extends Command
{
    protected $signature = 'deepshot:create-admin {--name= : Full name} {--whatsapp= : WhatsApp number, e.g. 03001234567} {--if-none : Do nothing when an admin already exists}';

    protected $description = 'Create an admin account (the first one becomes the main admin)';

    public function handle(): int
    {
        if ($this->option('if-none') && User::where('role', 'admin')->exists()) {
            $this->info('An admin account already exists.');

            return self::SUCCESS;
        }

        $name = trim((string) ($this->option('name') ?: $this->ask('Admin name')));
        $whatsapp = Phone::normalize((string) ($this->option('whatsapp') ?: $this->ask('Admin WhatsApp number (e.g. 03001234567 or +923001234567)')));

        $existing = $whatsapp ? User::findByWhatsapp($whatsapp) : null;
        if ($existing) {
            if (! $this->confirm("{$existing->name} already has this number. Make that account an admin?", true)) {
                return self::FAILURE;
            }
            if ($this->confirm('Also set a new password for this account (forgotten password)?', false)) {
                $password = $this->newPassword();
                if ($password === null) {
                    return self::FAILURE;
                }
                $existing->forceFill(['password' => $password, 'session_key' => null])->save();
                $this->info('New password saved. Any open session of this account is signed out.');
            }
            $this->promote($existing);

            return self::SUCCESS;
        }

        $password = (string) $this->secret('Password (8+ characters with upper and lower case letters and a number)');
        $again = (string) $this->secret('Type the password again');

        $check = Validator::make(
            ['name' => $name, 'whatsapp' => $whatsapp, 'password' => $password, 'password_confirmation' => $again],
            [
                'name' => ['required', 'string', 'max:60'],
                'whatsapp' => ['required', 'regex:/^\+[1-9]\d{7,14}$/'],
                'password' => ['required', 'string', 'max:128', 'confirmed', Password::min(8)->letters()->mixedCase()->numbers()],
            ],
            ['whatsapp.required' => 'Enter a valid WhatsApp number.', 'whatsapp.regex' => 'Enter a valid WhatsApp number.']
        );

        if ($check->fails()) {
            foreach ($check->errors()->all() as $error) {
                $this->error($error);
            }

            return self::FAILURE;
        }

        $user = User::forceCreate(['name' => $name, 'whatsapp' => $whatsapp, 'password' => $password, 'role' => 'user', 'status' => 'active']);
        $this->promote($user);

        return self::SUCCESS;
    }

    /** Ask for a password twice (hidden) and check it like the sign-up form does. */
    private function newPassword(): ?string
    {
        $password = (string) $this->secret('New password (8+ characters with upper and lower case letters and a number)');
        $check = Validator::make(
            ['password' => $password, 'password_confirmation' => (string) $this->secret('Type it again')],
            ['password' => ['required', 'string', 'max:128', 'confirmed', Password::min(8)->letters()->mixedCase()->numbers()]]
        );
        if ($check->fails()) {
            foreach ($check->errors()->all() as $error) {
                $this->error($error);
            }

            return null;
        }

        return $password;
    }

    private function promote(User $user): void
    {
        $user->forceFill(['role' => 'admin', 'status' => 'active'])->save();

        if (! User::where('role', 'admin')->whereKeyNot($user->id)->exists()) {
            Admins::setOwner($user);
            $this->info("{$user->name} ({$user->whatsapp}) is now the main admin.");
        } else {
            $this->info("{$user->name} ({$user->whatsapp}) is now an admin.");
        }
        $this->line('Log in on the site with this WhatsApp number. The first phone or computer you log in from becomes this account\'s device.');
    }
}
