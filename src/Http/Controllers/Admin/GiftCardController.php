<?php

namespace Pine\Commerce\Http\Controllers\Admin;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Pine\Commerce\Http\Controllers\Admin\Concerns\AdminIndex;
use Pine\Commerce\Http\Controllers\Controller;
use Pine\Commerce\Models\GiftCard;
use Pine\Commerce\Models\Order;
use Pine\Commerce\Services\Checkout\UkTime;
use Pine\Commerce\Services\GiftCards\GiftCards;

/**
 * Admin › Gift vouchers (feature "gift_cards"): find a voucher by code, email, name or order number; see its balance
 * and history; resend the email (optionally to a corrected address); add or take money with a reason; change the
 * recipient, message, send date or expiry; cancel / re-activate; make a voucher by hand.
 */
class GiftCardController extends Controller
{
    use AdminIndex;

    public const TABS = ['active' => 'Active', 'scheduled' => 'Not sent yet', 'used' => 'Used up', 'expired' => 'Expired', 'disabled' => 'Cancelled'];

    public function index(Request $request): View
    {
        $status = $this->filterValue($request, 'status', self::TABS) ?? 'all';
        $q = $this->searchTerm($request);
        [$sort, $direction] = $this->sorting($request, ['code', 'initial_value', 'balance', 'expires_at', 'created_at'], 'created_at', 'desc');

        $cards = GiftCard::query()->with('order:id,number')
            ->when($q !== '', fn (Builder $query) => $this->search($query, $q))
            ->tap(fn (Builder $query) => $this->scope($query, $status))
            ->orderBy($sort, $direction)->orderByDesc('id')
            ->paginate($this->perPage($request))->withQueryString();

        $tabs = ['all' => ['label' => 'All', 'count' => GiftCard::count()]];
        foreach (self::TABS as $key => $label) {
            $tabs[$key] = ['label' => $label, 'count' => $this->scope(GiftCard::query(), $key)->count()];
        }

        return view('commerce::admin.gift-cards.index', [
            'cards' => $cards,
            'tabs' => $tabs,
            'status' => $status,
            'q' => $q,
            'outstanding' => (float) $this->scope(GiftCard::query(), 'active')->sum('balance'),
        ]);
    }

    protected function search(Builder $query, string $q): void
    {
        $plain = str_replace(['-', ' '], '', strtoupper($q));
        $number = ltrim($q, '#');
        $query->where(fn (Builder $w) => $w
            ->whereRaw("REPLACE(UPPER(code), '-', '') LIKE ?", ['%'.$plain.'%'])
            ->orWhere('recipient_email', 'like', $this->like($q))
            ->orWhere('purchaser_email', 'like', $this->like($q))
            ->orWhere('recipient_name', 'like', $this->like($q))
            ->orWhere('sender_name', 'like', $this->like($q))
            ->orWhereIn('order_id', Order::query()->select('id')->where('number', $number)));
    }

    protected function scope(Builder $query, string $status): Builder
    {
        $now = now();

        return match ($status) {
            'active' => $query->where('status', 'active')->where('balance', '>', 0)
                ->where(fn (Builder $w) => $w->whereNull('expires_at')->orWhere('expires_at', '>', $now)),
            'scheduled' => $query->where('status', 'active')->whereNull('sent_at')->whereNotNull('send_at')->where('send_at', '>', $now),
            'used' => $query->where('status', 'active')->where('balance', '<=', 0),
            'expired' => $query->where('status', 'active')->whereNotNull('expires_at')->where('expires_at', '<=', $now)->where('balance', '>', 0),
            'disabled' => $query->where('status', 'disabled'),
            default => $query,
        };
    }

    public function create(): View
    {
        return view('commerce::admin.gift-cards.create', [
            'expires' => GiftCards::expiryMonths() > 0 ? now()->addMonths(GiftCards::expiryMonths()) : null,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'value' => ['required', 'numeric', 'min:0.01', 'max:10000'],
            'code' => ['nullable', 'string', 'max:40', 'regex:/^[A-Za-z0-9-]+$/', Rule::unique('gift_cards', 'code')],
            'recipient_name' => ['nullable', 'string', 'max:190'],
            'recipient_email' => ['nullable', 'email:rfc', 'max:190'],
            'sender_name' => ['nullable', 'string', 'max:190'],
            'message' => ['nullable', 'string', 'max:'.GiftCards::MESSAGE_MAX],
            'expires_on' => ['nullable', 'date_format:Y-m-d'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'send_now' => ['nullable', 'boolean'],
        ], ['code.regex' => 'The code can only use letters, numbers and dashes.']);

        $card = GiftCards::create([
            'value' => $data['value'],
            'code' => $data['code'] ?? null,
            'recipient_name' => $data['recipient_name'] ?? null,
            'recipient_email' => $data['recipient_email'] ?? null,
            'sender_name' => $data['sender_name'] ?? null,
            'message' => $data['message'] ?? null,
            'expires_at' => $this->expiry($data['expires_on'] ?? null),
            'notes' => $data['notes'] ?? null,
            'note' => 'Made by '.($request->user()?->name ?: 'staff'),
        ], $request->user()?->id);

        $message = 'Gift voucher '.$card->code.' made.';
        if (($data['send_now'] ?? false) && $card->recipient_email) {
            $message .= GiftCards::send($card) ? ' It has been emailed to '.$card->recipient_email.'.' : ' The email could not be sent – try "Resend" below.';
        }

        return redirect()->route('admin.gift-cards.show', $card)->with('success', $message);
    }

    public function show(GiftCard $giftCard): View
    {
        $giftCard->load(['order:id,number,email,status', 'transactions.order:id,number']);
        $staff = \Pine\Commerce\Commerce::userModel()::query()->whereIn('id', $giftCard->transactions->pluck('user_id')->filter()->unique())->pluck('name', 'id');

        return view('commerce::admin.gift-cards.show', ['card' => $giftCard, 'staff' => $staff]);
    }

    public function update(Request $request, GiftCard $giftCard): RedirectResponse
    {
        $data = $request->validate([
            'recipient_name' => ['nullable', 'string', 'max:190'],
            'recipient_email' => ['nullable', 'email:rfc', 'max:190'],
            'sender_name' => ['nullable', 'string', 'max:190'],
            'message' => ['nullable', 'string', 'max:'.GiftCards::MESSAGE_MAX],
            'send_on' => ['nullable', 'date_format:Y-m-d'],
            'expires_on' => ['nullable', 'date_format:Y-m-d'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $sendAt = $giftCard->send_at;
        if ($giftCard->sent_at === null) {
            $sendAt = ($data['send_on'] ?? null) ? Carbon::createFromFormat('!Y-m-d', $data['send_on'], UkTime::TIMEZONE)->setTime(GiftCards::SEND_HOUR, 0)->utc() : null;
        }
        $giftCard->fill([
            'recipient_name' => $data['recipient_name'] ?? null,
            'recipient_email' => isset($data['recipient_email']) ? mb_strtolower($data['recipient_email']) : null,
            'sender_name' => $data['sender_name'] ?? null,
            'message' => $data['message'] ?? null,
            'send_at' => $sendAt,
            'expires_at' => $this->expiry($data['expires_on'] ?? null),
            'notes' => $data['notes'] ?? null,
        ])->save();

        $message = 'Gift voucher saved.';
        if ($giftCard->sent_at === null && $giftCard->status === 'active' && ($sendAt === null || ! $sendAt->isFuture()) && $giftCard->deliveryEmail()) {
            $message .= GiftCards::send($giftCard) ? ' It has been emailed to '.$giftCard->deliveryEmail().'.' : ' The email could not be sent – try "Resend".';
        }

        return back()->with('success', $message);
    }

    public function adjust(Request $request, GiftCard $giftCard): RedirectResponse
    {
        $data = $request->validate([
            'direction' => ['required', 'in:add,remove'],
            'amount' => ['required', 'numeric', 'min:0.01', 'max:10000'],
            'reason' => ['required', 'string', 'max:190'],
        ], ['reason.required' => 'Please give a reason – it is kept in the voucher’s history.']);

        $amount = round((float) $data['amount'], 2) * ($data['direction'] === 'remove' ? -1 : 1);
        try {
            GiftCards::adjust($giftCard, $amount, $data['reason'], $request->user()?->id);
        } catch (\InvalidArgumentException $e) {
            return back()->withErrors(['amount' => $e->getMessage()], 'adjust')->withInput();
        }

        return back()->with('success', sprintf('%s %s. New balance %s.', money(abs($amount)), $amount > 0 ? 'added' : 'taken off', money((float) $giftCard->balance)));
    }

    /** The voucher email exactly as the customer gets it (opens in a new tab). */
    public function email(GiftCard $giftCard): \Illuminate\Http\Response
    {
        return response((new \Pine\Commerce\Mail\GiftCardDelivery($giftCard))->render())
            ->header('X-Robots-Tag', 'noindex')->header('Cache-Control', 'no-store');
    }

    public function resend(Request $request, GiftCard $giftCard): RedirectResponse
    {
        $data = $request->validate(['email' => ['nullable', 'email:rfc', 'max:190']]);
        if (! empty($data['email'])) {
            $giftCard->forceFill(['recipient_email' => mb_strtolower($data['email'])])->save();
        }
        if (! $giftCard->deliveryEmail()) {
            return back()->with('error', 'There is no email address to send this voucher to. Add the recipient’s email first.');
        }

        return GiftCards::send($giftCard)
            ? back()->with('success', 'Gift voucher emailed to '.$giftCard->deliveryEmail().'.')
            : back()->with('error', 'The email could not be sent. Please try again later.');
    }

    public function status(Request $request, GiftCard $giftCard): RedirectResponse
    {
        $by = 'by '.($request->user()?->name ?: 'staff');
        if ($giftCard->status === 'active') {
            GiftCards::disable($giftCard, 'Cancelled '.$by, $request->user()?->id);

            return back()->with('success', 'Gift voucher cancelled – it can no longer be spent.');
        }

        $last = $giftCard->transactions()->where('type', 'disable')->first(); // newest first
        $giftCard->forceFill(['status' => 'active'])->save();
        $restore = $last ? round(-(float) $last->amount, 2) : 0.0;
        if ($restore > 0) {
            GiftCards::adjust($giftCard, $restore, 'Re-activated '.$by, $request->user()?->id);
        }

        return back()->with('success', 'Gift voucher re-activated'.($restore > 0 ? ' with '.money($restore).' to spend.' : '.'));
    }

    protected function expiry(?string $date): ?Carbon
    {
        return $date ? Carbon::createFromFormat('!Y-m-d', $date, UkTime::TIMEZONE)->endOfDay()->utc() : null;
    }
}
