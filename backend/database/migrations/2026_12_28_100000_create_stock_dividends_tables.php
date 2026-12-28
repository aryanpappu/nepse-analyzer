<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Every dividend a company has declared, and how many units a portfolio held.
 *
 * Separate from `corporate_actions` on purpose. That table mirrors the
 * "latest proposals" feed and drives the calendar, so putting the same payout
 * in it from a second feed would show each book close twice.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_dividends', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('stock_id')->constrained()->cascadeOnDelete();
            $table->string('external_key', 48)->comment('company fiscal year, suffixed when one year pays twice');
            $table->string('fiscal_period', 32)->comment('the year the profit was made, not the year it is paid');
            $table->decimal('cash_percent', 12, 4)->nullable()->comment('percent of par value, never of price');
            $table->decimal('bonus_percent', 12, 4)->nullable();
            $table->date('announced_on')->nullable();
            $table->date('book_close_on')->nullable()->comment('shares must be bought before this date');
            $table->date('distribution_on')->nullable();
            $table->date('bonus_listing_on')->nullable();
            $table->timestamps();

            $table->unique(['stock_id', 'external_key']);
            $table->index('book_close_on');
        });

        /*
         * Units held on a book close, set by hand. A MeroShare import records
         * one lump dated at its last change, so the ledger cannot say what was
         * held before then; only the holder can.
         */
        Schema::create('dividend_unit_overrides', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('portfolio_id')->constrained()->cascadeOnDelete();
            $table->foreignId('stock_dividend_id')->constrained()->cascadeOnDelete();
            $table->decimal('units', 20, 2);
            $table->timestamps();

            $table->unique(['portfolio_id', 'stock_dividend_id'], 'dividend_overrides_unique');
        });

        // Separates "checked, nothing declared" from "never looked".
        Schema::table('stocks', function (Blueprint $table): void {
            $table->timestamp('dividends_checked_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('stocks', function (Blueprint $table): void {
            $table->dropColumn('dividends_checked_at');
        });

        Schema::dropIfExists('dividend_unit_overrides');
        Schema::dropIfExists('stock_dividends');
    }
};
