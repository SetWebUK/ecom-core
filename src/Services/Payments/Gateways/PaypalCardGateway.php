<?php

namespace Pine\Commerce\Services\Payments\Gateways;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Pine\Commerce\Models\Order;
use Pine\Commerce\Services\Payments\PaymentResult;

/**
 * "Debit or credit card" through PayPal: the same PayPal app and keys as PaypalGateway (Admin › Settings › Payments ›
 * PayPal). The customer types the card into PayPal's card fields on the checkout itself (PayPal JS SDK "card-fields",
 * PayPal's advanced card payments), so there is no PayPal page and no PayPal login – what the WooCommerce PayPal
 * Payments plugin offers as "Debit & Credit Cards". The bank's own check (3-D Secure) opens over the checkout when the
 * bank asks for it.
 *
 * Flow: js/checkout.js renders the fields once PayPal says the account can take cards this way, and posts
 * paypal_card_fields=1 with the order → process() creates the PayPal order and hands its id back
 * (PaymentResult::action) → the card fields confirm it with the card (plus 3-D Secure) → the return URL captures it
 * (PaypalGateway::handleReturn) exactly as for PayPal and the wallets.
 *
 * Without the fields (no JavaScript, PayPal's script blocked, or an account without advanced card payments) "Place
 * order" opens PayPal's own page on its card form instead (landing_page GUEST_CHECKOUT). PayPal sends anyone whose card
 * or email belongs to a PayPal account to its login from there, which is why the fields come first.
 *
 * Settings: payments.paypal_card.enabled, .title, .description (credentials and sandbox: payments.paypal.*).
 * Captures, refunds and the /webhooks/paypal notifications work exactly as for PayPal.
 */
class PaypalCardGateway extends PaypalGateway
{
    use SharesPaypalKeys;

    /** True while process() creates the PayPal order for the checkout's card fields (no payment_source: the fields add the card). */
    protected bool $cardFields = false;

    public function code(): string
    {
        return 'paypal_card';
    }

    protected function defaultTitle(): string
    {
        return 'Debit or credit card';
    }

    public function description(): ?string
    {
        return trim((string) $this->setting('description')) ?: 'Visa, Mastercard, Maestro or American Express – processed securely by PayPal. No PayPal account needed.';
    }

    protected function customerName(): string
    {
        return 'card';
    }

    protected function declinedMessage(): string
    {
        return 'Your card was declined. Please try another card or choose another payment method.';
    }

    public function adminSettings(): array
    {
        return [
            'label' => 'Debit or credit card (via PayPal)',
            'icon' => 'credit-card',
            'description' => 'Card payments through your PayPal account – uses the PayPal keys above, no separate card account. Customers type their card on your checkout (PayPal’s advanced card payments). If PayPal’s card fields can’t load, PayPal’s own card page opens instead.',
            'fields' => static::baseSettingsFields('Debit or credit card', 'Visa, Mastercard, Maestro or American Express – processed securely by PayPal. No PayPal account needed.'),
            'webhook' => null,
        ];
    }

    /** Card marks only (no PayPal / Apple Pay / Google Pay, which this method doesn't offer). */
    public function icons(): string
    {
        return \Pine\Commerce\Theme\Storefront::paymentIcons(['visa', 'mastercard', 'maestro', 'amex']);
    }

    /** The boxes js/checkout.js fills with PayPal's card fields (theme partial checkout.partials.paypal-card-fields). */
    public function checkoutHtml(): string
    {
        return theme_view('checkout.partials.paypal-card-fields')->render();
    }

    public function process(Order $order, Request $request): PaymentResult
    {
        if (! $request->boolean('paypal_card_fields')) {
            return parent::process($order, $request); // PayPal's own card page
        }

        $this->cardFields = true;
        try {
            $response = $this->createOrder($order);
        } finally {
            $this->cardFields = false;
        }
        if ($response === null) {
            return PaymentResult::failure('Sorry, we could not connect to our card processor. Please try again or choose another payment method.');
        }
        $id = (string) $response->json('id');
        if (! $response->successful() || ! preg_match('/^[A-Z0-9]{8,40}$/', $id)) {
            Log::warning('PayPal create order (card fields) rejected for '.$order->number.': '.$response->body());

            return PaymentResult::failure('Sorry, we could not start your card payment. Please try again or choose another payment method.');
        }
        $this->recordStarted($order, $id);

        return PaymentResult::action([
            'card_fields' => true,
            'paypal_order_id' => $id,
            'return_url' => route('checkout.payment.return', ['gateway' => $this->code(), 'order' => $order->number, 'key' => $order->order_key, 'token' => $id]),
        ]);
    }

    protected function paymentSource(Order $order): array
    {
        if ($this->cardFields) {
            return [];
        }

        // PayPal's card page. No email_address: PayPal sends a known PayPal email straight to its login.
        return ['paypal' => ['experience_context' => $this->experienceContext($order)]];
    }

    protected function experienceContext(Order $order): array
    {
        return ['landing_page' => 'GUEST_CHECKOUT'] + parent::experienceContext($order);
    }
}
