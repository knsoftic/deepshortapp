<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Subscription extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function planModel(): BelongsTo
    {
        return $this->belongsTo(Plan::class, "plan_id");
    }

    public function planLabel(): string
    {
        return $this->planModel?->name ?? ucfirst($this->plan);
    }

    public function daysLeft(): int
    {
        return max(0, (int) ceil(now()->diffInHours($this->ends_at, false) / 24));
    }

    /** "25 minutes left", "5 hours left", "12 days left" — short plans show hours and minutes. */
    public function timeLeft(): string
    {
        $minutes = max(0, (int) ceil(now()->diffInSeconds($this->ends_at, false) / 60));

        return match (true) {
            $minutes < 60 => $minutes.' '.($minutes === 1 ? 'minute' : 'minutes').' left',
            $minutes < 2880 => ($h = (int) ceil($minutes / 60)).' '.($h === 1 ? 'hour' : 'hours').' left',
            default => $this->daysLeft().' days left',
        };
    }

    public function timeLeftShort(): string
    {
        $minutes = max(0, (int) ceil(now()->diffInSeconds($this->ends_at, false) / 60));

        return match (true) {
            $minutes < 60 => $minutes.'m left',
            $minutes < 2880 => (int) ceil($minutes / 60).'h left',
            default => $this->daysLeft().'d left',
        };
    }
}
