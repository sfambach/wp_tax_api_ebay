<?php declare(strict_types=1);

namespace TaxEbay\Core\Api;

use Taxmod\Core\Http\HttpRequest;
use Taxmod\Core\Http\HttpResponse;
use Taxmod\Core\Http\HttpTransport;

/**
 * Counts every call per eBay API and refuses one before it would pass a daily cap — a bug, a loop or a busy button
 * must never run into eBay's call limits (his request 2026-10-21, with eBay's table of default limits).
 *
 * The caps are a tenth of eBay's default daily limits, the day is eBay's: UTC. A normal run needs two to four calls.
 */
final class CallBudget implements HttpTransport
{
    /** API family => own cap per day; eBay's default limit in the comment. */
    public const CAPS = [
        'oauth'       => 500,    // token endpoint: not in eBay's table, kept low
        'identity'    => 500,    // Identity API: 5,000
        'trading'     => 500,    // Trading API: 5,000
        'fulfillment' => 10_000, // Fulfillment API, order resource: 100,000
        'finances'    => 1_500,  // Finances API: 15,000
        'notification' => 200,   // Notification API, public key: 10,000 — a forged signature must not burn it
        'postorder'   => 500,    // Post-Order API, inquiries and cases: not in eBay's table, kept low
        'inventory'   => 5_000,  // Sell Inventory API (listing offers): 2,000,000
        'account'     => 500,    // Sell Account API (business policies): 25,000
        'taxonomy'    => 500,    // Taxonomy API (category suggestions): 5,000
        'browse'      => 500,    // Browse API (status of a listing for public pages): 5,000
        'metadata'    => 500,    // Sell Metadata API (shipping services, N13 instead of GeteBayDetails): kept low, read once per form
    ];

    public function __construct(
        private readonly HttpTransport $inner,
        private readonly CallLedger $ledger,
        private readonly string $day,
    ) {
    }

    public function send(HttpRequest $request): HttpResponse
    {
        $family = self::family($request->url);
        $counts = $this->ledger->counts($this->day);
        $used = $counts[$family] ?? 0;

        if ($used >= self::CAPS[$family]) {
            throw new EbayApiException(sprintf('Daily cap for the %s API reached (%d calls); next try after midnight UTC', $family, $used));
        }

        $counts[$family] = $used + 1;
        $this->ledger->store($this->day, $counts);
        $response = $this->inner->send($request);

        if ($response->status === 429) {
            throw new EbayApiException(sprintf('eBay refuses more %s calls for now (HTTP 429)', $family));
        }

        return $response;
    }

    public static function family(string $url): string
    {
        $path = (string) parse_url($url, PHP_URL_PATH);

        return match (true) {
            str_contains($path, '/identity/v1/oauth2/') => 'oauth',
            str_contains($path, '/commerce/identity/')  => 'identity',
            str_contains($path, '/ws/api.dll')          => 'trading',
            str_contains($path, '/sell/fulfillment/')   => 'fulfillment',
            str_contains($path, '/sell/finances/')      => 'finances',
            str_contains($path, '/commerce/notification/') => 'notification',
            str_contains($path, '/post-order/')         => 'postorder',
            str_contains($path, '/sell/inventory/')     => 'inventory',
            str_contains($path, '/sell/account/')       => 'account',
            str_contains($path, '/commerce/taxonomy/')  => 'taxonomy',
            str_contains($path, '/buy/browse/')         => 'browse',
            str_contains($path, '/sell/metadata/')      => 'metadata',
            default => throw new EbayApiException('No call budget for ' . $path),
        };
    }
}
