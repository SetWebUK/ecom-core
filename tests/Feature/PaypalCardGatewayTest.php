<?php

namespace Pine\Commerce\Tests\Feature;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Pine\Commerce\Models\Order;
use Pine\Commerce\Models\Setting;
use Pine\Commerce\Scheduling\Scheduler;
use Pine\Commerce\Services\Payments\Gateways\PaypalCardGateway;
use Pine\Commerce\Services\Payments\Gateways\PaypalWalletGateway;
use Pine\Commerce\Services\Payments\PaymentManager;
use Pine\Commerce\Tests\Concerns\InstallsNeutralStore;
use Pine\Commerce\Tests\TestCase;

/** "Debit or credit card" through PayPal: PayPal's keys, card fields on the checkout (PayPal's card page as the fallback), PayPal's webhook. */
class PaypalCardGatewayTest extends TestCase
{
    use InstallsNeutralStore;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpNeutralStore();
        Setting::set('payments.paypal.client_id', 'AbCdEfGhIjKlMnOpQrStUvWxYz012345', 'payments');
        Setting::set('payments.paypal.secret', Crypt::encryptString('SeCrEtSeCrEtSeCrEtSeCrEt0123'), 'payments');
        Setting::set('payments.paypal.sandbox', true, 'payments');
        Setting::set('payments.paypal_card.enabled', true, 'payments');
    }

    protected function tearDown(): void
    {
        $this->tearDownNeutralStore();
        parent::tearDown();
    }

    public function test_it_uses_paypals_keys_and_is_offered_next_to_paypal(): void
    {
        $gateways = app(PaymentManager::class)->all();
        $card = $gateways['paypal_card'];

        $this->assertInstanceOf(PaypalCardGateway::class, $card);
        $this->assertTrue($card->isAvailable(), 'enabled, with the PayPal client id and secret');
        $this->assertTrue($card->isSandbox());
        $this->assertSame('Debit or credit card', $card->title());
        $this->assertStringContainsString('No PayPal account needed', (string) $card->description());

        Setting::set('payments.paypal.client_id', '', 'payments');
        $this->assertFalse($card->isAvailable(), 'no PayPal keys, no card payments');
    }

    public function test_the_payment_opens_on_paypals_card_form_and_the_paypal_webhook_completes_it(): void
    {
        [, , $order] = $this->catalogue();
        $order->forceFill(['status' => 'pending', 'payment_method' => 'paypal_card'])->save();
        Http::fake([
            '*/v1/oauth2/token' => Http::response(['access_token' => 'tok', 'expires_in' => 3600]),
            '*/v2/checkout/orders' => Http::response(['id' => 'PAYPALORDER123', 'links' => [['rel' => 'payer-action', 'href' => 'https://www.sandbox.paypal.com/checkoutnow?token=PAYPALORDER123']]], 201),
            '*/v2/payments/captures/CAPTURE12345' => Http::response(['id' => 'CAPTURE12345', 'status' => 'COMPLETED', 'custom_id' => (string) $order->id,
                'amount' => ['value' => (string) $order->total], 'supplementary_data' => ['related_ids' => ['order_id' => 'PAYPALORDER123']]]),
        ]);

        $result = app(PaymentManager::class)->get('paypal_card')->process($order, Request::create('/checkout/', 'POST'));

        $this->assertSame('https://www.sandbox.paypal.com/checkoutnow?token=PAYPALORDER123', $result->redirect);
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/v2/checkout/orders')
            && $request['payment_source']['paypal']['experience_context']['landing_page'] === 'GUEST_CHECKOUT'
            && ! isset($request['payment_source']['paypal']['email_address'])
            && str_contains($request['payment_source']['paypal']['experience_context']['return_url'], 'paypal_card'));
        $this->assertSame('paypal_card', $order->payments()->sole()->gateway);

        // PayPal's one webhook (/webhooks/paypal) completes it under the card method
        $this->postJson(route('webhooks.payment', 'paypal'), ['event_type' => 'PAYMENT.CAPTURE.COMPLETED', 'resource' => ['id' => 'CAPTURE12345']])->assertOk();
        $this->assertSame('succeeded', $order->payments()->sole()->fresh()->status);
        $this->assertSame('processing', $order->fresh()->status);
    }

    public function test_card_fields_get_a_paypal_order_without_a_payment_source_and_the_return_url_captures_it(): void
    {
        [, , $order] = $this->catalogue();
        $order->forceFill(['status' => 'pending', 'payment_method' => 'paypal_card'])->save();
        Http::fake([
            '*/v1/oauth2/token' => Http::response(['access_token' => 'tok', 'expires_in' => 3600]),
            '*/v2/checkout/orders' => Http::response(['id' => 'CARDORDER123', 'status' => 'CREATED'], 201),
            '*/v2/checkout/orders/CARDORDER123/capture' => Http::response(['id' => 'CARDORDER123', 'status' => 'COMPLETED', 'purchase_units' => [[
                'custom_id' => (string) $order->id,
                'payments' => ['captures' => [['id' => 'CARDCAPTURE1', 'status' => 'COMPLETED', 'amount' => ['value' => (string) $order->total]]]],
            ]]], 201),
        ]);

        $result = app(PaymentManager::class)->get('paypal_card')->process($order, Request::create('/checkout/', 'POST', ['paypal_card_fields' => '1']));

        $this->assertSame('action', $result->status);
        $this->assertTrue($result->data['card_fields']);
        $this->assertSame('CARDORDER123', $result->data['paypal_order_id']);
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/v2/checkout/orders') && ! isset($request['payment_source']));
        $this->assertSame('paypal_card', $order->payments()->sole()->gateway);

        $this->getJson($result->data['return_url'])->assertOk()->assertJson(['result' => 'success']);
        $this->assertSame('processing', $order->fresh()->status);
        $this->assertSame('CARDCAPTURE1', $order->fresh()->transaction_id);
    }

    public function test_a_declined_card_says_so_in_the_customers_words(): void
    {
        [, , $order] = $this->catalogue();
        $order->forceFill(['status' => 'pending', 'payment_method' => 'paypal_card'])->save();
        Http::fake([
            '*/v1/oauth2/token' => Http::response(['access_token' => 'tok', 'expires_in' => 3600]),
            '*/v2/checkout/orders' => Http::response(['id' => 'CARDORDER456', 'status' => 'CREATED'], 201),
            '*/v2/checkout/orders/CARDORDER456/capture' => Http::response(['name' => 'UNPROCESSABLE_ENTITY', 'details' => [['issue' => 'INSTRUMENT_DECLINED']]], 422),
        ]);
        $result = app(PaymentManager::class)->get('paypal_card')->process($order, Request::create('/checkout/', 'POST', ['paypal_card_fields' => '1']));

        $this->getJson($result->data['return_url'])->assertStatus(422)->assertJson(['result' => 'failure'])
            ->assertJsonPath('messages.0', 'Your card was declined. Please try another card or choose another payment method.');
        $this->assertSame('failed', $order->fresh()->status);
    }

    public function test_the_checkout_loads_paypals_card_fields_even_without_wallets(): void
    {
        $config = PaypalWalletGateway::checkoutConfig(app(PaymentManager::class)->available());

        $this->assertSame('paypal_card', $config['card']);
        $this->assertSame([], $config['methods']);
        $this->assertStringContainsString('components=card-fields&', $config['scripts'][0]);

        Setting::set('payments.paypal_googlepay.enabled', true, 'payments');
        $config = PaypalWalletGateway::checkoutConfig(app(PaymentManager::class)->available());
        $this->assertStringContainsString('components=googlepay%2Ccard-fields&', $config['scripts'][0]);

        Setting::set('payments.paypal_card.enabled', false, 'payments');
        Setting::set('payments.paypal_googlepay.enabled', false, 'payments');
        $this->assertNull(PaypalWalletGateway::checkoutConfig(app(PaymentManager::class)->available()));
    }

    public function test_the_checkout_page_has_the_card_field_boxes_with_the_flag_off(): void
    {
        $product = \Pine\Commerce\Models\Product::forceCreate(['name' => 'Tee', 'slug' => 'tee', 'sku' => 'TEE', 'type' => 'simple', 'status' => 'published',
            'regular_price' => 20, 'price' => 20, 'manage_stock' => false, 'stock_status' => 'instock']);
        $this->post(route('cart.add'), ['product_id' => $product->id, 'quantity' => 1], ['Accept' => 'application/json'])->assertOk();

        $html = $this->get(url('checkout'))->assertOk()->getContent();

        $this->assertStringContainsString('data-paypal-card-fields hidden', $html);
        $this->assertStringContainsString('<input type="hidden" name="paypal_card_fields" value="1" disabled data-card-fields-flag>', $html);
        $this->assertStringContainsString('components=card-fields', $html);
        preg_match('#<script type="application/json" id="checkout-config">(.*?)</script>#s', $html, $m);
        $this->assertSame('paypal_card', json_decode($m[1], true)['wallets']['card']);
    }

    public function test_an_approved_payment_is_collected_instead_of_the_unpaid_order_being_cancelled(): void
    {
        $approved = $this->staleCardOrder('APPROVED111');
        $abandoned = $this->staleCardOrder('WAITING2222');
        Http::fake([
            '*/v1/oauth2/token' => Http::response(['access_token' => 'tok', 'expires_in' => 3600]),
            '*/v2/checkout/orders/APPROVED111' => Http::response(['id' => 'APPROVED111', 'status' => 'APPROVED']),
            '*/v2/checkout/orders/APPROVED111/capture' => Http::response(['id' => 'APPROVED111', 'status' => 'COMPLETED', 'purchase_units' => [[
                'custom_id' => (string) $approved->id,
                'payments' => ['captures' => [['id' => 'LATECAPTURE1', 'status' => 'COMPLETED', 'amount' => ['value' => '30.00']]]],
            ]]], 201),
            '*/v2/checkout/orders/WAITING2222' => Http::response(['id' => 'WAITING2222', 'status' => 'PAYER_ACTION_REQUIRED']),
        ]);

        $result = Scheduler::run('orders.cancel-unpaid', 'cron');

        $this->assertSame('1 unpaid order cancelled', $result['summary']);
        $this->assertSame('processing', $approved->fresh()->status);
        $this->assertSame('LATECAPTURE1', $approved->fresh()->transaction_id);
        $this->assertSame('cancelled', $abandoned->fresh()->status);
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'WAITING2222/capture'));
    }

    protected function staleCardOrder(string $paypalOrderId): Order
    {
        $product = \Pine\Commerce\Models\Product::first() ?? $this->catalogue()[0];
        $order = Order::create([
            'email' => strtolower($paypalOrderId).'@example.test', 'status' => 'pending', 'created_via' => 'checkout', 'payment_method' => 'paypal_card',
            'billing_first_name' => 'Late', 'billing_last_name' => 'Payer', 'billing_country' => 'GB',
            'subtotal' => 30, 'total' => 30, 'meta' => ['stock_reduced' => true],
        ]);
        $order->items()->create(['product_id' => $product->id, 'name' => $product->name, 'quantity' => 1, 'unit_price' => 30, 'subtotal' => 30, 'total' => 30]);
        $order->payments()->create(['gateway' => 'paypal_card', 'reference' => $paypalOrderId, 'amount' => 30, 'status' => 'pending']);
        Order::query()->whereKey($order->id)->toBase()->update(['updated_at' => now()->subMinutes(61)]);

        return $order->fresh();
    }
}
