<?php

use Illuminate\Support\Facades\Schedule;

// Admin commands live in app/Console/Commands (deepshot:*).

// Needs the server cron: * * * * * php /path/to/laravel/artisan schedule:run
Schedule::command('deepshot:cleanup')->daily();

// Live chat: delete old messages and their files only if the admin chose a period (Site settings)
Schedule::call(fn () => \App\Services\ChatFiles::prune((int) \App\Support\Settings::get('contact.chat_keep')))->dailyAt('03:30')->name('chat-cleanup')->withoutOverlapping();

// Database backups (Admin → Backups): every day at the time the main admin picked; keeps the newest few
Schedule::call(fn () => \App\Services\Backups::run())->dailyAt(\App\Services\Backups::time())
    ->when(fn () => \App\Services\Backups::enabled())->name('db-backup')->withoutOverlapping(60);
// Files backup (pictures, fonts, chat files, receipts): every day or every Sunday, 30 minutes later
Schedule::call(fn () => \App\Services\Backups::runFiles())->dailyAt(substr(\App\Services\Backups::time(), 0, 3).'30')
    ->when(fn () => \App\Services\Backups::filesDue())->name('files-backup')->withoutOverlapping(120);

// Notifications: finish big sends (a minute at most each run), plan-ending reminders, keep 90 days
Schedule::call(fn () => \App\Services\Push\Notices::deliver(50))->everyMinute()->name('push-delivery')->withoutOverlapping(5);
Schedule::call(fn () => \App\Services\Push\Notices::planReminders())->dailyAt('11:00')->name('plan-reminders')->withoutOverlapping();
Schedule::call(fn () => \App\Services\Push\Notices::prune())->dailyAt('03:45')->name('notice-cleanup')->withoutOverlapping();
