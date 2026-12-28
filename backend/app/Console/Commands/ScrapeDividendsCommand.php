<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\ScrapeRun;
use App\Models\Stock;
use App\Services\Scraper\DividendHistoryService;
use Illuminate\Console\Command;

class ScrapeDividendsCommand extends Command
{
    protected $signature = 'nepse:dividends
        {--symbol= : One scrip only. Defaults to every scrip a portfolio has traded.}';

    protected $description = 'Crawl the full dividend history of held scrips';

    public function handle(DividendHistoryService $service): int
    {
        $symbol = $this->option('symbol');
        $stocks = $symbol === null
            ? DividendHistoryService::heldStocks()
            : Stock::symbol((string) $symbol)->get();

        if ($stocks->isEmpty()) {
            $this->warn('No matching scrips.');

            return self::FAILURE;
        }

        $run = $service->scrape($stocks);

        $this->info(sprintf(
            '%s: %d scrips, %d dividends found, %d new, %d updated, %d rejected.',
            $run->status,
            $stocks->count(),
            $run->rows_found,
            $run->rows_created,
            $run->rows_updated,
            $run->rows_rejected,
        ));

        if ((array) $run->rejections !== []) {
            $this->table(['Scrip', 'Skipped because'], (array) $run->rejections);
        }

        return $run->status === ScrapeRun::STATUS_FAILED ? self::FAILURE : self::SUCCESS;
    }
}
