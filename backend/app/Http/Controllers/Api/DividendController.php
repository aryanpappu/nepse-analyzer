<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Concerns\AuthorizesPortfolioAccess;
use App\Http\Controllers\Controller;
use App\Models\DividendUnitOverride;
use App\Models\Portfolio;
use App\Models\StockDividend;
use App\Services\Portfolio\DividendReportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Dividend income and history for one portfolio. Reads stored data only.
 */
class DividendController extends Controller
{
    use AuthorizesPortfolioAccess;

    public function __construct(private readonly DividendReportService $report) {}

    public function index(Request $request, Portfolio $portfolio): JsonResponse
    {
        $this->authorizeOwner($request, $portfolio);

        return response()->json(['data' => $this->report->report($portfolio)]);
    }

    /**
     * Say how many units were held on a past book close.
     *
     * Kept beside the ledger rather than written into it: the position is right
     * already, only its acquisition date is unknown.
     */
    public function setUnits(Request $request, Portfolio $portfolio, StockDividend $dividend): JsonResponse
    {
        $this->authorizeOwner($request, $portfolio);
        $this->assertTraded($portfolio, $dividend);

        $validated = $request->validate([
            'units' => ['required', 'numeric', 'min:0', 'max:100000000'],
        ]);

        DividendUnitOverride::updateOrCreate(
            ['portfolio_id' => $portfolio->id, 'stock_dividend_id' => $dividend->id],
            ['units' => round((float) $validated['units'], 2)],
        );

        return response()->json(['data' => $this->report->report($portfolio)]);
    }

    /** Go back to what the ledger says. */
    public function clearUnits(Request $request, Portfolio $portfolio, StockDividend $dividend): JsonResponse
    {
        $this->authorizeOwner($request, $portfolio);
        $this->assertTraded($portfolio, $dividend);

        DividendUnitOverride::where('portfolio_id', $portfolio->id)
            ->where('stock_dividend_id', $dividend->id)
            ->delete();

        return response()->json(['data' => $this->report->report($portfolio)]);
    }

    private function assertTraded(Portfolio $portfolio, StockDividend $dividend): void
    {
        abort_unless(
            $portfolio->transactions()->where('stock_id', $dividend->stock_id)->exists(),
            404,
        );
    }
}
