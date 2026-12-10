<?php

namespace Pine\Commerce\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A gift voucher code and its balance (Services\GiftCards\GiftCards). Bought as a gift card product, made by staff
 * (Admin › Marketing › Gift vouchers) or imported from the old shop. Every change to the balance is a
 * GiftCardTransaction.
 */
class GiftCard extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'initial_value' => 'decimal:2',
        'balance' => 'decimal:2',
        'send_at' => 'datetime',
        'sent_at' => 'datetime',
        'expires_at' => 'datetime',
    ];

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(GiftCardTransaction::class)->orderByDesc('id');
    }

    public function isExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }

    /** Can be spent right now. */
    public function isUsable(): bool
    {
        return $this->status === 'active' && ! $this->isExpired() && (float) $this->balance > 0;
    }

    /** Where the code is emailed: the recipient, else whoever bought it. */
    public function deliveryEmail(): ?string
    {
        return $this->recipient_email ?: $this->purchaser_email;
    }

    /** Active | Used up | Expired | Cancelled | Not sent yet */
    public function statusLabel(): string
    {
        return match (true) {
            $this->status === 'disabled' => 'Cancelled',
            $this->isExpired() => 'Expired',
            (float) $this->balance <= 0 => 'Used up',
            $this->sent_at === null && $this->deliveryEmail() !== null => 'Not sent yet',
            default => 'Active',
        };
    }

    /** "ABCD-EFGH-…" with all but the last block hidden (for customer-facing messages and logs). */
    public function maskedCode(): string
    {
        $parts = explode('-', (string) $this->code);

        return count($parts) > 1 ? str_repeat('••••-', count($parts) - 1).end($parts) : '••••'.substr((string) $this->code, -4);
    }
}
