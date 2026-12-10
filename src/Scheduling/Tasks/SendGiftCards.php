<?php

namespace Pine\Commerce\Scheduling\Tasks;

use Pine\Commerce\Scheduling\Task;
use Pine\Commerce\Services\GiftCards\GiftCards;

/**
 * Emails gift vouchers whose chosen delivery day has come (those for "today" are sent as soon as the order is paid).
 */
class SendGiftCards extends Task
{
    public function skipReason(): ?string
    {
        return GiftCards::enabled() ? null : 'Feature gift_cards is off.';
    }

    public function handle(): string
    {
        $result = GiftCards::sendDue();

        return $result['sent'].' sent, '.$result['failed'].' failed';
    }
}
