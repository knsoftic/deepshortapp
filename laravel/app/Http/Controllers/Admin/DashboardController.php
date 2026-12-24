<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Design;
use App\Models\DeviceChangeRequest;
use App\Models\Subscription;
use App\Models\Template;
use App\Models\User;
use App\Services\Backups;
use App\Support\Admins;
use App\Support\Settings;
use Illuminate\View\View;

class DashboardController extends Controller
{
    public function index(): View
    {
        // Backup health, for the main admin only (only they can open Backups)
        $backup = null;
        if (Admins::isOwner(auth()->user())) {
            $lastAt = (int) Settings::raw('backup.last_at');
            $backup = [
                'count' => count(Backups::list()),
                'lastAt' => $lastAt,
                'failed' => Settings::raw('backup.last_error') !== '' && (int) Settings::raw('backup.last_error_at') > $lastAt,
                'enabled' => Backups::enabled(),
            ];
        }

        return view('admin.dashboard', [
            'backup' => $backup,
            'stats' => [
                ['label' => 'Users', 'value' => User::count(), 'icon' => 'user', 'route' => 'admin.users.index'],
                ['label' => 'Active plans', 'value' => Subscription::where('status', 'active')->where('ends_at', '>', now())->distinct('user_id')->count('user_id'), 'icon' => 'crown', 'route' => 'admin.users.index'],
                ['label' => 'Live templates', 'value' => Template::published()->count(), 'icon' => 'grid', 'route' => 'admin.templates.index'],
                ['label' => 'Designs made', 'value' => Design::count(), 'icon' => 'image', 'route' => null],
            ],
            'pendingDevices' => DeviceChangeRequest::where('status', 'pending')->count(),
            'drafts' => Template::where('status', 'draft')->count(),
            'recentUsers' => User::latest()->limit(6)->get(),
            'recentTemplates' => Template::with('category')->latest('updated_at')->limit(6)->get(),
        ]);
    }
}
