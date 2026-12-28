<?php

declare(strict_types=1);

namespace App\Services\Portfolio;

use App\Enums\TransactionType;
use App\Models\PortfolioTransaction;
use Illuminate\Support\Carbon;

/**
 * What a declared dividend is worth to one position. Pure and DB-free.
 */
final readonly class DividendCalculator
{
    public function __construct(private float $taxPercent) {}

    /**
     * Units held going into a book close.
     *
     * A buy on the book-close date itself is too late, so only earlier rows
     * count. `complete` is false when a parcel dated on or after the book close
     * may really have been bought before it — see
     * {@see PortfolioTransaction::mayPredateItsDate()}. `units` is then the
     * least that was held, and `possible` what it comes to if they all were.
     *
     * @param  iterable<PortfolioTransaction>  $transactions  one scrip's ledger
     * @return array{units: float, possible: float, complete: bool}
     */
    public function unitsBefore(iterable $transactions, Carbon $bookClose): array
    {
        $cutoff = $bookClose->toDateString();
        $units = 0.0;
        $undated = 0.0;

        foreach ($transactions as $transaction) {
            if (Carbon::parse($transaction->transacted_on)->toDateString() >= $cutoff) {
                $undated += $transaction->mayPredateItsDate() ? (float) $transaction->quantity : 0.0;

                continue;
            }

            $type = $transaction->type instanceof TransactionType
                ? $transaction->type
                : TransactionType::from((string) $transaction->type);

            if ($type->increasesQuantity()) {
                $units += (float) $transaction->quantity;
            } elseif ($type->decreasesQuantity()) {
                $units -= (float) $transaction->quantity;
            }
        }

        $units = max(0.0, round($units, 2));

        return [
            'units' => $units,
            'possible' => round($units + $undated, 2),
            'complete' => $undated <= 0.0,
        ];
    }

    /**
     * Tax is charged on the cash and the bonus shares (at par) together, but
     * can only be taken out of the cash. Issuers normally declare just enough
     * cash to cover the bonus, which is why a "0.26% cash + 5% bonus" payout
     * puts nothing in the bank.
     *
     * @return array{gross_cash: float, tax: float, net_cash: float, bonus_units: float}
     */
    public function payout(float $units, float $par, ?float $cashPercent, ?float $bonusPercent): array
    {
        $gross = $units * $par * ($cashPercent ?? 0.0) / 100;
        $bonusUnits = $units * ($bonusPercent ?? 0.0) / 100;
        $tax = min($gross, ($gross + $bonusUnits * $par) * $this->taxPercent / 100);

        // Percentages arrive rounded to four decimals, which leaves a few
        // paisa of "cash" on a payout that only ever covered its own tax.
        $net = $gross - $tax;

        if ($net < $units * $par * 0.0001) {
            $tax = $gross;
            $net = 0.0;
        }

        return [
            'gross_cash' => round($gross, 2),
            'tax' => round($tax, 2),
            'net_cash' => round($net, 2),
            'bonus_units' => round($bonusUnits, 2),
        ];
    }
}
