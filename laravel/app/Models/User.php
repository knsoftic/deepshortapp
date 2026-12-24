<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class User extends Authenticatable
{
    /** @use HasFactory<\Database\Factories\UserFactory> */
    use HasFactory, Notifiable;

    /**
     * The attributes that are mass assignable.
     *
     * Security fields (role, status, device_*, session_key) are deliberately
     * left out so they can only be changed with forceFill().
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'whatsapp',
        'password',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
        'device_hash',
        'device_fp_hash',
        'device_next_hash',
        'device_prev_hash',
        'session_key',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'device_bound_at' => 'datetime',
            'device_rotated_at' => 'datetime',
            'last_login_at' => 'datetime',
            'password_changed_at' => 'datetime',
            'password' => 'hashed',
        ];
    }

    public function subscriptions(): HasMany
    {
        return $this->hasMany(Subscription::class);
    }

    public function loginActivities(): HasMany
    {
        return $this->hasMany(LoginActivity::class);
    }

    public function designs(): HasMany
    {
        return $this->hasMany(Design::class);
    }

    /** Extra devices an admin approved (the first device is on this row). */
    public function extraDevices(): HasMany
    {
        return $this->hasMany(UserDevice::class)->orderBy('id');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function activeSubscription(): ?Subscription
    {
        return $this->subscriptions()
            ->where('status', 'active')
            ->where('ends_at', '>', now())
            ->orderByDesc('ends_at')
            ->first();
    }

    /** Unlink the device; the next successful login binds a new one. */
    public function resetDevice(): void
    {
        $this->forceFill([
            'device_hash' => null,
            'device_fp_hash' => null,
            'device_label' => null,
            'device_bound_at' => null,
            'device_next_hash' => null,
            'device_prev_hash' => null,
            'device_rotation_ip' => null,
            'device_rotated_at' => null,
            'session_key' => null,
        ])->save();
    }

    public static function findByWhatsapp(?string $number): ?self
    {
        $number = \App\Support\Phone::normalize($number);

        return $number === null ? null : self::where('whatsapp', $number)->first();
    }

    public function isAdmin(): bool
    {
        return $this->role === 'admin';
    }

    public function isActive(): bool
    {
        return $this->status === 'active';
    }

    public function initials(): string
    {
        $parts = preg_split('/\s+/', trim($this->name)) ?: [];
        $letters = array_map(fn ($p) => mb_substr($p, 0, 1), array_slice($parts, 0, 2));

        return mb_strtoupper(implode('', $letters)) ?: 'U';
    }
}
