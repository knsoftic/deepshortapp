<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * A design made of layers (text, image, shape, photo slot, video frame).
 * The layer JSON never leaves the server for normal users; they only see
 * the field definitions and rendered images.
 */
class Template extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['layers'];

    protected function casts(): array
    {
        return [
            'layers' => 'array',
            'fields' => 'array',
            'show_options' => 'boolean',
        ];
    }

    public function versions(): HasMany
    {
        return $this->hasMany(TemplateVersion::class)->latest('id');
    }

    /** The full design as the renderer, editor and exports use it. */
    public function design(): array
    {
        return [
            'width' => $this->width,
            'height' => $this->height,
            'background' => $this->background,
            'fields' => $this->fields ?? [],
            'layers' => $this->layers ?? [],
        ];
    }

    /** Keep a snapshot of the current design (skipped when nothing changed since the last one). */
    public function snapshot(?User $user = null): void
    {
        $json = json_encode($this->design());
        $hash = sha1($json);

        if ($this->versions()->value('hash') === $hash) {
            return;
        }

        $this->versions()->create(['user_id' => $user?->id, 'hash' => $hash, 'design' => $this->design(), 'created_at' => now()]);

        $old = $this->versions()->skip(TemplateVersion::KEEP)->take(1000)->pluck('id');
        if ($old->isNotEmpty()) {
            TemplateVersion::whereIn('id', $old)->delete();
        }
    }

    /** A new main template goes into every paid plan; the admin can take it out in Plans. */
    protected static function booted(): void
    {
        static::created(function (Template $template) {
            if ($template->parent_id === null) {
                $template->plans()->syncWithoutDetaching(Plan::where('is_free', false)->pluck('id')->all());
            }
        });
    }

    public function plans(): \Illuminate\Database\Eloquent\Relations\BelongsToMany
    {
        return $this->belongsToMany(Plan::class);
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(Template::class, 'parent_id');
    }

    public function variants(): HasMany
    {
        return $this->hasMany(Template::class, 'parent_id')->orderBy('sort')->orderBy('id');
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function scopePublished(Builder $query): Builder
    {
        return $query->where('status', 'published');
    }

    public function scopeMain(Builder $query): Builder
    {
        return $query->whereNull('parent_id');
    }

    public function isPublished(): bool
    {
        return $this->status === 'published';
    }

    /** The main template of this family (itself when it is the main one). */
    public function root(): Template
    {
        return $this->parent_id ? $this->parent : $this;
    }

    /**
     * Inputs a user fills in (defined by the admin; see App\Rendering\TemplateFields).
     *
     * @return list<array{key: string, label: string, type: string, placeholder: string, default: string, max: int, required: bool, format: string}>
     */
    public function inputs(): array
    {
        return \App\Rendering\TemplateFields::clean($this->fields ?? []);
    }

    /** A main template already uses this name (capitals and outer spaces ignored). */
    public static function nameTaken(string $name, ?int $except = null): bool
    {
        return static::main()->whereRaw('LOWER(TRIM(name)) = ?', [mb_strtolower(trim($name))])
            ->when($except, fn ($q) => $q->whereKeyNot($except))
            ->exists();
    }

    /** $name, or "$name (2)", "$name (3)"…: the first one no main template uses yet. */
    public static function uniqueName(string $name): string
    {
        $name = trim($name) ?: 'Template';
        $base = mb_substr($name, 0, 112);
        $candidate = mb_substr($name, 0, 120);
        for ($i = 2; static::nameTaken($candidate); $i++) {
            $candidate = "{$base} ({$i})";
        }

        return $candidate;
    }

    /** Spaces tidied and tags removed: how every typed template or variant name is stored. */
    public static function cleanName(mixed $name): string
    {
        return mb_substr(trim(preg_replace('/\s+/u', ' ', strip_tags(is_scalar($name) ? (string) $name : '')) ?? ''), 0, 120);
    }

    /** Another member of this family (the main template or one of its variants) already uses this name. */
    public function familyNameTaken(string $name, ?int $except = null): bool
    {
        $root = $this->root();

        return static::where(fn ($q) => $q->whereKey($root->id)->orWhere('parent_id', $root->id))
            ->whereRaw('LOWER(TRIM(name)) = ?', [mb_strtolower(trim($name))])
            ->when($except, fn ($q) => $q->whereKeyNot($except))
            ->exists();
    }

    /** "Main · Variant N" with the first N this family does not use yet. */
    public function nextVariantName(): string
    {
        $root = $this->root();
        $base = mb_substr($root->name, 0, 100);
        for ($n = $root->variants()->count() + 1; $root->familyNameTaken("{$base} · Variant {$n}"); $n++);

        return "{$base} · Variant {$n}";
    }

    /** After the main template is renamed, variants called "Old name · …" follow the new name. */
    public function renameVariantsFrom(string $old): void
    {
        if ($this->parent_id || $old === $this->name) {
            return;
        }

        foreach ($this->variants()->get() as $variant) {
            if (str_starts_with($variant->name, $old.' · ')) {
                $variant->update(['name' => mb_substr($this->name.mb_substr($variant->name, mb_strlen($old)), 0, 120)]);
            }
        }
    }

    public static function uniqueSlug(string $name): string
    {
        $base = Str::slug($name) ?: 'template';
        $slug = $base;

        for ($i = 2; static::where('slug', $slug)->exists(); $i++) {
            $slug = "{$base}-{$i}";
        }

        return $slug;
    }

    /** Cache key part that changes whenever the design changes. */
    public function version(): string
    {
        return $this->id.'-'.$this->updated_at?->timestamp;
    }
}
