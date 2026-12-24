<?php

namespace App\Providers;

use Illuminate\Support\Facades\Blade;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // @asset('assets/css/app.css') -> URL with ?v=<file time>, so browsers pick up new versions.
        Blade::directive('asset', fn (string $path) => "<?php echo e(asset({$path}).'?v='.@filemtime(public_path({$path}))); ?>");
    }
}
