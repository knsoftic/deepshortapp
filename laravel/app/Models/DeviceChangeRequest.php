<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DeviceChangeRequest extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['device_hash', 'device_fp_hash'];

    protected function casts(): array
    {
        return [
            'resolved_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** Add the requested device next to the ones the account already has. */
    public function approveAsExtra(?User $admin = null): UserDevice
    {
        $device = $this->user->extraDevices()->create([
            'device_hash' => $this->device_hash,
            'device_fp_hash' => $this->device_fp_hash,
            'device_label' => $this->device_label,
            'device_bound_at' => now(),
            'device_rotated_at' => now(),
            'approved_by' => $admin?->id,
        ]);

        $this->update(['status' => 'approved', 'type' => 'add', 'resolved_at' => now()]);

        return $device;
    }

    /** Move the account to the requested device. The old device is signed out on its next request. */
    public function approve(): void
    {
        $this->user->forceFill([
            'device_hash' => $this->device_hash,
            'device_fp_hash' => $this->device_fp_hash,
            'device_label' => $this->device_label,
            'device_bound_at' => now(),
            'device_next_hash' => null,
            'device_prev_hash' => null,
            'device_rotation_ip' => null,
            'device_rotated_at' => now(),
            'session_key' => null,
        ])->save();

        $this->update(['status' => 'approved', 'type' => 'move', 'resolved_at' => now()]);
    }

    public function typeLabel(): string
    {
        return $this->type === 'add' ? 'Use on this device too' : 'Move to this device';
    }

    public function reject(): void
    {
        $this->update(['status' => 'rejected', 'resolved_at' => now()]);
    }
}
