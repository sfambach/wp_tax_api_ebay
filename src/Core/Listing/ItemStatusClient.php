<?php declare(strict_types=1);

namespace TaxEbay\Core\Listing;

use TaxEbay\Core\Api\EbayApiException;
use TaxEbay\Core\Api\Environment;
use Taxmod\Core\Http\HttpRequest;
use Taxmod\Core\Http\HttpTransport;

/**
 * Whether a listing can still be bought, by its item number (Browse API, application token: no consent needed).
 * Used by public pages that link to his listings and hide the ones that ended or sold out.
 */
final class ItemStatusClient
{
    public const ACTIVE = 'active';
    public const ENDED  = 'ended';

    /** Browse's errors for an item that is gone: not found, ended, not available. */
    private const GONE = [11001, 11002, 11006];

    public function __construct(
        private readonly Environment $environment,
        private readonly HttpTransport $http,
    ) {
    }

    /** @return self::ACTIVE|self::ENDED */
    public function status(string $applicationToken, string $itemId, int $now): string
    {
        if (! preg_match('/^\d{9,15}$/', $itemId)) {
            throw new EbayApiException('Not an eBay item number: ' . $itemId);
        }

        $response = $this->http->send(new HttpRequest(
            'GET',
            $this->environment->apiHost() . '/buy/browse/v1/item/get_item_by_legacy_id?legacy_item_id=' . $itemId,
            ['Authorization' => 'Bearer ' . $applicationToken, 'Accept' => 'application/json', 'X-EBAY-C-MARKETPLACE-ID' => InventoryClient::MARKETPLACE]
        ));

        if ($response->status === 404 || $response->status === 410) {
            return self::ENDED;
        }

        $json = $response->json();

        if ($response->status !== 200) {
            foreach ((array) ($json['errors'] ?? []) as $error) {
                if (in_array((int) ($error['errorId'] ?? 0), self::GONE, true)) {
                    return self::ENDED;
                }
            }

            throw EbayApiException::fromResponse('Reading the item ' . $itemId, $response);
        }

        $end = strtotime((string) ($json['itemEndDate'] ?? ''));

        if ($end !== false && $end <= $now) {
            return self::ENDED;
        }

        foreach ((array) ($json['estimatedAvailabilities'] ?? []) as $availability) {
            if (strtoupper((string) ($availability['estimatedAvailabilityStatus'] ?? '')) === 'OUT_OF_STOCK') {
                return self::ENDED;
            }
        }

        return self::ACTIVE;
    }
}
