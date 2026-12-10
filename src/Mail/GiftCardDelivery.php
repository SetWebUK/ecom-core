<?php

namespace Pine\Commerce\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;
use Pine\Commerce\Models\GiftCard;
use Pine\Commerce\Services\Checkout\UkTime;

/**
 * The gift voucher itself: code, amount, the buyer's message and when it expires. Sent to the recipient (or the
 * buyer when no recipient email was given) on the chosen day, and again when staff press "Resend"
 * (Services\GiftCards\GiftCards::send()). Uses the shared transactional email layout.
 */
class GiftCardDelivery extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public GiftCard $card)
    {
    }

    public function envelope(): Envelope
    {
        $store = (string) setting('store.name', config('app.name'));
        $from = $this->forSomeoneElse() ? trim((string) $this->card->sender_name) : '';

        return new Envelope(subject: $from !== ''
            ? sprintf('%s has sent you a %s gift voucher', $from, $store)
            : sprintf('Your %s gift voucher', $store));
    }

    public function content(): Content
    {
        $card = $this->card;

        return new Content(
            view: 'commerce::admin.emails.gift-card',
            with: [
                'heading' => 'You’ve got a gift voucher',
                'storeName' => (string) setting('store.name', config('app.name')),
                'card' => $card,
                'forSomeoneElse' => $this->forSomeoneElse(),
                'amount' => money((float) $card->balance),
                'expires' => $card->expires_at ? UkTime::format($card->expires_at) : null,
                'shopUrl' => url('/'),
            ],
        );
    }

    /** Bought for someone else (a recipient email different from the buyer's). */
    protected function forSomeoneElse(): bool
    {
        return $this->card->recipient_email !== null
            && mb_strtolower((string) $this->card->recipient_email) !== mb_strtolower((string) $this->card->purchaser_email);
    }
}
