<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LoginActivity extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'created_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function label(): string
    {
        return match ($this->event) {
            'registered' => 'Account created',
            'login' => 'Logged in',
            'logout' => 'Logged out',
            'failed' => 'Wrong password attempt',
            'locked' => 'Too many attempts (locked)',
            'blocked_device' => 'Blocked: other device',
            'device_recovered' => 'Device re-verified',
            'device_bound' => 'Device linked',
            'device_change_requested' => 'Device change requested',
            'session_revoked' => 'Signed out (new login elsewhere)',
            'device_mismatch' => 'Signed out (device mismatch)',
            'device_cloned' => 'Signed out: account used on two devices',
            'password_changed' => 'Password changed',
            'admin_granted' => 'Made an admin',
            'device_added' => 'Extra device approved',
            'device_removed' => 'Extra device removed',
            'admin_removed' => 'Admin rights removed',
            'suspended' => 'Blocked: account suspended',
            default => ucfirst(str_replace('_', ' ', $this->event)),
        };
    }

    public function isWarning(): bool
    {
        return in_array($this->event, ['failed', 'locked', 'blocked_device', 'device_mismatch', 'suspended'], true);
    }
}
