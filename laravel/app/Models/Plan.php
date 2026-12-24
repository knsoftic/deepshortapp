<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Plan extends Model
{
    protected $guarded = ['id', 'is_free'];

    protected function casts(): array
    {
        return [
            'price' => 'integer',
            'days' => 'integer',
            'is_free' => 'boolean',
            'is_active' => 'boolean',
            'watermark' => 'boolean',
        ];
    }

    /** Only main templates are linked; their style variants come with them. */
    public function templates(): BelongsToMany
    {
        return $this->belongsToMany(Template::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function subscriptions(): HasMany
    {
        return $this->hasMany(Subscription::class);
    }

    public function scopeOrdered(Builder $query): Builder
    {
        return $query->orderBy('sort')->orderBy('price');
    }

    /** Paid plans users can buy. */
    public function scopeForSale(Builder $query): Builder
    {
        return $query->where('is_free', false)->where('is_active', true)->ordered();
    }

    public static function free(): self
    {
        return self::where('is_free', true)->firstOrFail();
    }

    /** @return list<string> */
    public function featureList(): array
    {
        return array_values(array_filter(array_map('trim', explode("\n", (string) $this->features))));
    }

    public function priceLabel(): string
    {
        return $this->price > 0 ? 'Rs '.number_format($this->price) : 'Free';
    }

    public function lengthLabel(): string
    {
        return match (true) {
            $this->days === 0 => 'No time limit',
            $this->days === 1 => '1 day',
            $this->days % 30 === 0 => ($this->days / 30).' month'.($this->days > 30 ? 's' : ''),
            $this->days % 7 === 0 => ($this->days / 7).' week'.($this->days > 7 ? 's' : ''),
            default => $this->days.' days',
        };
    }
}
