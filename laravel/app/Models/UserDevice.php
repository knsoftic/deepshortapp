<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An extra device the admin approved for an account. Its columns are named like the
 * device columns on users, so DeviceGuard treats both the same way.
 */
class UserDevice extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['device_hash', 'device_fp_hash', 'device_next_hash', 'device_prev_hash', 'session_key'];

    protected function casts(): array
    {
        return [
            'device_bound_at' => 'datetime',
            'device_rotated_at' => 'datetime',
            'last_used_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
