<?php

use Illuminate\Support\Facades\Schedule;

// Admin commands live in app/Console/Commands (deepshot:*).

// Needs the server cron: * * * * * php /path/to/laravel/artisan schedule:run
Schedule::command('deepshot:cleanup')->daily();

// Live chat: delete old messages and their files only if the admin chose a period (Site settings)
Schedule::call(fn () => \App\Services\ChatFiles::prune((int) \App\Support\Settings::get('contact.chat_keep')))->dailyAt('03:30')->name('chat-cleanup')->withoutOverlapping();
