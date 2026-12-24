<?php

use Illuminate\Support\Facades\Schedule;

// Admin commands live in app/Console/Commands (deepshot:*).

// Needs the server cron: * * * * * php /path/to/laravel/artisan schedule:run
Schedule::command('deepshot:cleanup')->daily();
