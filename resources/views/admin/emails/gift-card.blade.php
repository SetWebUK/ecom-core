{{--
    Gift voucher email (Pine\Commerce\Mail\GiftCardDelivery). Same branded wrapper as the order emails (emails.layouts.base).
    Data: $heading, $storeName, $card (GiftCard), $forSomeoneElse, $amount, $expires, $shopUrl
--}}
@extends('emails.layouts.base')

@section('body')
<p style="margin:0 0 16px;">Hi{{ $card->recipient_name ? ' '.e($card->recipient_name) : ' there' }},</p>
@if ($forSomeoneElse && $card->sender_name)
    <p style="margin:0 0 24px;"><strong>{{ $card->sender_name }}</strong> has sent you a {{ $storeName }} gift voucher worth <strong>{{ $amount }}</strong>.</p>
@elseif ($forSomeoneElse)
    <p style="margin:0 0 24px;">Someone has sent you a {{ $storeName }} gift voucher worth <strong>{{ $amount }}</strong>.</p>
@else
    <p style="margin:0 0 24px;">Here is your {{ $storeName }} gift voucher worth <strong>{{ $amount }}</strong>.</p>
@endif

@if ($card->message)
    <table width="100%" cellpadding="0" cellspacing="0" border="0" role="presentation" style="margin:0 0 24px;">
        <tr><td style="padding:16px 20px;background-color:#f7f7f8;border-left:4px solid #FF6700;border-radius:4px;font-style:italic;line-height:1.6;">
            {!! nl2br(e($card->message)) !!}
            @if ($card->sender_name)<br><span style="font-style:normal;color:#6b7280;">– {{ $card->sender_name }}</span>@endif
        </td></tr>
    </table>
@endif

<table width="100%" cellpadding="0" cellspacing="0" border="0" role="presentation" style="margin:0 0 24px;border:2px dashed #d1d5db;border-radius:8px;">
    <tr><td align="center" style="padding:24px 16px;">
        <p style="margin:0 0 6px;color:#6b7280;font-size:13px;text-transform:uppercase;letter-spacing:1px;">Your gift voucher code</p>
        <p style="margin:0 0 10px;font-size:26px;font-weight:700;letter-spacing:2px;color:#1b254f;font-family:Menlo,Consolas,monospace;">{{ $card->code }}</p>
        <p style="margin:0;font-size:18px;font-weight:600;color:#3c3c3c;">{{ $amount }}</p>
    </td></tr>
</table>

<p style="margin:0 0 24px;">
    <a href="{{ $shopUrl }}" style="display:inline-block;background-color:#FF6700;color:#ffffff;text-decoration:none;font-weight:600;padding:12px 24px;border-radius:6px;">Start shopping</a>
</p>

<p style="margin:0 0 8px;"><strong>How to use it:</strong> add what you’d like to your basket, then enter the code above in the discount code box in your basket or at checkout. If you don’t spend it all, the rest stays on the code for next time.</p>
@if ($expires)
    <p style="margin:0 0 16px;">Your voucher can be used until <strong>{{ $expires }}</strong>.</p>
@endif
<p style="margin:0;color:#8a8f98;font-size:12px;">Keep this email safe – anyone with the code can spend the voucher. It can’t be exchanged for cash.</p>
@endsection
