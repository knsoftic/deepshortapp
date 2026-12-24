<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ChatMessage extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['from_admin' => 'boolean', 'read_at' => 'datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function admin(): BelongsTo
    {
        return $this->belongsTo(User::class, 'admin_id');
    }

    /** What the chat screen needs, nothing more. */
    public function toChat(bool $forAdmin = false): array
    {
        return [
            'id' => $this->id,
            'mine' => $forAdmin ? $this->from_admin : ! $this->from_admin,
            'body' => $this->body,
            'by' => $this->from_admin && $forAdmin ? ($this->admin?->name ?? 'Admin') : null,
            'time' => $this->created_at->format('d M, h:i A'),
            'read' => $this->read_at !== null,
        ];
    }
}
