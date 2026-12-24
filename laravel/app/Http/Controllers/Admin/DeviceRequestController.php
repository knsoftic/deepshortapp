<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\DeviceChangeRequest;
use App\Security\DeviceGuard;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

class DeviceRequestController extends Controller
{
    public function index(): View
    {
        $pending = DeviceChangeRequest::with('user')->where('status', 'pending')->latest()->get();
        $recent = DeviceChangeRequest::with('user')->where('status', '!=', 'pending')->latest('resolved_at')->limit(15)->get();

        $shortId = fn (?string $hash) => $hash ? DeviceGuard::shortId($hash) : '';

        return view('admin.devices', compact('pending', 'recent', 'shortId'));
    }

    public function approve(DeviceChangeRequest $deviceRequest): RedirectResponse
    {
        abort_unless($deviceRequest->status === 'pending', 404);
        $deviceRequest->load('user')->approve();

        return back()->with('status', "{$deviceRequest->user->email} moved to {$deviceRequest->device_label}.");
    }

    public function reject(DeviceChangeRequest $deviceRequest): RedirectResponse
    {
        abort_unless($deviceRequest->status === 'pending', 404);
        $deviceRequest->reject();

        return back()->with('status', 'Request rejected.');
    }
}
