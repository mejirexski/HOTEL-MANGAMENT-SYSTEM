<?php

namespace App\Models;

use App\Support\Billing\LedgerException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Folio extends Model
{
    public const OPEN = 'open';
    public const CLOSED = 'closed';

    protected $fillable = [
        'booking_id', 
        'guest_id', 
        'label', 
        'is_primary', 
        'status', 
        'closed_at', 
        'created_by'
    ];

    protected static function booted(): void
    {
        static::deleting(fn () => throw new LedgerException('Financial records cannot be deleted. Post a reversal instead.'));
    }

    protected function casts(): array
    {
        return [
            'is_primary' => 'boolean',
            'closed_at' => 'datetime',
        ];
    }

    /**
     * @return array{charges: int, credits: int, payments: int, balance: int}
     */
    public function totals(): array
    {
        $charges = (int) FolioItem::query()->where('folio_id', $this->id)->where('amount', '>', 0)->sum('amount');
        $credits = abs((int) FolioItem::query()->where('folio_id', $this->id)->where('amount', '<', 0)->sum('amount'));
        $payments = (int) Payment::query()->where('folio_id', $this->id)->sum('amount');

        return [
            'charges' => $charges,
            'credits' => $credits,
            'payments' => $payments,
            'balance' => $charges - $credits - $payments,
        ];
    }

    /** What the guest still owes (positive) or is owed back (negative), in kobo. */
    public function balance(): int
    {
        return $this->totals()['balance'];
    }

    public function isOpen(): bool
    {
        return $this->status === self::OPEN;
    }

    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class)->withTrashed();
    }

    public function guest(): BelongsTo
    {
        return $this->belongsTo(Guest::class)->withTrashed();
    }

    public function items(): HasMany
    {
        return $this->hasMany(FolioItem::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}