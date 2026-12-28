<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Models\PortfolioTransaction;
use App\Services\Portfolio\DividendCalculator;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class DividendCalculatorTest extends TestCase
{
    private function row(string $type, float $quantity, string $on, ?string $notes = null): PortfolioTransaction
    {
        return new PortfolioTransaction([
            'type' => $type, 'quantity' => $quantity, 'transacted_on' => $on, 'notes' => $notes,
        ]);
    }

    private function calculator(): DividendCalculator
    {
        return new DividendCalculator(5.0);
    }

    #[Test]
    public function only_shares_bought_before_the_book_close_count(): void
    {
        $held = $this->calculator()->unitsBefore([
            $this->row('buy', 100, '2025-01-01'),
            $this->row('bonus', 10, '2025-02-01'),
            $this->row('sell', 30, '2025-03-01'),
            $this->row('dividend', 500, '2025-03-02'),
            $this->row('buy', 50, '2025-06-01'),
        ], Carbon::parse('2025-06-01'));

        $this->assertSame(['units' => 80.0, 'possible' => 80.0, 'complete' => true], $held);
    }

    #[Test]
    public function an_imported_lump_dated_later_leaves_the_answer_open(): void
    {
        $lump = $this->row('buy', 520, '2026-06-10', PortfolioTransaction::NOTE_MEROSHARE_LUMP);

        $before = $this->calculator()->unitsBefore([$lump], Carbon::parse('2026-01-04'));
        $after = $this->calculator()->unitsBefore([$lump], Carbon::parse('2027-01-02'));

        $this->assertSame(['units' => 0.0, 'possible' => 520.0, 'complete' => false], $before);
        $this->assertSame(['units' => 520.0, 'possible' => 520.0, 'complete' => true], $after);
    }

    #[Test]
    public function tax_covers_the_bonus_shares_as_well_as_the_cash(): void
    {
        $this->assertSame(
            ['gross_cash' => 3110.4, 'tax' => 227.52, 'net_cash' => 2882.88, 'bonus_units' => 14.4],
            $this->calculator()->payout(288, 100, 10.8, 5),
        );
    }

    #[Test]
    public function cash_that_only_covers_the_bonus_tax_pays_nothing(): void
    {
        foreach ([[0.2632, 5.0], [0.7894, 15.0], [1.25, 23.75]] as [$cash, $bonus]) {
            $this->assertSame(0.0, $this->calculator()->payout(210, 100, $cash, $bonus)['net_cash']);
        }
    }

    #[Test]
    public function tax_never_exceeds_the_cash_it_is_taken_from(): void
    {
        $payout = $this->calculator()->payout(100, 100, null, 20);

        $this->assertSame(0.0, $payout['tax']);
        $this->assertSame(20.0, $payout['bonus_units']);
    }
}
