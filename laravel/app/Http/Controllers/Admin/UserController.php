<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Security\DeviceGuard;
use App\Services\Push\AdminAlerts;
use App\Services\Subscriptions;
use App\Support\Admins;
use App\Support\Phone;
use App\Security\Activity;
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
            'extraDevices' => $user->extraDevices()->get(),
        ]);
    }

    public function grant(Request $request, User $user): RedirectResponse
    {
        $data = $request->validate([
            'plan' => ['required', Rule::exists('plans', 'id')->where('is_free', 0)],
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        $subscription = Subscriptions::grant($user, \App\Models\Plan::findOrFail($data['plan']), $data['note'] ?? null);

        return back()->with('status', "{$subscription->planLabel()} plan active until {$subscription->ends_at->format('d M Y')}.");
    }

    /** Any paid plan for a limited time: 1 hour, 1 day, 1 week or a custom length. */
    public function grantTimed(Request $request, User $user): RedirectResponse
    {
        $data = $request->validate([
            'plan' => ['required', Rule::exists('plans', 'id')->where('is_free', 0)],
            'length' => ['required', 'in:60,180,360,720,1440,4320,10080,20160,43200,custom'],
            'amount' => ['nullable', 'required_if:length,custom', 'integer', 'min:1', 'max:525600'],
            'unit' => ['nullable', 'required_if:length,custom', 'in:minutes,hours,days,weeks'],
            'note' => ['nullable', 'string', 'max:120'],
        ]);

        $minutes = $data['length'] === 'custom'
            ? (int) $data['amount'] * ['minutes' => 1, 'hours' => 60, 'days' => 1440, 'weeks' => 10080][$data['unit']]
            : (int) $data['length'];
        if ($minutes > Subscriptions::MAX_TIMED_MINUTES) {
            return back()->withErrors(['amount' => 'At most one year at a time.'])->withInput();
        }

        $plan = \App\Models\Plan::findOrFail($data['plan']);
        $subscription = Subscriptions::grantFor($user, $plan, $minutes, isset($data['note']) ? strip_tags($data['note']) : null);
        $length = Subscriptions::lengthLabel($minutes);

        \App\Services\Push\Notices::toUser($user, 'plan', "{$plan->name} plan unlocked for {$length}",
            'You can use its templates until '.$subscription->ends_at->setTimezone('Asia/Karachi')->format('d M, g:i A').' (Pakistan time). Enjoy!', route('templates', [], false));

        return back()->with('status', "{$plan->name} given for {$length}, until ".$subscription->ends_at->setTimezone('Asia/Karachi')->format('d M Y, g:i A').' Pakistan time.');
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
        if ($reason = Admins::blockReason($request->user(), $user)) {
            return back()->withErrors(['account' => $reason]);
        }

        $user->forceFill([
            'status' => $request->input('status'),
            'session_key' => $request->input('status') === 'suspended' ? null : $user->session_key,
        ])->save();

        return back()->with('status', $request->input('status') === 'suspended' ? 'Account suspended and signed out.' : 'Account activated.');
    }

    public function role(Request $request, User $user): RedirectResponse
    {
        $request->validate(['role' => ['required', Rule::in(['admin', 'user'])]]);

        if ($request->input('role') === 'admin') {
            return $this->makeAdmin($request, $user);
        }

        if ($reason = Admins::blockReason($request->user(), $user)) {
            return back()->withErrors(['account' => $reason]);
        }
        if (! $user->isAdmin()) {
            return back();
        }

        $user->forceFill(['role' => 'user'])->save();
        Activity::log($request, 'admin_removed', $user);
        AdminAlerts::send('admin', 'Admin removed: '.$user->name, 'By '.$request->user()->name.' · '.Phone::display($user->whatsapp), route('admin.admins', [], false));

        return back()->with('status', $user->name.' is no longer an admin.');
    }

    /** Everyone with admin rights, and a form to add one by WhatsApp number. */
    public function admins(Request $request): View
    {
        return view('admin.users.admins', [
            'admins' => User::where('role', 'admin')->orderBy('id')->get(),
            'ownerId' => Admins::ownerId(),
            'isOwner' => Admins::isOwner($request->user()),
            'lastSeen' => \App\Models\LoginActivity::whereIn('user_id', User::where('role', 'admin')->select('id'))->where('event', 'login')->groupBy('user_id')->selectRaw('user_id, max(created_at) as at')->pluck('at', 'user_id'),
        ]);
    }

    public function addAdmin(Request $request): RedirectResponse
    {
        $request->validate(['whatsapp' => ['required', 'string', 'max:30']]);
        $user = User::findByWhatsapp($request->input('whatsapp'));

        if ($user === null) {
            return back()->withInput()->withErrors(['whatsapp' => 'No account uses this WhatsApp number. Ask them to sign up first.']);
        }

        return $this->makeAdmin($request, $user);
    }

    private function makeAdmin(Request $request, User $user): RedirectResponse
    {
        if ($user->isAdmin()) {
            return back()->with('status', $user->name.' is already an admin.');
        }
        if (! $user->isActive()) {
            return back()->withInput()->withErrors(['whatsapp' => 'This account is suspended. Activate it first.', 'account' => 'This account is suspended. Activate it first.']);
        }

        $user->forceFill(['role' => 'admin'])->save();
        Admins::forget();
        Activity::log($request, 'admin_granted', $user);
        AdminAlerts::send('admin', 'New admin: '.$user->name, 'Added by '.$request->user()->name.' · '.Phone::display($user->whatsapp), route('admin.admins', [], false));

        return back()->with('status', $user->name.' is now an admin.');
    }
}
