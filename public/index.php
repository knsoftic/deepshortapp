<?php

use Illuminate\Foundation\Application;
use Illuminate\Http\Request;

define('LARAVEL_START', microtime(true));

// All framework and backend code lives in ../laravel (never web-accessible).
// On cPanel these public files are copied into ~/public_html and the app is in ~/deepshot/laravel.
// install.sh writes deepshot-path.php next to this file when the app is somewhere else.
$laravel = dirname(__DIR__).'/laravel';
if (! is_dir($laravel)) {
    $laravel = dirname(__DIR__).'/deepshot/laravel';
}
if (! is_dir($laravel) && is_file(__DIR__.'/deepshot-path.php')) {
    $laravel = (string) require __DIR__.'/deepshot-path.php';
}

// Determine if the application is in maintenance mode...
if (file_exists($maintenance = $laravel.'/storage/framework/maintenance.php')) {
    require $maintenance;
}

// Register the Composer autoloader...
require $laravel.'/vendor/autoload.php';

// Bootstrap Laravel and handle the request...
/** @var Application $app */
$app = require_once $laravel.'/bootstrap/app.php';

$app->handleRequest(Request::capture());
