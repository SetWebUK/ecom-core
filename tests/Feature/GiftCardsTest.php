<?php

namespace Pine\Commerce\Tests\Feature;

use Illuminate\Support\Facades\Mail;
use Pine\Commerce\Mail\GiftCardDelivery;
use Pine\Commerce\Models\Coupon;
use Pine\Commerce\Models\GiftCard;
use Pine\Commerce\Models\Order;
use Pine\Commerce\Models\Product;
use Pine\Commerce\Models\Setting;
use Pine\Commerce\Models\ShippingMethod;
use Pine\Commerce\Services\Cart;
use Pine\Commerce\Services\GiftCards\GiftCards;
use Pine\Commerce\Tests\Concerns\InstallsNeutralStore;
use Pine\Commerce\Tests\TestCase;

/**
 * Gift vouchers (feature "gift_cards"), like the old shop: £10/£20/£50 vouchers that are never posted, emailed to the
 * recipient on the chosen date with a message, spent in the discount box (after VAT), balance kept, 2-year expiry.
 */
class GiftCardsTest extends TestCase
{
    use InstallsNeutralStore;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpNeutralStore();
        config(['commerce.features.gift_cards' => true]);
        Setting::set('payments.bacs.enabled', true, 'payments');
        // £3.99 delivery, like the shop's UK standard rate
        ShippingMethod::query()->update(['type' => 'flat_rate', 'code' => 'uk_standard', 'name' => 'UK delivery', 'cost' => 3.99, 'settings' => null]);
        Cart::flush();
    }

    protected function tearDown(): void
    {
        $this->tearDownNeutralStore();
        parent::tearDown();
    }

    private function voucherProduct(float $price = 50): Product
    {
        return Product::forceCreate(['name' => 'Gift Voucher', 'slug' => 'gift-voucher-'.(int) $price, 'type' => 'simple', 'status' => 'published',
            'regular_price' => $price, 'price' => $price, 'manage_stock' => false, 'stock_status' => 'instock',
            'tax_status' => 'none', 'is_gift_card' => true]);
    }

    private function tee(float $price = 30): Product
    {
        return Product::forceCreate(['name' => 'Tee', 'slug' => 'tee-'.(int) $price, 'sku' => 'TEE'.(int) $price, 'type' => 'simple', 'status' => 'published',
            'regular_price' => $price, 'price' => $price, 'manage_stock' => false, 'stock_status' => 'instock']);
    }

    private function add(Product $product, array $giftCard = [], int $qty = 1): \Illuminate\Testing\TestResponse
    {
        return $this->post(route('cart.add'), ['product_id' => $product->id, 'quantity' => $qty, 'gift_card' => $giftCard], ['Accept' => 'application/json']);
    }

    private function totals(): array
    {
        Cart::flush();
        $cart = app(Cart::class);
        $cart->reset();

        return $cart->totals();
    }

    private function checkout(array $extra = []): \Illuminate\Testing\TestResponse
    {
        return $this->post(route('checkout.place'), $extra + [
            'billing_email' => 'buyer@example.test', 'shipping_first_name' => 'Bob', 'shipping_last_name' => 'Big', 'shipping_address_1' => '1 High Street',
            'shipping_city' => 'Chester', 'shipping_postcode' => 'CH1 4RN', 'shipping_country' => 'GB', 'shipping_phone' => '01244 000000',
            'payment_method' => 'bacs', 'terms' => '1',
        ], ['Accept' => 'application/json']);
    }

    public function test_a_voucher_only_basket_has_no_delivery_and_the_code_is_emailed_once_paid(): void
    {
        $this->add($this->voucherProduct(50), ['to' => 'Sam', 'email' => 'Sam@Example.test', 'from' => 'Bob', 'message' => "Happy birthday!\nEnjoy"])->assertOk();

        $totals = $this->totals();
        $this->assertFalse($totals['needs_shipping']);
        $this->assertSame([], $totals['shipping_methods']);
        $this->assertSame(0.0, (float) $totals['shipping']);
        $this->assertSame(50.0, round($totals['total'], 2), 'no £3.99 delivery on a voucher');
        $this->assertSame(['To' => 'Sam', 'Recipient email' => 'sam@example.test', 'From' => 'Bob', 'Message' => "Happy birthday!\nEnjoy"], $totals['lines'][0]->options(), 'in a natural order');

        $this->checkout()->assertOk();
        $order = Order::latest('id')->firstOrFail();
        $this->assertNull($order->shipping_method);
        $this->assertSame('50.00', (string) $order->total);
        $this->assertSame(0, GiftCard::count(), 'nothing is issued before the order is paid');

        $order->updateStatus('processing');
        $order->updateStatus('completed');
        $card = GiftCard::sole();
        $this->assertSame('50.00', (string) $card->balance);
        $this->assertSame('sam@example.test', $card->recipient_email);
        $this->assertSame('Sam', $card->recipient_name);
        $this->assertSame('Bob', $card->sender_name);
        $this->assertSame('buyer@example.test', $card->purchaser_email);
        $this->assertMatchesRegularExpression('/^[A-Z2-9]{4}(-[A-Z2-9]{4}){3}$/', $card->code);
        $this->assertTrue($card->expires_at->between(now()->addMonths(24)->subDay(), now()->addMonths(24)->addDay()), '2-year expiry');
        $this->assertNotNull($card->sent_at);
        Mail::assertSent(GiftCardDelivery::class, fn (GiftCardDelivery $mail) => $mail->hasTo('sam@example.test')
            && $mail->card->is($card) && str_contains($mail->envelope()->subject, 'Bob has sent you'));
        Mail::assertSent(GiftCardDelivery::class, 1);

        $html = (new GiftCardDelivery($card))->render();
        $this->assertStringContainsString($card->code, $html);
        $this->assertStringContainsString('Happy birthday!<br />', $html);
        $this->assertStringContainsString('£50.00', $html);
    }

    public function test_a_future_date_is_sent_by_the_scheduled_task_on_the_day(): void
    {
        $this->travelTo(now('Europe/London')->setTime(12, 0));
        $date = now('Europe/London')->addDays(3)->format('Y-m-d');
        $this->add($this->voucherProduct(20), ['email' => 'sam@example.test', 'date' => $date], 2)->assertOk();
        $this->checkout()->assertOk();
        Order::latest('id')->firstOrFail()->updateStatus('processing');

        $this->assertSame(2, GiftCard::count(), 'one code per voucher bought');
        $this->assertSame(0, GiftCard::whereNotNull('sent_at')->count());
        Mail::assertNotSent(GiftCardDelivery::class);
        $this->assertSame(['sent' => 0, 'failed' => 0], GiftCards::sendDue());

        $this->travelTo(now('Europe/London')->addDays(3)->setTime(7, 5));
        $this->assertSame(['sent' => 2, 'failed' => 0], GiftCards::sendDue());
        Mail::assertSent(GiftCardDelivery::class, 2);
        $this->assertSame(['sent' => 0, 'failed' => 0], GiftCards::sendDue(), 'never twice');
    }

    public function test_the_voucher_fields_are_checked(): void
    {
        $voucher = $this->voucherProduct();
        $this->add($voucher, ['email' => 'not-an-email'])->assertStatus(422)->assertJsonFragment(['message' => 'Please enter a valid email address for the person receiving the gift voucher.']);
        $this->add($voucher, ['date' => now('Europe/London')->subDay()->format('Y-m-d')])->assertStatus(422);
        $this->add($voucher, ['date' => now('Europe/London')->addYears(2)->format('Y-m-d')])->assertStatus(422);
        $this->add($voucher, ['message' => str_repeat('x', 501)])->assertStatus(422);
        $this->add($voucher, [])->assertOk(); // all optional: sent to the buyer straight away
    }

    public function test_a_voucher_pays_for_an_order_after_vat_and_keeps_what_is_left(): void
    {
        $card = GiftCards::create(['value' => 50, 'recipient_email' => 'sam@example.test']);
        $this->add($this->tee(30))->assertOk();
        $before = $this->totals();
        $this->assertSame(33.99, round($before['total'], 2), '£30 + £3.99 delivery');

        // typed without dashes, in lower case
        $this->postJson(route('cart.coupon'), ['coupon_code' => strtolower(str_replace('-', '', $card->code))])->assertOk()->assertJson(['ok' => true]);
        $totals = $this->totals();
        $this->assertSame([$card->code => 33.99], $totals['gift_cards']);
        $this->assertSame(0.0, round($totals['total'], 2));
        $this->assertFalse($totals['needs_payment']);
        $this->assertSame(round($before['tax'], 2), round($totals['tax'], 2), 'VAT is on what was bought – a voucher is a way to pay, not a discount');

        $this->checkout(['payment_method' => ''])->assertOk();
        $order = Order::latest('id')->firstOrFail();
        $this->assertSame('processing', $order->status, 'paid in full by the voucher');
        $this->assertSame('0.00', (string) $order->total);
        $this->assertSame('33.99', (string) $order->gift_card_total);
        $this->assertSame(round($before['tax'], 2), (float) $order->tax_total);
        $this->assertSame('16.01', (string) $card->fresh()->balance);
        $this->assertSame([['label' => 'Gift voucher …'.substr($card->code, -4), 'code' => $card->code, 'amount' => 33.99]], $order->giftCardLines());
        $this->assertSame('Paid', $order->totalLabel());

        $order->updateStatus('cancelled');
        $this->assertSame('50.00', (string) $card->fresh()->balance, 'a cancelled order gives the voucher money back');
        $order->updateStatus('cancelled');
        $this->assertSame('50.00', (string) $card->fresh()->balance, 'once');
    }

    public function test_a_small_voucher_leaves_the_rest_to_pay_and_a_failed_order_gives_it_back(): void
    {
        $card = GiftCards::create(['value' => 10]);
        $this->add($this->tee(30))->assertOk();
        $this->postJson(route('cart.coupon'), ['coupon_code' => $card->code])->assertOk();

        $this->checkout()->assertOk();
        $order = Order::latest('id')->firstOrFail();
        $this->assertSame('23.99', (string) $order->total, '£33.99 – £10 voucher, paid by bank transfer');
        $this->assertSame('10.00', (string) $order->gift_card_total);
        $this->assertSame('0.00', (string) $card->fresh()->balance);
        $this->assertSame('on-hold', $order->status);
        $this->assertSame('To pay', $order->totalLabel(), 'the rest is still owed by bank transfer, so not "Paid"');
        $html = view('theme::checkout.partials.order-summary', ['order' => $order->load('items')])->render();
        $this->assertStringContainsString('To pay', $html);
        $this->assertStringNotContainsString('Paid', $html);

        $order->updateStatus('failed');
        $this->assertSame('10.00', (string) $card->fresh()->balance);
        GiftCards::reclaimFor($order->fresh());
        $this->assertSame('0.00', (string) $card->fresh()->balance, 'paying for the order again takes it again');
    }

    public function test_two_orders_cannot_spend_the_same_balance(): void
    {
        $card = GiftCards::create(['value' => 10]);
        $this->add($this->tee(30))->assertOk();
        $this->postJson(route('cart.coupon'), ['coupon_code' => $card->code])->assertOk();
        $card->forceFill(['balance' => 0])->save(); // spent in another tab meanwhile

        $this->checkout()->assertStatus(422);
        $this->assertSame(0, Order::count());
    }

    public function test_used_up_expired_and_cancelled_vouchers_are_refused(): void
    {
        $this->add($this->tee(30))->assertOk();
        $used = GiftCards::create(['value' => 10]);
        $used->forceFill(['balance' => 0])->save();
        $expired = GiftCards::create(['value' => 10, 'expires_at' => now()->subDay()]);
        $cancelled = GiftCards::create(['value' => 10]);
        GiftCards::disable($cancelled, 'test');

        $this->postJson(route('cart.coupon'), ['coupon_code' => $used->code])->assertStatus(422)->assertJson(['message' => 'Sorry, there is nothing left to spend on this gift voucher.']);
        $this->postJson(route('cart.coupon'), ['coupon_code' => $expired->code])->assertStatus(422);
        $this->postJson(route('cart.coupon'), ['coupon_code' => $cancelled->code])->assertStatus(422)->assertJson(['message' => 'Sorry, this gift voucher is no longer valid.']);
        $this->postJson(route('cart.coupon'), ['coupon_code' => 'NOPE-NOPE'])->assertStatus(422)->assertJson(['message' => 'Coupon "NOPE-NOPE" cannot be applied because it does not exist.']);
    }

    public function test_discount_codes_never_discount_vouchers(): void
    {
        Coupon::forceCreate(['code' => 'TENOFF', 'type' => 'percent', 'amount' => 10, 'is_active' => true]);
        $this->add($this->voucherProduct(50))->assertOk();
        $this->postJson(route('cart.coupon'), ['coupon_code' => 'TENOFF'])->assertStatus(422)->assertJson(['message' => 'Sorry, coupon "TENOFF" cannot be used on gift vouchers.']);

        $this->add($this->tee(30))->assertOk();
        $this->postJson(route('cart.coupon'), ['coupon_code' => 'TENOFF'])->assertOk();
        $totals = $this->totals();
        $this->assertSame(3.0, round($totals['discount_display'], 2), '10% of the tee only');
        $this->assertTrue($totals['needs_shipping'], 'the tee is posted');
        $this->assertSame(3.99, round($totals['shipping_display'], 2), 'delivery for the tee');
    }

    public function test_refunding_or_cancelling_the_voucher_order_cancels_its_codes(): void
    {
        $this->add($this->voucherProduct(20), ['email' => 'sam@example.test'])->assertOk();
        $this->checkout()->assertOk();
        $order = Order::latest('id')->firstOrFail();
        $order->updateStatus('processing');
        $card = GiftCard::sole();

        $order->updateStatus('refunded');
        $card->refresh();
        $this->assertSame('disabled', $card->status);
        $this->assertSame('0.00', (string) $card->balance);
        $this->assertSame('Cancelled', $card->statusLabel());
    }

    public function test_staff_can_find_resend_adjust_cancel_and_make_vouchers(): void
    {
        $admin = $this->neutralAdmin();
        $card = GiftCards::create(['value' => 25, 'recipient_email' => 'sam@example.test', 'recipient_name' => 'Sam']);

        $this->actingAs($admin)->get(route('admin.gift-cards.index', ['q' => substr($card->code, 0, 4)]))->assertOk()->assertSee($card->code);
        $this->actingAs($admin)->get(route('admin.gift-cards.index', ['q' => 'sam@example']))->assertOk()->assertSee($card->code);
        $this->actingAs($admin)->get(route('admin.gift-cards.show', $card))->assertOk()->assertSee('£25.00');
        $this->actingAs($admin)->get(route('admin.gift-cards.email', $card))->assertOk()->assertSee($card->code)->assertSee('Hi Sam');

        $this->actingAs($admin)->post(route('admin.gift-cards.resend', $card), ['email' => 'sam.new@example.test'])->assertRedirect();
        Mail::assertSent(GiftCardDelivery::class, fn ($m) => $m->hasTo('sam.new@example.test'));
        $this->assertSame('sam.new@example.test', $card->fresh()->recipient_email);

        $this->actingAs($admin)->post(route('admin.gift-cards.adjust', $card), ['direction' => 'remove', 'amount' => '5', 'reason' => 'Spent by phone'])->assertRedirect();
        $this->assertSame('20.00', (string) $card->fresh()->balance);
        $this->actingAs($admin)->post(route('admin.gift-cards.adjust', $card), ['direction' => 'remove', 'amount' => '50', 'reason' => 'Too much'])->assertRedirect();
        $this->assertSame('20.00', (string) $card->fresh()->balance, 'never below £0');

        $this->actingAs($admin)->post(route('admin.gift-cards.status', $card))->assertRedirect();
        $this->assertSame(['disabled', '0.00'], [$card->fresh()->status, (string) $card->fresh()->balance]);
        $this->actingAs($admin)->post(route('admin.gift-cards.status', $card))->assertRedirect();
        $this->assertSame(['active', '20.00'], [$card->fresh()->status, (string) $card->fresh()->balance], 're-activated with what it had');

        $this->actingAs($admin)->post(route('admin.gift-cards.store'), ['value' => '15', 'recipient_email' => 'prize@example.test', 'send_now' => '1'])->assertRedirect();
        $made = GiftCard::where('recipient_email', 'prize@example.test')->sole();
        $this->assertSame('admin', $made->source);
        Mail::assertSent(GiftCardDelivery::class, fn ($m) => $m->hasTo('prize@example.test'));
        $this->actingAs($admin)->get(route('admin.gift-cards.show', $made))->assertOk()->assertSee('Made by the shop');
    }

    public function test_old_shop_codes_import_from_csv_and_update_on_a_second_run(): void
    {
        $csv = tempnam(sys_get_temp_dir(), 'gc');
        file_put_contents($csv, "code,balance,expires,recipient_email\nabcd-efgh-2345,12.50,2027-06-30,amy@example.test\nUSED-0000,0,,\n");
        $this->artisan('commerce:gift-cards:import', ['file' => $csv, '--dry-run' => true])->assertSuccessful();
        $this->assertSame(0, GiftCard::count());

        $this->artisan('commerce:gift-cards:import', ['file' => $csv])->assertSuccessful();
        $card = GiftCard::sole();
        $this->assertSame(['ABCD-EFGH-2345', '12.50', 'import'], [$card->code, (string) $card->balance, $card->source]);
        $this->assertSame('2027-06-30', $card->expires_at->setTimezone('Europe/London')->format('Y-m-d'));
        $this->assertNotNull($card->sent_at, 'already emailed by the old shop');

        file_put_contents($csv, "code,balance\nABCD-EFGH-2345,7.25\n");
        $this->artisan('commerce:gift-cards:import', ['file' => $csv])->assertSuccessful();
        $this->assertSame('7.25', (string) $card->fresh()->balance);
        unlink($csv);
    }
}
