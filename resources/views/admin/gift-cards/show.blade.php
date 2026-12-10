{{-- One gift voucher (Admin\GiftCardController@show): balance, who it is for, history, resend, adjust, edit, cancel. --}}
@extends('commerce::admin.layouts.app')

@php
    use Pine\Commerce\Services\Checkout\UkTime;
    $label = $card->statusLabel();
    $color = match ($label) { 'Active' => 'success', 'Not sent yet' => 'info', 'Used up' => 'gray', default => 'danger' };
    $sendOn = $card->send_at ? UkTime::format($card->send_at, 'Y-m-d') : null;
    $expiresOn = $card->expires_at ? UkTime::format($card->expires_at, 'Y-m-d') : null;
@endphp

@section('title', 'Gift voucher '.$card->code)

@section('content')
    <x-admin.page-header :title="$card->code" :back="route('admin.gift-cards.index')" backLabel="Gift vouchers">
        <x-slot:actions>
            <x-admin.button icon="envelope-open" :href="route('admin.gift-cards.email', $card)" target="_blank">View email</x-admin.button>
            <x-admin.button icon="paper-airplane" x-data x-on:click="$dispatch('open-modal', 'resend')" :disabled="$card->status !== 'active'">{{ $card->sent_at ? 'Resend email' : 'Send email now' }}</x-admin.button>
            @if ($card->status === 'active')
                <x-admin.confirm :action="route('admin.gift-cards.status', $card)" method="POST" icon="no-symbol" title="Cancel this voucher?" confirm-label="Cancel voucher"
                                 :message="'The '.money($card->balance).' left on it can no longer be spent. You can re-activate it later.'">Cancel voucher</x-admin.confirm>
            @else
                <x-admin.confirm :action="route('admin.gift-cards.status', $card)" method="POST" icon="arrow-path" :danger="false" title="Re-activate this voucher?" confirm-label="Re-activate"
                                 message="It can be spent again, with the balance it had when it was cancelled.">Re-activate</x-admin.confirm>
            @endif
        </x-slot:actions>
    </x-admin.page-header>

    <div class="layout">
        <div class="layout__main">
            <x-admin.card>
                <div class="row" style="justify-content:space-between;align-items:flex-start;flex-wrap:wrap;gap:16px">
                    <div>
                        <div class="text-sm text-muted">Balance</div>
                        <div style="font-size:28px;font-weight:700;line-height:1.2">{{ money($card->balance) }}</div>
                        <div class="text-sm text-muted">of {{ money($card->initial_value) }}</div>
                    </div>
                    <div class="row gap-2">
                        <x-admin.badge :color="$color" dot>{{ $label }}</x-admin.badge>
                        <x-admin.button size="sm" icon="banknotes" x-data x-on:click="$dispatch('open-modal', 'adjust')">Change balance</x-admin.button>
                    </div>
                </div>
            </x-admin.card>

            <x-admin.card title="Who it is for" subtitle="{{ $card->sent_at ? 'Already sent – saving changes does not send it again (use Resend).' : 'Not sent yet – it is emailed on the send date (blank = as soon as you save).' }}">
                <form method="POST" action="{{ route('admin.gift-cards.update', $card) }}" id="details-form" class="stack-fields">
                    @csrf @method('PUT')
                    <div class="form-grid">
                        <x-admin.input name="recipient_name" label="Recipient name" optional :value="old('recipient_name', $card->recipient_name)" />
                        <x-admin.input name="recipient_email" type="email" label="Recipient email" optional :value="old('recipient_email', $card->recipient_email)"
                                       :help="$card->recipient_email ? null : ($card->purchaser_email ? 'Blank = sent to the buyer, '.$card->purchaser_email.'.' : null)" />
                    </div>
                    <x-admin.input name="sender_name" label="From" optional :value="old('sender_name', $card->sender_name)" />
                    <x-admin.textarea name="message" label="Message" optional rows="3" :value="old('message', $card->message)" />
                    <div class="form-grid">
                        @if (! $card->sent_at)
                            <x-admin.datetime name="send_on" type="date" label="Send on" optional :value="old('send_on', $sendOn)" help="Sent at {{ \Pine\Commerce\Services\GiftCards\GiftCards::SEND_HOUR }}am that day." />
                        @endif
                        <x-admin.datetime name="expires_on" type="date" label="Expires on" optional :value="old('expires_on', $expiresOn)" help="Blank = never expires." />
                    </div>
                    <x-admin.textarea name="notes" label="Staff notes" optional rows="2" :value="old('notes', $card->notes)" />
                    <div class="row"><x-admin.button type="submit" variant="primary">Save</x-admin.button></div>
                </form>
            </x-admin.card>

            <x-admin.card title="History" flush>
                <x-admin.table stack>
                    <x-slot:head>
                        <x-admin.th>When</x-admin.th>
                        <x-admin.th>What</x-admin.th>
                        <x-admin.th align="right">Amount</x-admin.th>
                    </x-slot:head>
                    @foreach ($card->transactions as $t)
                        <tr>
                            <td class="nowrap" data-label="When"><x-admin.time :value="$t->created_at" format="j M Y, H:i" /></td>
                            <td data-label="What">
                                {{ $t->label() }}
                                <div class="cell-sub">
                                    @if ($t->order)<a href="{{ route('admin.orders.show', $t->order) }}">Order #{{ $t->order->number }}</a>@if ($t->note && ! str_starts_with($t->note, 'Order #') && ! str_starts_with($t->note, 'Bought on order')) · {{ $t->note }}@endif
                                    @else{{ $t->note }}@endif
                                    @if ($t->user_id && isset($staff[$t->user_id])) · {{ $staff[$t->user_id] }}@endif
                                </div>
                            </td>
                            <td class="num nowrap" data-label="Amount" style="color:{{ (float) $t->amount < 0 ? 'var(--color-danger, #b91c1c)' : 'inherit' }}">{{ (float) $t->amount < 0 ? '−' : '+' }}{{ money(abs((float) $t->amount)) }}</td>
                        </tr>
                    @endforeach
                </x-admin.table>
            </x-admin.card>
        </div>

        <div class="layout__aside">
            <x-admin.card title="Details">
                <dl class="kv kv--stacked">
                    <dt>Code</dt>
                    <dd class="row gap-1" style="flex-wrap:nowrap"><span class="mono">{{ $card->code }}</span>
                        <button type="button" class="btn btn--ghost btn--icon btn--sm" x-data @click="navigator.clipboard && navigator.clipboard.writeText(@js($card->code))" aria-label="Copy code" title="Copy"><x-admin.icon name="clipboard-document" /></button></dd>
                    <dt>Where it came from</dt>
                    <dd>
                        @if ($card->order)Bought on <a href="{{ route('admin.orders.show', $card->order) }}">order #{{ $card->order->number }}</a>
                        @elseif ($card->source === 'import')Brought over from the old website
                        @else Made by the shop @endif
                    </dd>
                    @if ($card->purchaser_email)<dt>Bought by</dt><dd>{{ $card->purchaser_email }}</dd>@endif
                    <dt>Email</dt>
                    <dd>
                        @if ($card->sent_at)Sent <x-admin.time :value="$card->sent_at" format="j M Y, H:i" /> to {{ $card->deliveryEmail() }}
                        @elseif ($card->send_at && $card->send_at->isFuture())To be sent <x-admin.time :value="$card->send_at" format="j M Y" /> to {{ $card->deliveryEmail() ?: '(no email)' }}
                        @else Not sent @endif
                    </dd>
                    <dt>Expires</dt>
                    <dd>@if ($card->expires_at)<x-admin.time :value="$card->expires_at" format="j M Y" />@else Never @endif</dd>
                    <dt>Made</dt>
                    <dd><x-admin.time :value="$card->created_at" format="j M Y, H:i" /></dd>
                </dl>
            </x-admin.card>
        </div>
    </div>

    <x-admin.modal name="resend" title="{{ $card->sent_at ? 'Resend the voucher email' : 'Send the voucher email now' }}" size="sm" :open="$errors->has('email')">
        <form method="POST" action="{{ route('admin.gift-cards.resend', $card) }}" id="resend-form">
            @csrf
            <x-admin.input name="email" type="email" label="Send to" :value="old('email', $card->deliveryEmail())" help="Change it to correct the recipient’s address – it is saved on the voucher." />
        </form>
        <x-slot:footer>
            <x-admin.button x-on:click="hide()">Cancel</x-admin.button>
            <x-admin.button type="submit" form="resend-form" variant="primary" icon="paper-airplane">Send</x-admin.button>
        </x-slot:footer>
    </x-admin.modal>

    <x-admin.modal name="adjust" title="Change the balance" size="sm" :open="$errors->adjust->isNotEmpty()">
        <form method="POST" action="{{ route('admin.gift-cards.adjust', $card) }}" id="adjust-form" class="stack-fields">
            @csrf
            <div class="stack stack--xs mb-3">
                <label class="check"><input type="radio" class="radio" name="direction" value="add" @checked(old('direction', 'add') === 'add')><span class="check__text"><span class="check__label">Add money</span><span class="check__help">E.g. give back what was spent on a returned item.</span></span></label>
                <label class="check"><input type="radio" class="radio" name="direction" value="remove" @checked(old('direction') === 'remove')><span class="check__text"><span class="check__label">Take money off</span><span class="check__help">E.g. it was spent over the phone.</span></span></label>
            </div>
            <x-admin.money name="amount" label="Amount" required :value="old('amount')" bag="adjust" />
            <x-admin.input name="reason" label="Reason" required :value="old('reason')" bag="adjust" help="Kept in the voucher’s history." />
        </form>
        <x-slot:footer>
            <x-admin.button x-on:click="hide()">Cancel</x-admin.button>
            <x-admin.button type="submit" form="adjust-form" variant="primary">Save</x-admin.button>
        </x-slot:footer>
    </x-admin.modal>
@endsection
