{{-- Gift voucher details on the product page (feature "gift_cards", product ticked "Gift voucher"). Posted as
     gift_card[to|email|from|message|date] with the add-to-basket form (Services\GiftCards\GiftCards::lineOptions()).
     Themes include it inside their add-to-basket form: @include('product.partials.gift-card-fields') --}}
@if (commerce_feature('gift_cards') && $product->is_gift_card)
    @php
        $GC = \Pine\Commerce\Services\GiftCards\GiftCards::class;
        $today = now(\Pine\Commerce\Services\Checkout\UkTime::TIMEZONE);
    @endphp
    <fieldset class="gift-fields" data-gift-card-fields>
        <legend class="gift-fields__title">Who is it for?</legend>
        <p class="gift-fields__intro">We’ll email the voucher code on the date you choose. Leave the email blank to have it sent to you instead.</p>
        <div class="gift-fields__row">
            <label class="gift-fields__field">
                <span>Their name</span>
                <input type="text" name="gift_card[to]" maxlength="100" autocomplete="off">
            </label>
            <label class="gift-fields__field">
                <span>Their email</span>
                <input type="email" name="gift_card[email]" maxlength="190" autocomplete="off" inputmode="email">
            </label>
        </div>
        <label class="gift-fields__field">
            <span>From</span>
            <input type="text" name="gift_card[from]" maxlength="100" autocomplete="name">
        </label>
        <label class="gift-fields__field">
            <span>Personal message <small>(optional, up to {{ $GC::MESSAGE_MAX }} characters)</small></span>
            <textarea name="gift_card[message]" rows="3" maxlength="{{ $GC::MESSAGE_MAX }}"></textarea>
        </label>
        <label class="gift-fields__field gift-fields__field--date">
            <span>Send it on</span>
            <input type="date" name="gift_card[date]" value="{{ $today->format('Y-m-d') }}" min="{{ $today->format('Y-m-d') }}" max="{{ $today->copy()->addYear()->format('Y-m-d') }}">
            <small>Today = straight away once your order is paid. Vouchers can be used for {{ $GC::expiryMonths() > 0 ? $GC::expiryMonths().' months' : 'as long as you like' }}.</small>
        </label>
    </fieldset>
    <style>
        .gift-fields{border:1px solid #e5e7eb;border-radius:8px;padding:14px 16px 6px;margin:0 0 16px;background:#fafafa}
        .gift-fields__title{font-weight:700;font-size:15px;padding:0 6px;margin-left:-6px}
        .gift-fields__intro{margin:0 0 10px;font-size:13px;color:#6b7280}
        .gift-fields__row{display:grid;grid-template-columns:1fr 1fr;gap:10px}
        .gift-fields__field{display:block;margin:0 0 10px;font-size:13px;font-weight:600}
        .gift-fields__field span{display:block;margin-bottom:4px}
        .gift-fields__field small{font-weight:400;color:#6b7280}
        .gift-fields__field input,.gift-fields__field textarea{display:block;width:100%;box-sizing:border-box;border:1px solid #d1d5db;border-radius:6px;padding:9px 10px;font:inherit;font-weight:400;background:#fff}
        .gift-fields__field textarea{resize:vertical;min-height:70px}
        .gift-fields__field--date input{max-width:220px}
        .gift-fields__field--date small{display:block;margin-top:4px}
        @media (max-width:520px){.gift-fields__row{grid-template-columns:1fr}}
    </style>
@endif
