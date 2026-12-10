{{-- Gift vouchers list (Admin\GiftCardController@index): status tabs, search by code / email / name / order number. --}}
@extends('commerce::admin.layouts.app', ['width' => 'wide'])

@section('title', 'Gift vouchers')

@section('content')
    <x-admin.page-header title="Gift vouchers" subtitle="Codes bought as gift vouchers, made by hand or brought over from the old website. Customers spend them in the discount code box.">
        <x-slot:actions>
            <x-admin.button variant="primary" icon="plus" :href="route('admin.gift-cards.create')">Make a voucher</x-admin.button>
        </x-slot:actions>
    </x-admin.page-header>

    @if ($tabs['all']['count'] === 0)
        <div class="card">
            <x-admin.empty icon="gift" title="No gift vouchers yet"
                           description="When a customer buys a gift voucher product, its code appears here once the order is paid. You can also make one by hand – for a competition prize or a goodwill gesture.">
                <x-admin.button variant="primary" icon="plus" :href="route('admin.gift-cards.create')">Make a voucher</x-admin.button>
            </x-admin.empty>
        </div>
    @else
        <p class="text-sm text-muted mb-3">Still to be spent on active vouchers: <strong>{{ money($outstanding) }}</strong></p>
        <x-admin.card flush>
            <x-admin.status-tabs :tabs="$tabs" :current="$status" />
            <x-admin.filters placeholder="Search by code, email, name or order number" keep="status" />

            @if ($cards->isEmpty())
                <x-admin.empty icon="magnifying-glass" title="No vouchers match" description="Try part of the code, an email address or the order number." size="sm">
                    <x-admin.button :href="route('admin.gift-cards.index')">Clear search</x-admin.button>
                </x-admin.empty>
            @else
                <x-admin.table stack>
                    <x-slot:head>
                        <x-admin.th sort="code">Code</x-admin.th>
                        <x-admin.th>For</x-admin.th>
                        <x-admin.th>Status</x-admin.th>
                        <x-admin.th sort="balance" align="right" first="desc">Balance</x-admin.th>
                        <x-admin.th sort="expires_at">Expires</x-admin.th>
                        <x-admin.th sort="created_at" first="desc" class="hidden-mobile">Made</x-admin.th>
                    </x-slot:head>
                    @foreach ($cards as $card)
                        @php
                            $label = $card->statusLabel();
                            $color = match ($label) { 'Active' => 'success', 'Not sent yet' => 'info', 'Used up' => 'gray', default => 'danger' };
                        @endphp
                        <tr>
                            <td class="stack-title">
                                <a href="{{ route('admin.gift-cards.show', $card) }}" class="row-link mono">{{ $card->code }}</a>
                                <div class="cell-sub">
                                    @if ($card->order)Order <a href="{{ route('admin.orders.show', $card->order) }}">#{{ $card->order->number }}</a>
                                    @elseif ($card->source === 'import')From the old website
                                    @else Made by the shop @endif
                                </div>
                            </td>
                            <td data-label="For">
                                {{ $card->recipient_name ?: '—' }}
                                @if ($card->deliveryEmail())<div class="cell-sub truncate" style="max-width:260px">{{ $card->deliveryEmail() }}</div>@endif
                            </td>
                            <td data-label="Status">
                                <x-admin.badge :color="$color" dot>{{ $label }}</x-admin.badge>
                                @if ($label === 'Not sent yet' && $card->send_at)<div class="cell-sub">Sends <x-admin.time :value="$card->send_at" format="j M Y" /></div>@endif
                            </td>
                            <td class="num" data-label="Balance"><strong>{{ money($card->balance) }}</strong><span class="text-subtle"> / {{ money($card->initial_value) }}</span></td>
                            <td class="nowrap" data-label="Expires">@if ($card->expires_at)<x-admin.time :value="$card->expires_at" format="j M Y" />@else<span class="text-subtle">Never</span>@endif</td>
                            <td class="nowrap text-muted hidden-mobile" data-label="Made"><x-admin.time :value="$card->created_at" format="date" /></td>
                        </tr>
                    @endforeach
                </x-admin.table>
                <x-admin.pagination :paginator="$cards" />
            @endif
        </x-admin.card>
    @endif
@endsection
