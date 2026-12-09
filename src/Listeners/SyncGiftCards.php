<?php

namespace Pine\Commerce\Listeners;

use Pine\Commerce\Events\OrderStatusChanged;
use Pine\Commerce\Services\GiftCards\GiftCards;

/**
 * Gift vouchers follow the order (Services\GiftCards\GiftCards):
 *   processing / completed       -> the vouchers it bought are made and emailed (once)
 *   cancelled / failed / refunded -> voucher money it used is given back (a retry takes it again)
 *   cancelled / refunded          -> what is left on the vouchers it bought is cancelled
 */
class SyncGiftCards
{
    public function handle(OrderStatusChanged $event): void
    {
        $order = $event->order;
        if (! GiftCards::installed()) {
            return;
        }
        if (in_array($event->to, ['processing', 'completed'], true)) {
            if (GiftCards::enabled()) {
                GiftCards::issueFor($order);
            }
        } elseif (in_array($event->to, ['cancelled', 'failed', 'refunded'], true)) {
            GiftCards::giveBackFor($order);
            if ($event->to !== 'failed') {
                GiftCards::cancelIssuedFor($order);
            }
        }
    }
}
