<?php

namespace Pine\Commerce\Services\GiftCards;

use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Pine\Commerce\Mail\GiftCardDelivery;
use Pine\Commerce\Models\GiftCard;
use Pine\Commerce\Models\GiftCardTransaction;
use Pine\Commerce\Models\Order;
use Pine\Commerce\Models\Product;
use Pine\Commerce\Services\Checkout\CartException;
use Pine\Commerce\Services\Checkout\UkTime;
use Pine\Commerce\Support\Features;
use Throwable;

/**
 * Gift vouchers (feature "gift_cards"), like the old shop's WooCommerce gift card plugin:
 *
 * - A product ticked "Gift voucher" (products.is_gift_card) needs no delivery. On its product page the customer
 *   adds who it is for (name + email), who it is from, a message and the date to send it; they are kept on the
 *   basket/order line as options (labels below).
 * - When the order is paid, one code per voucher bought is made (worth what was paid for it), and emailed to the
 *   recipient (or the buyer, when no recipient email was given) on the chosen date – Scheduling\Tasks\SendGiftCards
 *   sends the future-dated ones.
 * - Customers type the code into the basket/checkout discount field. A voucher pays for the order after VAT (it is
 *   not a discount – VAT stays on what is bought), so the order total is what is left to pay; whatever is not spent
 *   stays on the code for next time. An order paid in full by vouchers is complete straight away.
 * - Cancelled, failed or refunded orders give back the voucher money they used; cancelling or refunding the order
 *   that bought a voucher cancels what is left on it.
 * - Codes expire after Settings "gift_cards.expiry_months" (default 24) months.
 */
class GiftCards
{
    /** Option labels on the basket / order line (what customers and staff see). */
    public const FIELD_TO = 'To';

    public const FIELD_EMAIL = 'Recipient email';

    public const FIELD_FROM = 'From';

    public const FIELD_MESSAGE = 'Message';

    public const FIELD_DATE = 'Send on';

    /** The order they are shown in. */
    public const FIELDS = [self::FIELD_TO, self::FIELD_EMAIL, self::FIELD_FROM, self::FIELD_MESSAGE, self::FIELD_DATE];

    public const DATE_FORMAT = 'j M Y';

    public const MESSAGE_MAX = 500;

    /** Local time future-dated vouchers go out on their day. */
    public const SEND_HOUR = 7;

    /** Unambiguous characters (no 0/O, 1/I). */
    protected const ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    public static function enabled(): bool
    {
        return Features::enabled('gift_cards', false);
    }

    protected static ?bool $installed = null;

    /** The gift voucher tables exist (vouchers sold earlier still follow their orders when the feature is off). */
    public static function installed(): bool
    {
        return static::$installed ??= \Illuminate\Support\Facades\Schema::hasTable('gift_cards');
    }

    public static function expiryMonths(): int
    {
        return max(0, (int) setting('gift_cards.expiry_months', 24));
    }

    // ------------------------------------------------------------------ codes

    public static function generateCode(): string
    {
        do {
            $code = implode('-', array_map(fn () => static::block(), range(1, 4)));
        } while (GiftCard::where('code', $code)->exists());

        return $code;
    }

    protected static function block(): string
    {
        $out = '';
        for ($i = 0; $i < 4; $i++) {
            $out .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
        }

        return $out;
    }

    /** Upper case, no spaces. */
    public static function normalise(string $code): string
    {
        return strtoupper(preg_replace('/\s+/', '', trim($code)));
    }

    /** The voucher with this code (typed with or without its dashes, any case), or null. */
    public static function find(string $code, bool $lock = false): ?GiftCard
    {
        $code = static::normalise($code);
        if ($code === '' || mb_strlen($code) > 40) {
            return null;
        }
        $query = GiftCard::query()->where(function ($q) use ($code) {
            $q->where('code', $code)->orWhereRaw("REPLACE(UPPER(code), '-', '') = ?", [str_replace('-', '', $code)]);
        });

        return ($lock ? $query->lockForUpdate() : $query)->first();
    }

    /**
     * The usable vouchers with these codes, locked for update, in the order given.
     *
     * @return Collection<int, GiftCard>
     */
    public static function lockedForCodes(array $codes): Collection
    {
        $codes = array_values(array_unique($codes));
        if (! $codes) {
            return collect();
        }
        $found = GiftCard::whereIn('code', $codes)->lockForUpdate()->get()->keyBy('code');

        return collect($codes)->map(fn ($code) => $found->get($code))->filter(fn ($card) => $card && $card->isUsable())->values();
    }

    /** Why this voucher cannot be used now (customer-facing), or null when it can. */
    public static function problem(?GiftCard $card, string $typed): ?string
    {
        return match (true) {
            ! $card => sprintf('Coupon "%s" cannot be applied because it does not exist.', $typed),
            $card->status !== 'active' => 'Sorry, this gift voucher is no longer valid.',
            $card->isExpired() => sprintf('Sorry, this gift voucher expired on %s.', UkTime::format($card->expires_at)),
            (float) $card->balance <= 0 => 'Sorry, there is nothing left to spend on this gift voucher.',
            default => null,
        };
    }

    // ------------------------------------------------------------------ product page / basket

    /**
     * Turn the product page's gift voucher fields (gift_card[to|email|from|message|date]) into basket line options.
     *
     * @throws CartException with a customer-facing message
     */
    public static function lineOptions(array $input): array
    {
        $to = trim((string) ($input['to'] ?? ''));
        $email = mb_strtolower(trim((string) ($input['email'] ?? '')));
        $from = trim((string) ($input['from'] ?? ''));
        $message = trim(str_replace("\r\n", "\n", (string) ($input['message'] ?? '')));
        $date = trim((string) ($input['date'] ?? ''));

        if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new CartException('Please enter a valid email address for the person receiving the gift voucher.');
        }
        if (mb_strlen($to) > 100 || mb_strlen($from) > 100) {
            throw new CartException('Please shorten the names on the gift voucher (100 characters at most).');
        }
        if (mb_strlen($message) > self::MESSAGE_MAX) {
            throw new CartException(sprintf('Please shorten your gift message to %d characters or fewer.', self::MESSAGE_MAX));
        }
        $sendOn = null;
        if ($date !== '') {
            try {
                $sendOn = Carbon::createFromFormat('!Y-m-d', $date, UkTime::TIMEZONE);
            } catch (Throwable) {
                $sendOn = null;
            }
            $today = Carbon::now(UkTime::TIMEZONE)->startOfDay();
            if (! $sendOn || $sendOn->format('Y-m-d') !== $date) {
                throw new CartException('Please choose a valid date to send the gift voucher.');
            }
            if ($sendOn->lt($today)) {
                throw new CartException('The date to send the gift voucher cannot be in the past.');
            }
            if ($sendOn->gt($today->copy()->addYear())) {
                throw new CartException('Please choose a date to send the gift voucher within the next year.');
            }
            if ($sendOn->isSameDay($today)) {
                $sendOn = null; // today = straight away
            }
        }

        return array_filter([
            self::FIELD_TO => $to,
            self::FIELD_EMAIL => $email,
            self::FIELD_FROM => $from,
            self::FIELD_MESSAGE => $message,
            self::FIELD_DATE => $sendOn?->format(self::DATE_FORMAT),
        ], fn ($v) => $v !== null && $v !== '');
    }

    /**
     * Take the amount these vouchers cover off the priced basket (after VAT and delivery).
     * Adds gift_cards [code => amount], gift_card_total, total_before_gift_cards; total and needs_payment follow.
     *
     * @param  iterable<GiftCard>  $cards  usable vouchers, in the order they were applied
     */
    public static function applyToTotals(array $totals, iterable $cards): array
    {
        $left = (float) $totals['total'];
        $applied = [];
        foreach ($cards as $card) {
            $amount = round(min((float) $card->balance, $left), 2);
            if ($amount > 0) {
                $applied[$card->code] = $amount;
                $left = round($left - $amount, 2);
            }
        }
        $totals['total_before_gift_cards'] = (float) $totals['total'];
        $totals['gift_cards'] = $applied;
        $totals['gift_card_models'] = $cards instanceof Collection ? $cards->values()->all() : array_values(is_array($cards) ? $cards : iterator_to_array($cards));
        $totals['gift_card_total'] = round(array_sum($applied), 2);
        $totals['total'] = max(0.0, $left);
        $totals['needs_payment'] = $totals['total'] > 0;

        return $totals;
    }

    // ------------------------------------------------------------------ spending (checkout)

    /**
     * Make the vouchers' ledger match what this order uses: [gift card id => amount]. Call inside a transaction
     * with the cards locked. Running it again with the same amounts changes nothing; an empty list gives back
     * everything the order took.
     *
     * @param  array<int, float>  $amounts
     */
    public static function syncOrder(Order $order, array $amounts, string $note = ''): void
    {
        $used = GiftCardTransaction::query()->where('order_id', $order->id)->whereIn('type', ['redeem', 'refund'])
            ->selectRaw('gift_card_id, SUM(amount) as total')->groupBy('gift_card_id')->pluck('total', 'gift_card_id')
            ->map(fn ($t) => round(-(float) $t, 2))->all();

        $ids = array_unique(array_merge(array_keys($used), array_keys($amounts)));
        if (! $ids) {
            return;
        }
        $cards = GiftCard::whereIn('id', $ids)->lockForUpdate()->get()->keyBy('id');
        foreach ($ids as $id) {
            $card = $cards->get($id);
            if (! $card) {
                continue;
            }
            $change = round((float) ($amounts[$id] ?? 0) - (float) ($used[$id] ?? 0), 2); // + = take more from the card
            if (abs($change) < 0.005) {
                continue;
            }
            if ($change > 0 && $change - (float) $card->balance > 0.004) {
                throw new CartException('Sorry, there is no longer enough left on your gift voucher. Please remove it and try again.');
            }
            $card->balance = round((float) $card->balance - $change, 2);
            $card->save();
            $card->transactions()->create([
                'order_id' => $order->id,
                'amount' => -$change,
                'type' => $change > 0 ? 'redeem' : 'refund',
                'note' => $note ?: 'Order #'.$order->number,
            ]);
        }
    }

    /** What the order's vouchers covered, by gift card id (from its meta: code => amount). */
    public static function orderAmounts(Order $order): array
    {
        $byCode = (array) (($order->meta ?? [])['gift_cards'] ?? []);
        if (! $byCode) {
            return [];
        }
        $cards = GiftCard::whereIn('code', array_keys($byCode))->pluck('id', 'code');
        $amounts = [];
        foreach ($byCode as $code => $amount) {
            if ($id = $cards[$code] ?? null) {
                $amounts[(int) $id] = round((float) $amount, 2);
            }
        }

        return $amounts;
    }

    /** A cancelled / failed / refunded order: put back the voucher money it used (once). */
    public static function giveBackFor(Order $order): void
    {
        if ((float) $order->gift_card_total <= 0) {
            return;
        }
        DB::transaction(fn () => static::syncOrder($order, [], 'Order #'.$order->number.' '.$order->status));
    }

    /**
     * Paying for a failed / cancelled order again (order-pay page): take its voucher money again.
     *
     * @throws CartException when a voucher no longer has enough on it
     */
    public static function reclaimFor(Order $order): void
    {
        if ((float) $order->gift_card_total <= 0) {
            return;
        }
        DB::transaction(function () use ($order) {
            foreach (static::orderAmounts($order) as $id => $amount) {
                $card = GiftCard::whereKey($id)->lockForUpdate()->first();
                if (! $card || $card->status !== 'active' || $card->isExpired()) {
                    throw new CartException('Sorry, a gift voucher used on this order can no longer be used, so it cannot be paid for here. Please place a new order.');
                }
            }
            static::syncOrder($order, static::orderAmounts($order));
        });
    }

    // ------------------------------------------------------------------ issuing (paid orders)

    /** Gift card lines of the order (with their product). */
    public static function giftCardItems(Order $order): Collection
    {
        $items = $order->items()->get();
        $ids = Product::withTrashed()->whereIn('id', $items->pluck('product_id')->filter())->where('is_gift_card', true)->pluck('id')->all();

        return $items->filter(fn ($item) => in_array($item->product_id, $ids, true))->values();
    }

    /** A paid order makes its vouchers (once) and sends the ones due today. Returns the vouchers made. */
    public static function issueFor(Order $order): array
    {
        if (! static::enabled()) {
            return [];
        }
        $made = DB::transaction(function () use ($order) {
            Order::whereKey($order->id)->lockForUpdate()->first(['id']);
            if (GiftCard::where('order_id', $order->id)->where('source', 'order')->exists()) {
                return [];
            }
            $made = [];
            $expiry = static::expiryMonths();
            foreach (static::giftCardItems($order) as $item) {
                $qty = max(0, (int) $item->quantity - (int) $item->refunded_quantity);
                if ($qty < 1) {
                    continue;
                }
                $value = round(((float) $item->total + (float) $item->tax) / max(1, (int) $item->quantity), 2);
                if ($value <= 0) {
                    continue;
                }
                $options = (array) ($item->options ?? []);
                $sendAt = static::sendTime($options[self::FIELD_DATE] ?? null);
                for ($i = 0; $i < $qty; $i++) {
                    $card = GiftCard::create([
                        'code' => static::generateCode(),
                        'initial_value' => $value,
                        'balance' => $value,
                        'status' => 'active',
                        'order_id' => $order->id,
                        'order_item_id' => $item->id,
                        'purchaser_email' => $order->email,
                        'recipient_name' => static::clip($options[self::FIELD_TO] ?? null, 190),
                        'recipient_email' => static::clip($options[self::FIELD_EMAIL] ?? null, 190),
                        'sender_name' => static::clip($options[self::FIELD_FROM] ?? null, 190) ?: trim($order->billing_first_name.' '.$order->billing_last_name) ?: null,
                        'message' => $options[self::FIELD_MESSAGE] ?? null,
                        'send_at' => $sendAt,
                        'expires_at' => $expiry > 0 ? now()->addMonths($expiry)->endOfDay() : null,
                        'source' => 'order',
                    ]);
                    $card->transactions()->create(['order_id' => $order->id, 'amount' => $value, 'type' => 'issue', 'note' => 'Bought on order #'.$order->number]);
                    $made[] = $card;
                }
            }

            return $made;
        });

        if ($made) {
            $lines = array_map(fn (GiftCard $c) => $c->code.' ('.money((float) $c->initial_value).') for '.($c->deliveryEmail() ?: 'no email')
                .($c->send_at && $c->send_at->isFuture() ? ', to be sent '.UkTime::format($c->send_at, 'j M Y') : ''), $made);
            $order->addNote('Gift vouchers issued: '.implode('; ', $lines).'.');
            foreach ($made as $card) {
                if ($card->send_at === null || ! $card->send_at->isFuture()) {
                    static::send($card);
                }
            }
        }

        return $made;
    }

    /** A cancelled or refunded voucher order: cancel what is left on its vouchers (once each). */
    public static function cancelIssuedFor(Order $order): int
    {
        $count = 0;
        DB::transaction(function () use ($order, &$count) {
            $cards = GiftCard::where('order_id', $order->id)->where('source', 'order')->where('status', 'active')->lockForUpdate()->get();
            foreach ($cards as $card) {
                static::disable($card, 'Order #'.$order->number.' '.$order->status);
                $count++;
            }
        });
        if ($count) {
            $order->addNote(sprintf('%d gift voucher%s cancelled because the order was %s.', $count, $count === 1 ? '' : 's', $order->status));
        }

        return $count;
    }

    public static function disable(GiftCard $card, string $note, ?int $userId = null): void
    {
        $left = (float) $card->balance;
        $card->forceFill(['status' => 'disabled', 'balance' => 0])->save();
        $card->transactions()->create(['amount' => -$left, 'type' => 'disable', 'note' => $note, 'user_id' => $userId]);
    }

    /** "24 Dec 2026" (customer's send date, UK) → that day at 07:00 UK time, in UTC; null = straight away. */
    public static function sendTime(?string $date): ?Carbon
    {
        if (! $date) {
            return null;
        }
        try {
            $day = Carbon::createFromFormat('!'.self::DATE_FORMAT, $date, UkTime::TIMEZONE);
        } catch (Throwable) {
            return null;
        }
        $at = $day->setTime(self::SEND_HOUR, 0)->utc();

        return $at->isFuture() ? $at : null;
    }

    protected static function clip(?string $value, int $max): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : mb_substr($value, 0, $max);
    }

    // ------------------------------------------------------------------ emails

    /** Email the voucher to the recipient (or buyer). */
    public static function send(GiftCard $card): bool
    {
        $email = $card->deliveryEmail();
        if (! $email) {
            return false;
        }
        try {
            Mail::to($email)->send(new GiftCardDelivery($card));
            $card->forceFill(['sent_at' => now()])->save();

            return true;
        } catch (Throwable $e) {
            Log::warning('Gift voucher email failed for voucher '.$card->id.': '.$e->getMessage());

            return false;
        }
    }

    /** Send every voucher whose day has come. @return array{sent:int, failed:int} */
    public static function sendDue(): array
    {
        $result = ['sent' => 0, 'failed' => 0];
        GiftCard::query()->whereNull('sent_at')->where('status', 'active')
            ->whereNotNull('send_at')->where('send_at', '<=', now())
            ->where(fn ($q) => $q->whereNotNull('recipient_email')->orWhereNotNull('purchaser_email'))
            ->orderBy('send_at')->limit(200)->get()
            ->each(function (GiftCard $card) use (&$result) {
                static::send($card) ? $result['sent']++ : $result['failed']++;
            });

        return $result;
    }

    // ------------------------------------------------------------------ staff

    /** Make a voucher by hand (Admin › Marketing › Gift vouchers › New). */
    public static function create(array $data, ?int $userId = null): GiftCard
    {
        return DB::transaction(function () use ($data, $userId) {
            $value = round((float) $data['value'], 2);
            $card = GiftCard::create([
                'code' => ($data['code'] ?? null) ? static::normalise($data['code']) : static::generateCode(),
                'initial_value' => $value,
                'balance' => $value,
                'status' => 'active',
                'recipient_name' => $data['recipient_name'] ?? null,
                'recipient_email' => isset($data['recipient_email']) ? mb_strtolower($data['recipient_email']) : null,
                'sender_name' => $data['sender_name'] ?? null,
                'message' => $data['message'] ?? null,
                'expires_at' => $data['expires_at'] ?? (static::expiryMonths() > 0 ? now()->addMonths(static::expiryMonths())->endOfDay() : null),
                'source' => $data['source'] ?? 'admin',
                'notes' => $data['notes'] ?? null,
            ]);
            $card->transactions()->create([
                'amount' => $value,
                'type' => ($data['source'] ?? 'admin') === 'import' ? 'import' : 'issue',
                'note' => $data['note'] ?? 'Made by the shop',
                'user_id' => $userId,
            ]);

            return $card;
        });
    }

    /** Add (+) or take (−) money by hand, with a reason. */
    public static function adjust(GiftCard $card, float $amount, string $note, ?int $userId = null): void
    {
        DB::transaction(function () use ($card, $amount, $note, $userId) {
            $locked = GiftCard::whereKey($card->id)->lockForUpdate()->firstOrFail();
            $new = round((float) $locked->balance + $amount, 2);
            if ($new < 0) {
                throw new \InvalidArgumentException('The balance cannot go below £0.00.');
            }
            $locked->forceFill(['balance' => $new])->save();
            $locked->transactions()->create(['amount' => round($amount, 2), 'type' => 'adjust', 'note' => $note, 'user_id' => $userId]);
            $card->setRawAttributes($locked->getAttributes(), true);
        });
    }

    /** Whether any line of these needs posting (false = vouchers / virtual products only). */
    public static function needsShipping(iterable $lines): bool
    {
        foreach ($lines as $line) {
            if ($line->needsShipping()) {
                return true;
            }
        }

        return false;
    }
}
