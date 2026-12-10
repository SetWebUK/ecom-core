<?php

namespace Pine\Commerce\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One change to a gift voucher's balance: + adds to it, − takes from it. */
class GiftCardTransaction extends Model
{
    public const TYPES = [
        'issue' => 'Voucher issued',
        'import' => 'Balance from the old website',
        'redeem' => 'Spent on an order',
        'refund' => 'Given back (order cancelled or refunded)',
        'adjust' => 'Adjusted by the shop',
        'disable' => 'Voucher cancelled',
    ];

    protected $guarded = ['id'];

    protected $casts = ['amount' => 'decimal:2'];

    public function giftCard(): BelongsTo
    {
        return $this->belongsTo(GiftCard::class);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function label(): string
    {
        return self::TYPES[$this->type] ?? ucfirst((string) $this->type);
    }
}
