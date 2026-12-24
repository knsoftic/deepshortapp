<?php

namespace App\Providers;

use App\Models\DeviceChangeRequest;
use App\Support\Settings;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Image → template: words are read by Claude when the SDK and a key are set up
        $this->app->bind(\App\Services\ImageImport\TextReader::class, \App\Services\ImageImport\ConfiguredTextReader::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // @asset('assets/css/app.css') -> URL with ?v=<file time>, so browsers pick up new versions.
        Blade::directive('asset', fn (string $path) => "<?php echo e(asset({$path}).'?v='.@filemtime(public_path({$path}))); ?>");

        Paginator::defaultView('partials.pagination');
        Paginator::defaultSimpleView('partials.pagination');

        // Site texts ($site), the active colour theme ($skin) and the admin badge count, for every layout
        View::composer(['layouts.base', 'layouts.app', 'layouts.auth', 'pages.*', 'auth.*', 'errors.*'], function ($view) {
            $user = auth()->user();

            $view->with('site', Settings::all());
            $view->with('skin', Settings::themeFor($user, (bool) $user?->isAdmin() && request()->routeIs('admin.*')));

            if ($user?->isAdmin() && request()->routeIs('admin.*')) {
                static $pending = null;
                static $payments = null;
                $view->with('pendingDeviceCount', $pending ??= DeviceChangeRequest::where('status', 'pending')->count());
                $view->with('pendingPaymentCount', $payments ??= \App\Models\Payment::where('status', 'review')->count());
                static $chats = null;
                $view->with('unreadChatCount', $chats ??= \App\Models\ChatMessage::where('from_admin', false)->whereNull('read_at')->distinct()->count('user_id'));
            }
        });
    }
}
