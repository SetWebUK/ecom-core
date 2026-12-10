{{--
    "Debit or credit card" through PayPal (PaypalCardGateway). js/checkout.js fills the boxes with PayPal's card fields
    (secure PayPal frames) and switches the flag on once they are ready. Until then, or without JavaScript, "Place order"
    opens PayPal's own card page instead.
--}}
<div class="paypal-card-fields" data-paypal-card-fields hidden>
    <div class="paypal-card-fields__field" data-card-field="name"></div>
    <div class="paypal-card-fields__field" data-card-field="number"></div>
    <div class="paypal-card-fields__row">
        <div class="paypal-card-fields__field" data-card-field="expiry"></div>
        <div class="paypal-card-fields__field" data-card-field="cvv"></div>
    </div>
    <input type="hidden" name="paypal_card_fields" value="1" disabled data-card-fields-flag>
</div>
<style>
    .paypal-card-fields { margin-top: .5rem; max-width: 30rem; }
    .paypal-card-fields__row { display: grid; grid-template-columns: 1fr 1fr; gap: 0 .75rem; }
    .paypal-card-fields__field { min-height: 3.25rem; }
</style>
