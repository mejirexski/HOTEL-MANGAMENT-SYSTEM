<?php

namespace App\Models;

use App\Enums\PaymentMethod;
use App\Enums\PaymentType;
use App\Support\Billing\LedgerException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Payment extends Model
{
    protected $fillable = [
        'folio_id', 
        'amount', 'method', 
        'type', 'reference', 
        'gateway_reference',
        'original_payment_id', 
        'reason', 'note', 
        'received_by', 
        'shift_id', 
        'paid_at',
    ];

    protected static function booted(): void
    {
        static::updating(function (Payment $payment) {
            // Only a receipt number may be added later; everything else is fixed once recorded.
            $changed = array_diff(array_keys($payment->getDirty()), ['receipt_number', 'updated_at']);

            if ($changed !== []) {
                throw new LedgerException('Payments cannot be edited. Post a reversal or refund instead.');
            }
        });

        static::deleting(fn () => throw new LedgerException('Financial records cannot be deleted. Post a reversal instead.'));
    }

    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'method' => PaymentMethod::class,
            'type' => PaymentType::class,
            'paid_at' => 'datetime',
        ];
    }

    public function folio(): BelongsTo
    {
        return $this->belongsTo(Folio::class);
    }

    public function original(): BelongsTo
    {
        return $this->belongsTo(self::class, 'original_payment_id');
    }

    public function adjustments(): HasMany
    {
        return $this->hasMany(self::class, 'original_payment_id');
    }

    public function receiver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by');
    }
}