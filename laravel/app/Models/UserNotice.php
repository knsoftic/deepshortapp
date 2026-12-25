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

    /** Looks an admin can give a notification: label, icon. */
    public const STYLES = [
        'info' => ['Update', 'sparkle'],
        'offer' => ['Offer', 'gift'],
        'new' => ['New templates', 'star'],
        'alert' => ['Important', 'alert'],
        'success' => ['Good news', 'check'],
    ];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['done_at' => 'datetime', 'expires_at' => 'datetime', 'popup' => 'boolean'];
    }

    /** What this user may see: their own notices, and group notices for their group sent after they joined. */
    public function scopeFor(Builder $query, User $user): Builder
    {
        $planId = $user->activeSubscription()?->plan_id;

        return $query->where(function (Builder $q) use ($user, $planId) {
            $q->where('user_id', $user->id)->orWhere(fn (Builder $g) => $g->whereNull('user_id')
                ->where('created_at', '>=', $user->created_at)
                ->where(fn (Builder $a) => $a->whereIn('audience', ['all', $planId ? 'paid' : 'free'])
                    ->when($planId, fn (Builder $p) => $p->orWhere(fn (Builder $one) => $one->where('audience', 'plan')->where('plan_id', $planId)))));
        })->where(fn (Builder $q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()));
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    public function imageUrl(): ?string
    {
        return $this->image ? route('notice.image', $this->image) : null;
    }

    public function styleLabel(): string
    {
        return self::STYLES[$this->style][0] ?? 'Update';
    }

    /** Who an admin's notification went to, in words. */
    public function audienceLabel(): string
    {
        return match (true) {
            $this->user_id !== null => 'One person',
            $this->audience === 'plan' => ($this->plan?->name ?? 'A removed plan').' plan',
            default => self::AUDIENCES[$this->audience] ?? $this->audience,
        };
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
        return ['chat' => 'chat', 'payment' => 'wallet', 'device' => 'phone', 'plan' => 'crown'][$this->kind] ?? (self::STYLES[$this->style][1] ?? 'sparkle');
    }
}
