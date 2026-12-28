<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\Portfolio;
use App\Models\PortfolioTransaction;
use App\Models\Stock;
use App\Models\StockDividend;
use App\Models\User;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use Tests\FeatureTestCase;

/**
 * `/dividends`: which fiscal year a payout counts in, and what is held back
 * because the ledger cannot know it.
 */
final class DividendReportTest extends FeatureTestCase
{
    private Portfolio $portfolio;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-28 12:00:00');
        $user = User::factory()->create();
        $this->portfolio = Portfolio::factory()->forUser($user)->default()->create();
        Sanctum::actingAs($user);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function holding(string $symbol, float $units, string $on, ?string $notes = null): Stock
    {
        $stock = Stock::factory()->symbol($symbol)->create();
        PortfolioTransaction::factory()->for($this->portfolio)->for($stock)
            ->buy($units, 400, $on)->create(['notes' => $notes]);

        return $stock;
    }

    private function dividend(Stock $stock, string $period, ?float $cash, ?string $bookClose, ?string $announced = null): StockDividend
    {
        return StockDividend::create([
            'stock_id' => $stock->id, 'external_key' => $period, 'fiscal_period' => $period,
            'cash_percent' => $cash, 'book_close_on' => $bookClose, 'announced_on' => $announced,
        ]);
    }

    private function url(string $suffix = ''): string
    {
        return "/api/portfolios/{$this->portfolio->id}/dividends{$suffix}";
    }

    #[Test]
    public function income_counts_in_the_year_of_the_book_close_not_the_companys_year(): void
    {
        $stock = $this->holding('NTC', 100, '2025-08-01');
        $this->dividend($stock, '2081/2082', 30, '2026-01-04');
        $this->dividend($stock, '2082/2083', 10, '2026-09-30');

        $response = $this->getJson($this->url())->assertOk()
            ->assertJsonPath('data.current_year.label', '2083/84')
            ->assertJsonPath('data.years.0.key', '2083')
            ->assertJsonPath('data.years.1.key', '2082');

        $this->assertJsonNumber($response, 'data.years.0.net_cash', 950);
        $this->assertJsonNumber($response, 'data.years.1.gross_cash', 3000);
        $this->assertJsonNumber($response, 'data.years.1.net_cash', 2850);
    }

    #[Test]
    public function a_dividend_still_to_close_is_expected_and_not_earned(): void
    {
        $stock = $this->holding('NTC', 520, '2026-06-10');
        $this->dividend($stock, '2082/2083', 32, '2027-01-02');
        $this->dividend($this->holding('ILI', 12, '2026-03-01'), '2082/2083', 10, null, '2026-12-23');

        $response = $this->getJson($this->url())->assertOk()
            ->assertJsonPath('data.years.0.earned_count', 0)
            ->assertJsonPath('data.years.0.expected_count', 2);

        $this->assertJsonNumber($response, 'data.years.0.net_cash', 0);
        $this->assertJsonNumber($response, 'data.years.0.expected_net_cash', 15808 + 114);
    }

    #[Test]
    public function an_imported_position_is_unconfirmed_until_the_units_are_set(): void
    {
        $stock = $this->holding('NTC', 520, '2026-06-10', PortfolioTransaction::NOTE_MEROSHARE_LUMP);
        $this->holding('OLD', 10, '2024-01-01');
        $dividend = $this->dividend($stock, '2081/2082', 30, '2026-01-04');
        $this->dividend($stock, '2076/2077', 40, '2021-03-12');

        $response = $this->getJson($this->url())->assertOk()
            // The 2021 payout predates every trade, so it is not in question.
            ->assertJsonCount(1, 'data.events')
            ->assertJsonPath('data.events.0.status', 'unconfirmed');
        $this->assertJsonNumber($response, 'data.years.1.net_cash', 0);
        $this->assertJsonNumber($response, 'data.events.0.possible_units', 520);

        $response = $this->putJson($this->url("/{$dividend->id}/units"), ['units' => 99])->assertOk()
            ->assertJsonPath('data.events.0.status', 'earned')
            ->assertJsonPath('data.events.0.units_set_by_hand', true);
        $this->assertJsonNumber($response, 'data.years.1.net_cash', 2821.5);

        $this->deleteJson($this->url("/{$dividend->id}/units"))->assertOk()
            ->assertJsonPath('data.events.0.status', 'unconfirmed');
    }

    #[Test]
    public function an_import_only_portfolio_is_still_asked_about_last_year(): void
    {
        $stock = $this->holding('NTC', 520, '2026-06-10', PortfolioTransaction::NOTE_MEROSHARE_LUMP);
        $this->dividend($stock, '2081/2082', 30, '2026-01-04');

        $this->getJson($this->url())->assertOk()->assertJsonPath('data.events.0.status', 'unconfirmed');
    }

    #[Test]
    public function a_hand_set_zero_stays_listed_so_it_can_be_corrected(): void
    {
        $stock = $this->holding('NABIL', 288, '2026-06-23', PortfolioTransaction::NOTE_MEROSHARE_LUMP);
        $dividend = $this->dividend($stock, '2081/2082', 12.5, '2025-12-31');

        $response = $this->putJson($this->url("/{$dividend->id}/units"), ['units' => 0])->assertOk()
            ->assertJsonPath('data.events.0.status', 'not_held')
            ->assertJsonPath('data.events.0.units_set_by_hand', true)
            ->assertJsonPath('data.years.1.unconfirmed_count', 0);
        $this->assertJsonNumber($response, 'data.years.1.net_cash', 0);
    }

    #[Test]
    public function funds_pay_on_a_ten_rupee_unit(): void
    {
        $stock = $this->holding('NIBLSF', 1000, '2025-07-18');
        $stock->update(['instrument_type' => 'mutual_fund']);
        $this->dividend($stock, '2081/2082', 7, '2025-07-21');

        $this->assertJsonNumber($this->getJson($this->url())->assertOk(), 'data.years.1.gross_cash', 700);
    }

    #[Test]
    public function units_cannot_be_set_on_a_scrip_or_portfolio_that_is_not_yours(): void
    {
        $dividend = $this->dividend(Stock::factory()->symbol('XYZ')->create(), '2081/2082', 5, '2026-01-04');
        $this->putJson($this->url("/{$dividend->id}/units"), ['units' => 5])->assertNotFound();

        Sanctum::actingAs(User::factory()->create());
        $this->getJson($this->url())->assertForbidden();
    }
}
