<?php

namespace App\Models;

use App\Support\PaymentSettings;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class Payment extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['meta', 'proof_path'];

    public const STATUSES = [
        'pending' => ['Waiting for payment', 'pill'],
        'review' => ['Waiting for approval', 'pill-warning'],
        'paid' => ['Paid', 'pill-success'],
        'rejected' => ['Rejected', 'pill-danger'],
        'failed' => ['Failed', 'pill-danger'],
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'meta' => 'array',
            'reviewed_at' => 'datetime',
            'paid_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    public function deviceRequest(): BelongsTo
    {
        return $this->belongsTo(DeviceChangeRequest::class, 'device_change_request_id');
    }

    public function isDeviceTransfer(): bool
    {
        return $this->purpose === 'device_transfer';
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function subscription(): BelongsTo
    {
        return $this->belongsTo(Subscription::class);
    }

    public function getRouteKeyName(): string
    {
        return 'reference';
    }

    public static function newReference(): string
    {
        do {
            $reference = 'DS'.now()->format('ymd').strtoupper(Str::random(10));
        } while (self::where('reference', $reference)->exists());

        return $reference;
    }

    public function scopeOpen(Builder $query): Builder
    {
        return $query->whereIn('status', ['pending', 'review']);
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->status][0] ?? ucfirst($this->status);
    }

    public function statusPill(): string
    {
        return self::STATUSES[$this->status][1] ?? 'pill';
    }

    public function channelLabel(): string
    {
        return $this->method === 'gateway'
            ? (PaymentSettings::METHODS[$this->channel] ?? $this->channel)
            : $this->channel;
    }

    public function isGateway(): bool
    {
        return $this->method === 'gateway';
    }

    public function isFinal(): bool
    {
        return in_array($this->status, ['paid', 'rejected', 'failed'], true);
    }

    /** Other payments that used the same transaction ID (a reused screenshot or TID). */
    public function duplicates()
    {
        if (! $this->transaction_id) {
            return collect();
        }

        return self::where('transaction_id', $this->transaction_id)->whereKeyNot($this->id)->with('user')->latest()->get();
    }
}
