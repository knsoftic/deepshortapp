<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A saved snapshot of a template's design (made on every save). */
class TemplateVersion extends Model
{
    public const KEEP = 60;

    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected $hidden = ['design'];

    protected function casts(): array
    {
        return [
            'design' => 'array',
        ];
    }

    public function template(): BelongsTo
    {
        return $this->belongsTo(Template::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
