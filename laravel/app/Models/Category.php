<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Category extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }

    public function templates(): HasMany
    {
        return $this->hasMany(Template::class);
    }

    /** Picture or logo address for <img> (null: show the icon). */
    public function imageUrl(): ?string
    {
        return $this->image ? route('category.image', ['category' => $this, 'v' => substr($this->image, 0, 8)]) : null;
    }

    /** Adds live_count: how many live main templates users can open in each category. */
    public function scopeWithLiveCount(Builder $query): Builder
    {
        return $query->withCount(['templates as live_count' => fn ($q) => $q->whereNull('parent_id')->where('status', 'published')]);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true)->orderBy('sort')->orderBy('name');
    }
}
