<?php

declare(strict_types=1);

namespace App\Services\Scraper\Sources;

use App\Exceptions\ScrapeException;
use App\Services\Scraper\CorporateActionFeedParser;
use App\Services\Scraper\CorporateActionRow;
use App\Services\Scraper\HttpFetcher;
use GuzzleHttp\Cookie\CookieJar;

/**
 * One company's full dividend history, from the "Dividend" tab of its
 * ShareSansar page.
 *
 * The calendar's `/proposed-dividend` feed only carries the latest proposal per
 * company. This endpoint goes back ten years or more, but answers for a single
 * company id, so it is asked only about scrips somebody has held.
 *
 * Like the quarterly source it needs a session: one page fetch yields the
 * cookie, the CSRF token and the market-wide symbol/id map.
 */
final class SharesansarDividendSource
{
    private const PATH = '/company-dividend';

    /** Comfortably above any real history; the endpoint returns nothing for very large pages. */
    private const PAGE_LENGTH = 50;

    /** @var array<string, int>|null */
    private ?array $companyIds = null;

    private ?CookieJar $cookies = null;

    private string $csrfToken = '';

    public function __construct(
        private readonly HttpFetcher $http,
        private readonly CorporateActionFeedParser $parser,
    ) {}

    public function key(): string
    {
        return 'sharesansar_dividend';
    }

    /**
     * @return list<CorporateActionRow>|null Null when the site does not list
     *                                       this symbol, which is not the same
     *                                       as "has never paid a dividend".
     *
     * @throws ScrapeException
     */
    public function fetch(string $symbol): ?array
    {
        $this->bootstrap();

        $symbol = strtoupper($symbol);
        $companyId = $this->companyIds[$symbol] ?? null;

        if ($companyId === null) {
            return null;
        }

        $json = $this->http->post(
            $this->key(),
            $this->baseUrl().self::PATH,
            ['company' => $companyId, 'draw' => 1, 'start' => 0, 'length' => self::PAGE_LENGTH],
            [
                'X-CSRF-Token' => $this->csrfToken,
                'X-Requested-With' => 'XMLHttpRequest',
                'Referer' => $this->baseUrl().'/company/'.strtolower($symbol),
            ],
            $this->cookies,
        );

        $rows = $this->parser->parseCompanyDividends($json, $symbol);
        $claimed = $this->parser->recordsTotal($json);

        // An empty answer to a non-empty table is a lapsed session, not a
        // company that never paid.
        if ($rows === [] && $claimed !== null && $claimed > 0) {
            throw ScrapeException::tooFewRows($this->key().':'.$symbol, 0, $claimed);
        }

        return $rows;
    }

    /**
     * @throws ScrapeException
     */
    private function bootstrap(): void
    {
        if ($this->companyIds !== null) {
            return;
        }

        $url = (string) config('nepse.source_config.sharesansar.today_price_url');
        $this->cookies = $this->http->newSession();
        $html = $this->http->get($this->key(), $url, cookies: $this->cookies);

        if (preg_match('/<meta\s+name=["\']_token["\']\s+content=["\']([^"\']+)["\']/i', $html, $token) !== 1) {
            throw ScrapeException::markupChanged($this->key(), 'no CSRF token on '.$url);
        }

        preg_match_all('/\{"id":(\d+),"symbol":"([^"]+)","companyname":/', $html, $matches, PREG_SET_ORDER);

        $ids = [];

        foreach ($matches as $match) {
            $ids[strtoupper(stripslashes($match[2]))] = (int) $match[1];
        }

        if ($ids === []) {
            throw ScrapeException::markupChanged($this->key(), 'no company id map on '.$url);
        }

        $this->csrfToken = $token[1];
        $this->companyIds = $ids;
    }

    private function baseUrl(): string
    {
        $parts = parse_url((string) config('nepse.source_config.sharesansar.today_price_url'));

        return isset($parts['scheme'], $parts['host'])
            ? $parts['scheme'].'://'.$parts['host']
            : 'https://www.sharesansar.com';
    }
}
