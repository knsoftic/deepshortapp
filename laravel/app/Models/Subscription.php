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
}
