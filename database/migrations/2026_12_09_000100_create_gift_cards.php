<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Gift vouchers (v1.11, feature "gift_cards"):
 * - products.is_virtual: nothing to post (no delivery charge, no delivery option needed)
 * - products.is_gift_card: buying it issues an emailed voucher code (implies virtual)
 * - gift_cards + gift_card_transactions: each code, its balance and every change to it
 * - carts.gift_card_codes / orders.gift_card_total: vouchers applied at checkout (they pay part of the order, after
 *   VAT, so the order total is what is left to pay – like WooCommerce gift card plugins)
 * Additive only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            if (! Schema::hasColumn('products', 'is_virtual')) {
                $table->boolean('is_virtual')->default(false)->after('sold_individually');
            }
            if (! Schema::hasColumn('products', 'is_gift_card')) {
                $table->boolean('is_gift_card')->default(false)->after('is_virtual');
            }
        });

        if (! Schema::hasTable('gift_cards')) {
            Schema::create('gift_cards', function (Blueprint $table) {
                $table->id();
                $table->string('code', 40)->unique();
                $table->decimal('initial_value', 10, 2);
                $table->decimal('balance', 10, 2);
                $table->string('status', 20)->default('active')->index(); // active | disabled
                $table->foreignId('order_id')->nullable()->index(); // the order that bought it (null = made by staff / imported)
                $table->unsignedBigInteger('order_item_id')->nullable();
                $table->string('purchaser_email')->nullable();
                $table->string('recipient_name')->nullable();
                $table->string('recipient_email')->nullable()->index();
                $table->string('sender_name')->nullable();
                $table->text('message')->nullable();
                $table->timestamp('send_at')->nullable()->index();
                $table->timestamp('sent_at')->nullable();
                $table->timestamp('expires_at')->nullable();
                $table->string('source', 20)->default('order'); // order | admin | import
                $table->text('notes')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('gift_card_transactions')) {
            Schema::create('gift_card_transactions', function (Blueprint $table) {
                $table->id();
                $table->foreignId('gift_card_id')->constrained('gift_cards')->cascadeOnDelete();
                $table->foreignId('order_id')->nullable()->index();
                $table->decimal('amount', 10, 2); // + adds to the balance, − takes from it
                $table->string('type', 20); // issue | redeem | refund | adjust | import | disable
                $table->string('note')->nullable();
                $table->unsignedBigInteger('user_id')->nullable(); // staff member for adjustments
                $table->timestamps();
            });
        }

        Schema::table('carts', function (Blueprint $table) {
            if (! Schema::hasColumn('carts', 'gift_card_codes')) {
                $table->string('gift_card_codes')->nullable();
            }
        });

        Schema::table('orders', function (Blueprint $table) {
            if (! Schema::hasColumn('orders', 'gift_card_total')) {
                $table->decimal('gift_card_total', 10, 2)->default(0)->after('total');
            }
        });
    }

    public function down(): void
    {
        Schema::table('orders', fn (Blueprint $table) => $table->dropColumn('gift_card_total'));
        Schema::table('carts', fn (Blueprint $table) => $table->dropColumn('gift_card_codes'));
        Schema::dropIfExists('gift_card_transactions');
        Schema::dropIfExists('gift_cards');
        Schema::table('products', fn (Blueprint $table) => $table->dropColumn(['is_virtual', 'is_gift_card']));
    }
};
