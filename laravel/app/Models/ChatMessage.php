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

    /** What the chat screen needs, nothing more. Files are linked through the checked chat routes. */
    public function toChat(bool $forAdmin = false): array
    {
        $kind = in_array($this->kind, ['image', 'voice'], true) && $this->file_path ? $this->kind : 'text';

        return [
            'id' => $this->id,
            'mine' => $forAdmin ? $this->from_admin : ! $this->from_admin,
            'kind' => $kind,
            'body' => $this->body,
            'file' => $kind === 'text' ? null : route($forAdmin ? 'admin.chat.file' : 'chat.file', $this->id, false),
            'w' => $this->width,
            'h' => $this->height,
            'duration' => $this->duration,
            'by' => $this->from_admin && $forAdmin ? ($this->admin?->name ?? 'Admin') : null,
            'time' => $this->created_at->format('d M, h:i A'),
            'read' => $this->read_at !== null,
        ];
    }

    /** One line for chat lists and phone alerts. */
    public function preview(): string
    {
        return match ($this->kind) {
            'image' => '📷 Photo'.($this->body !== '' ? ': '.$this->body : ''),
            'voice' => '🎤 Voice message',
            default => $this->body,
        };
    }
}
