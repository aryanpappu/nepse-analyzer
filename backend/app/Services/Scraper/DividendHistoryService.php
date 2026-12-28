<?php

declare(strict_types=1);

namespace App\Services\Scraper;

use App\Exceptions\ScrapeException;
use App\Models\ScrapeRun;
use App\Models\Stock;
use App\Models\StockDividend;
use App\Services\Scraper\Sources\SharesansarDividendSource;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Stores the dividend history of each requested scrip.
 *
 * Rows are updated in place and never deleted: a book close that moves is
 * corrected, and a row the site stops showing stays, because its absence says
 * nothing about whether the dividend was paid.
 */
final class DividendHistoryService
{
    public function __construct(
        private readonly SharesansarDividendSource $source,
        private readonly CorporateActionValidator $validator = new CorporateActionValidator,
    ) {}

    /**
     * Every scrip any portfolio has ever traded, sold ones included — a share
     * sold since may still have earned its dividend.
     *
     * @return Collection<int, Stock>
     */
    public static function heldStocks(): Collection
    {
        return Stock::query()
            ->whereIn('id', DB::table('portfolio_transactions')->select('stock_id')->distinct())
            ->orderBy('symbol')
            ->get();
    }

    /**
     * @param  iterable<Stock>  $stocks
     */
    public function scrape(iterable $stocks): ScrapeRun
    {
        $startedAt = microtime(true);
        $run = ScrapeRun::create([
            'type' => 'dividend_history',
            'source' => $this->source->key(),
            'status' => ScrapeRun::STATUS_RUNNING,
            'started_at' => Carbon::now(),
        ]);

        $found = $created = $updated = $rejected = $answered = $asked = 0;
        $rejections = [];
        $error = null;

        foreach ($stocks as $stock) {
            $asked++;

            try {
                $rows = $this->source->fetch((string) $stock->symbol);
            } catch (ScrapeException $e) {
                // One scrip failing must not cost the others their update.
                $error = $e->getMessage();
                $rejections[] = ['symbol' => $stock->symbol, 'reason' => $error];
                Log::channel('scraper')->warning('Dividend history failed', [
                    'symbol' => $stock->symbol,
                    'error' => $error,
                ]);

                continue;
            }

            $answered++;

            if ($rows === null) {
                $rejections[] = ['symbol' => $stock->symbol, 'reason' => 'not listed on the source'];

                continue;
            }

            foreach ($rows as $row) {
                $found++;
                $row = $this->validator->repair($row)['row'];
                $verdict = $this->validator->validate($row);

                if ($verdict['valid'] !== true) {
                    $rejected++;
                    $rejections[] = [
                        'symbol' => $row->symbol,
                        'reason' => $row->externalKey.': '.($verdict['reason'] ?? 'rejected'),
                    ];

                    continue;
                }

                $dividend = StockDividend::updateOrCreate(
                    ['stock_id' => $stock->id, 'external_key' => $row->externalKey],
                    [
                        'fiscal_period' => $row->fiscalPeriod,
                        'cash_percent' => $row->cashDividendPercent,
                        'bonus_percent' => $row->bonusPercent,
                        'announced_on' => $row->announcedOn?->toDateString(),
                        'book_close_on' => $row->bookCloseOn?->toDateString(),
                        'distribution_on' => $row->distributionOn?->toDateString(),
                        'bonus_listing_on' => $row->listingOn?->toDateString(),
                    ],
                );

                $dividend->wasRecentlyCreated ? $created++ : $updated++;
            }

            $stock->forceFill(['dividends_checked_at' => Carbon::now()])->saveQuietly();
        }

        $run->update([
            'status' => match (true) {
                $asked > 0 && $answered === 0 => ScrapeRun::STATUS_FAILED,
                $error !== null || $rejected > 0 => ScrapeRun::STATUS_PARTIAL,
                default => ScrapeRun::STATUS_SUCCESS,
            },
            'rows_found' => $found,
            'rows_created' => $created,
            'rows_updated' => $updated,
            'rows_rejected' => $rejected,
            'rejections' => array_slice($rejections, 0, 25),
            'error' => $answered === 0 ? $error : null,
            'finished_at' => Carbon::now(),
            'duration_ms' => (int) ((microtime(true) - $startedAt) * 1000),
        ]);

        return $run->refresh();
    }
}
