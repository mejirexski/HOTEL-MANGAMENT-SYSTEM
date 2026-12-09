<?php

namespace App\Models;

use App\Enums\Outlet;
use App\Support\Billing\LedgerException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FolioItem extends Model
{
    protected $fillable = [
        'folio_id', 
        'outlet', 
        'line_type', 
        'description', 
        'quantity', 
        'unit_amount', 
        'amount',
        'business_date', 
        'reference', 
        'reason', 
        'reverses_item_id', 
        'posted_by',
    ];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LedgerException('Folio entries cannot be edited. Post a reversal instead.'));
        static::deleting(fn () => throw new LedgerException('Financial records cannot be deleted. Post a reversal instead.'));
    }

    protected function casts(): array
    {
        return [
            'outlet' => Outlet::class,
            'quantity' => 'integer',
            'unit_amount' => 'integer',
            'amount' => 'integer',
            'business_date' => 'date',
        ];
    }

    public function folio(): BelongsTo
    {
        return $this->belongsTo(Folio::class);
    }

    public function reverses(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reverses_item_id');
    }

    public function poster(): BelongsTo
    {
        return $this->belongsTo(User::class, 'posted_by');
    }
}