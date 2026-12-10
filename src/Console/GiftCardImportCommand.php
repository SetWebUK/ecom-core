<?php

namespace Pine\Commerce\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Pine\Commerce\Models\GiftCard;
use Pine\Commerce\Services\Checkout\UkTime;
use Pine\Commerce\Services\GiftCards\GiftCards;
use Throwable;

/**
 * Bring unspent gift voucher codes over from the old shop (feature "gift_cards").
 *
 *   php artisan commerce:gift-cards:import vouchers.csv --dry-run
 *   php artisan commerce:gift-cards:import vouchers.csv
 *
 * The CSV has a header row with a code column (code / number / card_number) and a balance column (balance /
 * remaining / amount). Optional: initial value (initial_value / value), expiry date (expires / expiry /
 * expiration_date, blank = never), recipient_email, recipient_name. Codes with nothing left are skipped.
 * Safe to run again (e.g. with a fresher export on launch day): a code already imported gets the new balance, unless
 * it has been spent on this site since (then it is listed and left alone).
 */
class GiftCardImportCommand extends Command
{
    protected $signature = 'commerce:gift-cards:import {file : CSV with code and balance columns}
        {--dry-run : Only show what would change}';

    protected $description = 'Import unspent gift voucher codes and balances from the old shop (CSV: code, balance, expires…)';

    public function handle(): int
    {
        $rows = $this->rows((string) $this->argument('file'));
        if ($rows === null) {
            return self::FAILURE;
        }
        $dry = (bool) $this->option('dry-run');
        $made = $updated = $unchanged = $skipped = 0;
        $total = 0.0;
        $spentHere = [];

        foreach ($rows as $row) {
            $code = GiftCards::normalise((string) $row['code']);
            $balance = round((float) preg_replace('/[^0-9.\-]/', '', (string) $row['balance']), 2);
            if ($code === '' || $balance <= 0) {
                $skipped++;

                continue;
            }
            $total += $balance;
            $card = GiftCard::where('code', $code)->first();
            if (! $card) {
                if (! $dry) {
                    GiftCards::create([
                        'code' => $code,
                        'value' => $balance,
                        'recipient_email' => filter_var($row['recipient_email'], FILTER_VALIDATE_EMAIL) ? $row['recipient_email'] : null,
                        'recipient_name' => $row['recipient_name'] ?: null,
                        'expires_at' => $this->date($row['expires']),
                        'source' => 'import',
                        'note' => 'Balance from the old website',
                        'notes' => $row['initial_value'] !== '' && (float) $row['initial_value'] > 0 ? 'Old website: originally '.money((float) $row['initial_value']).'.' : null,
                    ]);
                    GiftCard::where('code', $code)->update(['sent_at' => now()]); // already in the customer's inbox from the old shop
                }
                $made++;

                continue;
            }
            if ($card->source !== 'import' || $card->transactions()->whereIn('type', ['redeem', 'refund', 'adjust', 'disable'])->exists()) {
                $spentHere[] = $code;

                continue;
            }
            $change = round($balance - (float) $card->balance, 2);
            if (abs($change) < 0.005) {
                $unchanged++;

                continue;
            }
            if (! $dry) {
                DB::transaction(function () use ($card, $change, $balance) {
                    $card->forceFill(['balance' => $balance, 'initial_value' => max((float) $card->initial_value, $balance)])->save();
                    $card->transactions()->create(['amount' => $change, 'type' => 'import', 'note' => 'Balance updated from the old website']);
                });
            }
            $updated++;
        }

        $this->info(sprintf('%s%d new, %d updated, %d unchanged, %d skipped (nothing left). Total still to spend: %s.',
            $dry ? '[dry run] ' : '', $made, $updated, $unchanged, $skipped, money($total)));
        if ($spentHere) {
            $this->warn(count($spentHere).' already spent or changed on this site, left alone: '.implode(', ', array_slice($spentHere, 0, 20)).(count($spentHere) > 20 ? '…' : ''));
        }

        return self::SUCCESS;
    }

    /** @return list<array{code: string, balance: string, initial_value: string, expires: string, recipient_email: string, recipient_name: string}>|null */
    protected function rows(string $path): ?array
    {
        if (! is_readable($path) || ! ($handle = fopen($path, 'r'))) {
            $this->error("Can't read {$path}.");

            return null;
        }
        $header = array_map(fn ($h) => strtolower(trim(preg_replace('/^\xEF\xBB\xBF/', '', (string) $h))), (array) fgetcsv($handle, 0, ',', '"', ''));
        $col = fn (array $names) => collect($names)->map(fn ($n) => array_search($n, $header, true))->first(fn ($i) => $i !== false);
        $cols = [
            'code' => $col(['code', 'number', 'card_number', 'gift_card_number']),
            'balance' => $col(['balance', 'remaining', 'amount']),
            'initial_value' => $col(['initial_value', 'value', 'original_amount']),
            'expires' => $col(['expires', 'expiry', 'expiration_date', 'expires_at']),
            'recipient_email' => $col(['recipient_email', 'email', 'to_email']),
            'recipient_name' => $col(['recipient_name', 'to', 'to_name']),
        ];
        if ($cols['code'] === null || $cols['balance'] === null) {
            fclose($handle);
            $this->error('The first row must name a code column (code) and a balance column (balance).');

            return null;
        }
        $rows = [];
        while (($row = fgetcsv($handle, 0, ',', '"', '')) !== false) {
            $rows[] = array_map(fn ($i) => $i === null ? '' : trim((string) ($row[$i] ?? '')), $cols);
        }
        fclose($handle);

        return $rows;
    }

    protected function date(string $value): ?Carbon
    {
        $value = trim($value);
        if ($value === '' || str_starts_with($value, '0000')) {
            return null;
        }
        try {
            return Carbon::parse($value, UkTime::TIMEZONE)->endOfDay()->utc();
        } catch (Throwable) {
            return null;
        }
    }
}
