<?php

namespace Pine\Commerce\Tests\Feature;

use Pine\Commerce\Models\Order;
use Pine\Commerce\Services\Admin\OrderManager;
use Pine\Commerce\Tests\Concerns\InstallsNeutralStore;
use Pine\Commerce\Tests\TestCase;

/**
 * Order › Refund suggests what the customer actually PAID: line totals and shipping are stored without VAT (as
 * WooCommerce does), and the form used to work the refund out from those, so staff had to add the VAT by hand.
 */
class RefundIncludesVatTest extends TestCase
{
    use InstallsNeutralStore;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpNeutralStore();
    }

    protected function tearDown(): void
    {
        $this->tearDownNeutralStore();
        parent::tearDown();
    }

    /** £25.00 item (20.83 + 4.17 VAT) × 2 and £3.99 delivery (3.33 + 0.66 VAT): £53.99 paid. */
    protected function vatOrder(): Order
    {
        [$product, , $order] = $this->catalogue();
        $order->items()->delete();
        $order->update([
            'subtotal' => 41.66, 'shipping_total' => 3.33, 'shipping_tax' => 0.66, 'tax_total' => 8.34 + 0.66,
            'total' => 53.99, 'prices_include_tax' => true, 'payment_method' => 'bacs',
        ]);
        $order->items()->create(['product_id' => $product->id, 'name' => 'Big Shirt', 'sku' => 'BIG-1', 'quantity' => 2,
            'unit_price' => 20.83, 'subtotal' => 41.66, 'total' => 41.66, 'subtotal_tax' => 8.34, 'tax' => 8.34]);

        return $order->fresh('items');
    }

    public function test_the_refund_form_shows_prices_and_shipping_with_vat(): void
    {
        $order = $this->vatOrder();

        $html = $this->actingAs($this->neutralAdmin())->get(route('admin.orders.show', $order))->assertOk()->getContent();

        // the form's settings (@js → JSON.parse('…') with \u0022 for the quotes)
        $this->assertStringContainsString('\u0022unit\u0022:25,', $html, 'the form works the amount out from £25.00 each, not £20.83');
        $this->assertStringNotContainsString('\u0022unit\u0022:20.83', $html);
        $this->assertStringContainsString('\u0022shippingMax\u0022:3.99,', $html);
        $this->assertStringContainsString('Up to £3.99', $html);
        $this->assertStringContainsString('Prices and shipping include VAT', $html);
        $this->assertSame(25.0, OrderManager::paidPerUnit($order->items->first()));
        $this->assertSame(3.99, OrderManager::refundableShipping($order));
    }

    public function test_one_item_and_the_delivery_refund_what_was_paid_for_them(): void
    {
        $order = $this->vatOrder();
        $item = $order->items->first();

        $this->actingAs($this->neutralAdmin())->post(route('admin.orders.refunds.store', $order), [
            'lines' => [$item->id => 1], 'shipping' => '3.99', 'amount' => '28.99', 'reason' => 'Too small', 'method' => 'manual',
        ])->assertSessionHasNoErrors();

        $order->refresh();
        $this->assertSame('28.99', (string) $order->refunded_total);
        $refund = $order->refunds()->latest('id')->first();
        $lines = collect($refund->items);
        $this->assertEqualsWithDelta(25.00, $lines->firstWhere('order_item_id', $item->id)['amount'], 0.001);
        $this->assertEqualsWithDelta(3.99, $lines->firstWhere('type', 'shipping')['amount'], 0.001);
        $this->assertSame(0.0, OrderManager::refundableShipping($order->fresh()));
    }

    public function test_more_shipping_than_was_paid_is_refused(): void
    {
        $order = $this->vatOrder();

        $this->actingAs($this->neutralAdmin())->post(route('admin.orders.refunds.store', $order), [
            'shipping' => '4.00', 'amount' => '4.00', 'method' => 'manual',
        ])->assertSessionHasErrors(['shipping'], null, 'refund');
    }
}
