<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\FundNav;
use App\Models\Stock;
use App\Models\StockPrice;
use App\Services\Scraper\FundNavService;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\FeatureTestCase;

final class FundNavMarkTest extends FeatureTestCase
{
    private function fund(string $symbol, ?string $lastTradedOn = '2026-08-04'): Stock
    {
        return Stock::create([
            'symbol' => $symbol,
            'name' => $symbol,
            'instrument_type' => 'mutual_fund',
            'last_price' => 10.44,
            'last_traded_on' => $lastTradedOn,
            'is_active' => true,
        ]);
    }

    private function nav(Stock $fund, string $date, float $nav): void
    {
        FundNav::create(['stock_id' => $fund->id, 'nav_date' => $date, 'nav' => $nav, 'source' => 'test']);
    }

    #[Test]
    public function an_untraded_fund_is_marked_at_its_latest_nav(): void
    {
        $fund = $this->fund('SIPF');
        $this->nav($fund, '2026-11-15', 10.20);
        $this->nav($fund, '2026-11-22', 10.26);

        $this->assertTrue(app(FundNavService::class)->markUntradedFund($fund));

        $fund->refresh();
        $this->assertEqualsWithDelta(10.26, (float) $fund->last_price, 0.0001);
        $this->assertSame('2026-11-22', Carbon::parse($fund->last_traded_on)->toDateString());
    }

    #[Test]
    public function an_exchange_traded_fund_keeps_its_market_price(): void
    {
        $fund = $this->fund('CEF');
        StockPrice::create(['stock_id' => $fund->id, 'trade_date' => '2026-11-20', 'close' => 9.10, 'source' => 'test']);
        $this->nav($fund, '2026-11-22', 10.26);

        $this->assertFalse(app(FundNavService::class)->markUntradedFund($fund));
        $this->assertEqualsWithDelta(10.44, (float) $fund->refresh()->last_price, 0.0001);
    }

    #[Test]
    public function an_older_nav_never_overwrites_a_newer_price(): void
    {
        $fund = $this->fund('SIPG', '2026-11-25');
        $this->nav($fund, '2026-11-22', 10.26);

        $this->assertFalse(app(FundNavService::class)->markUntradedFund($fund));
        $this->assertEqualsWithDelta(10.44, (float) $fund->refresh()->last_price, 0.0001);
    }
}
