<?php

declare(strict_types=1);

namespace App\Services\Portfolio;

use App\Models\DividendUnitOverride;
use App\Models\Portfolio;
use App\Models\PortfolioTransaction;
use App\Models\Stock;
use App\Models\StockDividend;
use App\Support\NepaliFiscalYear;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Dividend income by Nepali fiscal year, and each scrip's declared history.
 *
 * Two fiscal years are in play and must not be mixed. A dividend is declared
 * *for* the year the company made the profit (`fiscal_period`), but it is your
 * income in the year its book close falls. Totals here use the second.
 *
 * Figures are entitlements worked out from units held. No source publishes
 * whether the money reached a bank account, so nothing here says "received".
 */
final class DividendReportService
{
    /** Book close passed with units held. */
    public const EARNED = 'earned';

    /** Book close is still ahead; assumes today's units are kept. */
    public const UPCOMING = 'upcoming';

    /** Declared, but no book close published yet. */
    public const ANNOUNCED = 'announced';

    /** The ledger does not know what was held then; the user has to say. */
    public const UNCONFIRMED = 'unconfirmed';

    public const NOT_HELD = 'not_held';

    /**
     * @return array<string, mixed>
     */
    public function report(Portfolio $portfolio, ?Carbon $today = null): array
    {
        $today = ($today ?? Carbon::now((string) config('nepse.timezone')))->copy()->startOfDay();
        $current = NepaliFiscalYear::containing(Carbon::parse($today->toDateString()));
        $previous = NepaliFiscalYear::for($current->bsYear - 1);

        /** @var Collection<int, Collection<int, PortfolioTransaction>> $ledger */
        $ledger = PortfolioTransaction::where('portfolio_id', $portfolio->id)
            ->orderBy('transacted_on')
            ->orderBy('id')
            ->get()
            ->groupBy('stock_id');

        $stocks = Stock::whereIn('id', $ledger->keys())->orderBy('symbol')->get();
        $dividends = StockDividend::whereIn('stock_id', $ledger->keys())
            ->orderByDesc('fiscal_period')
            ->orderByDesc('id')
            ->get()
            ->groupBy('stock_id');
        $overrides = DividendUnitOverride::where('portfolio_id', $portfolio->id)->pluck('units', 'stock_dividend_id');

        // How far back an unknown holding is worth asking about: the first trade
        // whose date is real, and always at least last year. Import dates cannot
        // set this limit, because they are the very dates in doubt.
        $askFrom = $ledger->flatten(1)
            ->reject(static fn (PortfolioTransaction $t): bool => $t->mayPredateItsDate())
            ->map(static fn (PortfolioTransaction $t): string => Carbon::parse($t->transacted_on)->toDateString())
            ->push($previous->start->toDateString())
            ->min();

        $calculator = new DividendCalculator((float) config('nepse.dividends.tax_percent', 5));
        $events = [];
        $scrips = [];

        foreach ($stocks as $stock) {
            $transactions = $ledger->get($stock->id, new Collection);
            $isFund = $stock->instrument_type === 'mutual_fund';
            $par = (float) config($isFund ? 'nepse.dividends.fund_par_value' : 'nepse.dividends.par_value');
            $unitsNow = $calculator->unitsBefore($transactions, $today->copy()->addDay())['units'];

            $history = [];

            foreach ($dividends->get($stock->id, new Collection) as $dividend) {
                $history[] = $this->event(
                    $dividend, $stock, $transactions, $calculator, $par, $unitsNow, $today, $askFrom,
                    $overrides->has($dividend->id) ? (float) $overrides->get($dividend->id) : null,
                );
            }

            array_push($events, ...array_filter(
                $history,
                // A hand-set zero stays listed, or it could never be corrected.
                static fn (array $e): bool => ($e['status'] !== self::NOT_HELD || $e['units_set_by_hand'])
                    && $e['income_year'] !== null,
            ));

            if ($unitsNow > 0) {
                $scrips[] = [
                    'symbol' => $stock->symbol,
                    'name' => $stock->name,
                    'units' => $unitsNow,
                    'par_value' => $par,
                    // Null means the source has no page for it, or it has not
                    // been crawled yet — not that it never paid.
                    'checked_at' => $stock->dividends_checked_at === null
                        ? null : Carbon::parse($stock->dividends_checked_at)->toDateString(),
                    'history' => $history,
                ];
            }
        }

        usort($events, static fn (array $a, array $b): int => [
            $b['book_close_on'] ?? '9999', $a['symbol'],
        ] <=> [
            $a['book_close_on'] ?? '9999', $b['symbol'],
        ]);

        return [
            'as_of' => $today->toDateString(),
            'tax_percent' => (float) config('nepse.dividends.tax_percent', 5),
            'current_year' => $this->yearMeta($current),
            'previous_year' => $this->yearMeta($previous),
            'years' => $this->years($events, $current, $previous),
            'events' => $events,
            'holdings' => $scrips,
        ];
    }

    /**
     * @param  Collection<int, PortfolioTransaction>  $transactions
     * @return array<string, mixed>
     */
    private function event(
        StockDividend $dividend,
        Stock $stock,
        Collection $transactions,
        DividendCalculator $calculator,
        float $par,
        float $unitsNow,
        Carbon $today,
        string $askFrom,
        ?float $override,
    ): array {
        $bookClose = $dividend->book_close_on === null ? null : Carbon::parse($dividend->book_close_on);
        $announced = $dividend->announced_on === null ? null : Carbon::parse($dividend->announced_on);

        $possible = null;

        if ($bookClose === null) {
            // Only a recent announcement is still to come. Old rows simply
            // never had their dates recorded.
            $pending = $announced !== null && $announced->greaterThanOrEqualTo($today->copy()->subYear());
            $units = $pending ? $unitsNow : 0.0;
            $status = $units > 0 ? self::ANNOUNCED : self::NOT_HELD;
        } elseif ($bookClose->toDateString() > $today->toDateString()) {
            $units = $unitsNow;
            $status = $units > 0 ? self::UPCOMING : self::NOT_HELD;
        } else {
            $held = $calculator->unitsBefore($transactions, $bookClose);
            $units = $held['units'];
            $status = match (true) {
                ! $held['complete'] && $bookClose->toDateString() >= $askFrom => self::UNCONFIRMED,
                $units > 0 => self::EARNED,
                default => self::NOT_HELD,
            };
            $possible = $status === self::UNCONFIRMED ? $held['possible'] : null;
        }

        $settled = $bookClose !== null && $bookClose->toDateString() <= $today->toDateString();

        if ($override !== null && $settled) {
            $units = $override;
            $status = $units > 0 ? self::EARNED : self::NOT_HELD;
            $possible = null;
        }

        $incomeDate = $bookClose ?? ($status === self::ANNOUNCED ? $today : null);

        return [
            'id' => $dividend->id,
            'symbol' => $stock->symbol,
            'fiscal_period' => $dividend->fiscal_period,
            'cash_percent' => $dividend->cash_percent,
            'bonus_percent' => $dividend->bonus_percent,
            'announced_on' => $announced?->toDateString(),
            'book_close_on' => $bookClose?->toDateString(),
            'bonus_listing_on' => $dividend->bonus_listing_on === null
                ? null : Carbon::parse($dividend->bonus_listing_on)->toDateString(),
            'income_year' => $incomeDate === null
                ? null : NepaliFiscalYear::containing(Carbon::parse($incomeDate->toDateString()))->key(),
            'status' => $status,
            'units' => $units,
            // Only a starting point for the user: today's lump, which later
            // buys and bonus shares may have made larger than it was then.
            'possible_units' => $possible,
            'possible_net_cash' => $possible === null ? null
                : $calculator->payout($possible, $par, $dividend->cash_percent, $dividend->bonus_percent)['net_cash'],
            'units_set_by_hand' => $override !== null && $settled,
            'can_set_units' => $settled,
        ] + $calculator->payout($units, $par, $dividend->cash_percent, $dividend->bonus_percent);
    }

    /**
     * Newest first, always including this year and last even when both are empty.
     *
     * @param  list<array<string, mixed>>  $events
     * @return list<array<string, mixed>>
     */
    private function years(array $events, NepaliFiscalYear $current, NepaliFiscalYear $previous): array
    {
        $keys = array_unique(array_merge(
            [$current->key(), $previous->key()],
            array_column($events, 'income_year'),
        ));
        rsort($keys);

        return array_map(function (string $key) use ($events): array {
            $year = array_filter($events, static fn (array $e): bool => $e['income_year'] === $key);
            $earned = array_filter($year, static fn (array $e): bool => $e['status'] === self::EARNED);
            $expected = array_filter(
                $year,
                static fn (array $e): bool => in_array($e['status'], [self::UPCOMING, self::ANNOUNCED], true),
            );
            $sum = static fn (array $rows, string $field): float => round(array_sum(array_column($rows, $field)), 2);

            return $this->yearMeta(NepaliFiscalYear::for((int) $key)) + [
                'earned_count' => count($earned),
                'gross_cash' => $sum($earned, 'gross_cash'),
                'tax' => $sum($earned, 'tax'),
                'net_cash' => $sum($earned, 'net_cash'),
                'bonus_units' => $sum($earned, 'bonus_units'),
                'expected_count' => count($expected),
                'expected_net_cash' => $sum($expected, 'net_cash'),
                'unconfirmed_count' => count(array_filter(
                    $year,
                    static fn (array $e): bool => $e['status'] === self::UNCONFIRMED,
                )),
                'unconfirmed_net_cash' => $sum(array_filter(
                    $year,
                    static fn (array $e): bool => $e['status'] === self::UNCONFIRMED,
                ), 'possible_net_cash'),
            ];
        }, array_map(strval(...), $keys));
    }

    /**
     * @return array{key: string, label: string, start: string, end: string}
     */
    private function yearMeta(NepaliFiscalYear $year): array
    {
        return [
            'key' => $year->key(),
            'label' => $year->label(),
            'start' => $year->start->toDateString(),
            'end' => $year->end->toDateString(),
        ];
    }
}
