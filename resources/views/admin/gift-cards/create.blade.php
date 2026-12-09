{{-- Make a gift voucher by hand (Admin\GiftCardController@create/store). --}}
@extends('commerce::admin.layouts.app')

@section('title', 'Make a gift voucher')

@section('content')
    <x-admin.page-header title="Make a gift voucher" :back="route('admin.gift-cards.index')" backLabel="Gift vouchers" />

    <x-admin.form :action="route('admin.gift-cards.store')" save-label="Make voucher">
        <x-admin.card title="Voucher">
            <div class="stack-fields">
            <div class="form-grid">
                <x-admin.money name="value" label="Amount" required :value="old('value')" />
                <x-admin.input name="code" label="Code" optional help="Leave blank for a random code (recommended)." :value="old('code')" />
            </div>
            <x-admin.datetime name="expires_on" type="date" label="Expires on" optional :value="old('expires_on', $expires?->format('Y-m-d'))" help="Leave blank for no expiry." />
            <x-admin.textarea name="notes" label="Staff notes" optional rows="2" :value="old('notes')" help="Only staff see this – e.g. why it was made." />
            </div>
        </x-admin.card>

        <x-admin.card title="Who it is for" subtitle="Optional. Fill in an email to send the voucher straight away.">
            <div class="stack-fields">
            <div class="form-grid">
                <x-admin.input name="recipient_name" label="Recipient name" optional :value="old('recipient_name')" />
                <x-admin.input name="recipient_email" type="email" label="Recipient email" optional :value="old('recipient_email')" />
            </div>
            <x-admin.input name="sender_name" label="From" optional :value="old('sender_name')" />
            <x-admin.textarea name="message" label="Message" optional rows="3" :value="old('message')" />
            <x-admin.checkbox name="send_now" label="Email the voucher to the recipient now" :checked="old('send_now', true)" />
            </div>
        </x-admin.card>
    </x-admin.form>
@endsection
