<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Security\DeviceGuard;
use App\Services\Subscriptions;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class UserController extends Controller
{
    public function index(Request $request): View
    {
        $search = trim((string) $request->query('q', ''));
        $filter = $request->query('filter');

        $users = User::query()
            ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q
                ->where('whatsapp', 'like', '%'.addcslashes(preg_replace('/\D/', '', $search) ?: $search, '%_').'%')
                ->orWhere('name', 'like', '%'.addcslashes($search, '%_').'%')))
            ->when($filter === 'subscribed', fn ($q) => $q->whereHas('subscriptions', fn ($s) => $s->where('status', 'active')->where('ends_at', '>', now())))
            ->when($filter === 'free', fn ($q) => $q->whereDoesntHave('subscriptions', fn ($s) => $s->where('status', 'active')->where('ends_at', '>', now())))
            ->when($filter === 'suspended', fn ($q) => $q->where('status', 'suspended'))
            ->when($filter === 'admins', fn ($q) => $q->where('role', 'admin'))
            ->latest()
            ->paginate(25)
            ->withQueryString();

        return view('admin.users.index', compact('users', 'search', 'filter'));
    }

    public function show(User $user): View
    {
        return view('admin.users.show', [
            'user' => $user,
            'subscription' => $user->activeSubscription(),
            'history' => $user->subscriptions()->latest()->limit(10)->get(),
            'activities' => $user->loginActivities()->latest('created_at')->limit(12)->get(),
            'designCount' => $user->designs()->count(),
            'deviceId' => $user->device_hash ? DeviceGuard::shortId($user->device_hash) : null,
            'plans' => \App\Models\Plan::where('is_free', false)->ordered()->get(),
            'payments' => $user->payments()->latest()->limit(10)->get(),
        ]);
    }

    public function grant(Request $request, User $user): RedirectResponse
    {
        $data = $request->validate([
            'plan' => ['required', Rule::exists('plans', 'id')->where('is_free', false)],
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        $subscription = Subscriptions::grant($user, \App\Models\Plan::findOrFail($data['plan']), $data['note'] ?? null);

        return back()->with('status', "{$subscription->planLabel()} plan active until {$subscription->ends_at->format('d M Y')}.");
    }

    public function cancel(User $user): RedirectResponse
    {
        Subscriptions::cancel($user);

        return back()->with('status', 'Subscription cancelled.');
    }

    public function resetDevice(User $user): RedirectResponse
    {
        $user->resetDevice();

        return back()->with('status', 'Device unlinked. The next login will lock the account to the new device.');
    }

    public function status(Request $request, User $user): RedirectResponse
    {
        $request->validate(['status' => ['required', Rule::in(['active', 'suspended'])]]);
        abort_if($user->is($request->user()), 422, 'You cannot suspend yourself.');

        $user->forceFill([
            'status' => $request->input('status'),
            'session_key' => $request->input('status') === 'suspended' ? null : $user->session_key,
        ])->save();

        return back()->with('status', $request->input('status') === 'suspended' ? 'Account suspended and signed out.' : 'Account activated.');
    }

    public function role(Request $request, User $user): RedirectResponse
    {
        $request->validate(['role' => ['required', Rule::in(['admin', 'user'])]]);
        abort_if($user->is($request->user()), 422, 'You cannot change your own role.');

        $user->forceFill(['role' => $request->input('role')])->save();

        return back()->with('status', $request->input('role') === 'admin' ? 'User is now an admin.' : 'Admin rights removed.');
    }
}
