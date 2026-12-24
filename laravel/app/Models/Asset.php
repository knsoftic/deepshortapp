<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;

/** An uploaded image, font or video. Stored privately; only the server reads the file. */
class Asset extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['path'];

    public function absolutePath(): string
    {
        return Storage::disk('local')->path($this->path);
    }

    public function isImage(): bool
    {
        return $this->kind === 'image';
    }

    public function isFont(): bool
    {
        return $this->kind === 'font';
    }

    public function isVideo(): bool
    {
        return $this->kind === 'video';
    }

    /** Font key used inside template layers. */
    public function fontKey(): string
    {
        return 'asset:'.$this->id;
    }
}
