<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Units the holder says they had on a book close, where the ledger cannot know. */
class DividendUnitOverride extends Model
{
    protected $fillable = ['portfolio_id', 'stock_dividend_id', 'units'];

    protected function casts(): array
    {
        return ['units' => 'float'];
    }
}
