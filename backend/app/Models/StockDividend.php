<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One declared dividend: percentages of par value plus the dates around it. */
class StockDividend extends Model
{
    protected $fillable = [
        'stock_id',
        'external_key',
        'fiscal_period',
        'cash_percent',
        'bonus_percent',
        'announced_on',
        'book_close_on',
        'distribution_on',
        'bonus_listing_on',
    ];

    protected function casts(): array
    {
        return [
            'cash_percent' => 'float',
            'bonus_percent' => 'float',
            'announced_on' => 'date',
            'book_close_on' => 'date',
            'distribution_on' => 'date',
            'bonus_listing_on' => 'date',
        ];
    }

    public function stock(): BelongsTo
    {
        return $this->belongsTo(Stock::class);
    }
}
