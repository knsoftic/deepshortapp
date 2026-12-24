<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class UserNotice extends Model
{
    public const UPDATED_AT = null;

    /** Groups an admin can send to. */
    public const AUDIENCES = [
        'all' => 'Everyone',
        'paid' => 'Users with a paid plan',
        'free' => 'Users without a plan',
    ];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['done_at' => 'datetime'];
    }

    /** What this user may see: their own notices, and group notices for their group sent after they joined. */
    public function scopeFor(Builder $query, User $user, ?bool $paid = null): Builder
    {
        $paid ??= $user->activeSubscription() !== null;

        return $query->where(function (Builder $q) use ($user, $paid) {
            $q->where('user_id', $user->id)->orWhere(fn (Builder $g) => $g->whereNull('user_id')
                ->whereIn('audience', ['all', $paid ? 'paid' : 'free'])
                ->where('created_at', '>=', $user->created_at));
        });
    }

    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sent_by');
    }

    /** Chat replies replace each other on the phone; everything else shows on its own. */
    public function tag(): string
    {
        return $this->kind === 'chat' ? 'ds-chat' : 'ds-n-'.$this->id;
    }

    public function icon(): string
    {
        return ['chat' => 'chat', 'payment' => 'wallet', 'device' => 'phone', 'plan' => 'crown'][$this->kind] ?? 'sparkle';
    }
}
