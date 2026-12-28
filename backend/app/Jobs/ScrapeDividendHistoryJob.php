<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\Scraper\DividendHistoryService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Daily refresh of the dividend history behind the Dividends page.
 *
 * One request per held scrip. No trading-day guard, for the same reason as the
 * corporate calendar: issuers announce dividends on closed days too.
 */
class ScrapeDividendHistoryJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 2;

    public int $timeout = 1800;

    public array $backoff = [180];

    public function uniqueId(): string
    {
        return 'scrape-dividend-history';
    }

    public function uniqueFor(): int
    {
        return 1800;
    }

    public function handle(DividendHistoryService $service): void
    {
        $service->scrape(DividendHistoryService::heldStocks());
    }

    public function failed(Throwable $exception): void
    {
        Log::channel('scraper')->error('Dividend history crawl permanently failed', [
            'error' => $exception->getMessage(),
        ]);
    }
}
