<?php declare(strict_types=1);

namespace TaxEbay\Core\Listing;

use TaxEbay\Core\Api\EbayApiException;
use TaxEbay\Core\Api\Environment;
use Taxmod\Core\Http\HttpRequest;
use Taxmod\Core\Http\HttpResponse;
use Taxmod\Core\Http\HttpTransport;

/**
 * Lists his offers through the Sell Inventory API (verkauf.md §3, D-977): «prepare» writes the inventory item and an
 * unpublished offer, «publish» lists it, «withdraw» ends it, «delete» takes a prepared offer back (D-1611). Needs the scopes
 * sell.inventory and sell.account; the business policies come from his account.
 *
 * ⚠️ Field names follow eBay's documentation; not measured against a live account yet.
 */
final class InventoryClient
{
    public const MARKETPLACE = 'EBAY_DE';
    /** eBay's category tree of ebay.de. */
    private const TREE = '77';
    public const LOCATION = 'taxmod';

    public function __construct(
        private readonly Environment $environment,
        private readonly HttpTransport $http,
        /** Waits before the one retry; tests pass a no-op. */
        private readonly ?\Closure $pause = null,
    ) {
    }

    /**
     * Writes the item and creates or updates its offer, unpublished.
     *
     * @param array{fulfillment: string, payment: string, return: string, domestic?: int} $policies
     * @return string eBay's offer id
     */
    public function prepare(string $token, Listing $listing, string $location, string $categoryId, array $policies): string
    {
        $this->expect($this->send($token, 'PUT', '/sell/inventory/v1/inventory_item/' . rawurlencode($listing->sku()), $listing->inventoryItem()), [200, 201, 204], 'Writing the item ' . $listing->sku());

        $body     = $listing->offer(self::MARKETPLACE, $location, $categoryId, $policies);
        $existing = $this->offerOf($token, $listing->sku());

        if ($existing !== null) {
            $this->expect($this->send($token, 'PUT', '/sell/inventory/v1/offer/' . rawurlencode($existing), $body), [200, 204], 'Updating the offer ' . $existing);

            return $existing;
        }

        $answer = $this->expect($this->send($token, 'POST', '/sell/inventory/v1/offer', $body), [200, 201], 'Creating the offer');
        $offer  = (string) ($answer['offerId'] ?? '');

        return $offer !== '' ? $offer : throw new EbayApiException('Creating the offer: eBay named no offer id');
    }

    /** @return string the listing's number at eBay */
    public function publish(string $token, string $offerId): string
    {
        $answer  = $this->expect($this->send($token, 'POST', '/sell/inventory/v1/offer/' . rawurlencode($offerId) . '/publish'), [200], 'Listing the offer ' . $offerId);
        $listing = (string) ($answer['listingId'] ?? '');

        return $listing !== '' ? $listing : throw new EbayApiException('Listing the offer: eBay named no listing');
    }

    /**
     * Stefan 02.01.2027: a listing made by hand (with its SKU) becomes inventory item + offer; the listing keeps running.
     *
     * @return array{sku: string, offer_id: string}
     */
    public function migrate(string $token, string $listingId): array
    {
        $answer = $this->expect($this->send($token, 'POST', '/sell/inventory/v1/bulk_migrate_listing', ['requests' => [['listingId' => $listingId]]]), [200, 207], 'Übernahme des Angebots ' . $listingId);
        $one    = (array) ($answer['responses'][0] ?? []);
        $item   = (array) ($one['inventoryItems'][0] ?? []);
        $offer  = (string) ($item['offerId'] ?? '');

        if ((int) ($one['statusCode'] ?? 0) !== 200 || $offer === '') {
            $why = array_map(static fn (mixed $e): string => is_array($e) ? trim((string) ($e['longMessage'] ?? $e['message'] ?? '')) . (isset($e['errorId']) ? ' (' . $e['errorId'] . ')' : '') : '', (array) ($one['errors'] ?? []));

            throw new EbayApiException('Übernahme des Angebots ' . $listingId . ': ' . (implode(' | ', array_filter($why)) ?: 'eBay hat kein Angebot genannt'));
        }

        return ['sku' => (string) ($item['sku'] ?? ''), 'offer_id' => $offer];
    }

    /** Ends the listing; the offer stays, unpublished, and can be listed again. */
    public function withdraw(string $token, string $offerId): void
    {
        $this->expect($this->send($token, 'POST', '/sell/inventory/v1/offer/' . rawurlencode($offerId) . '/withdraw'), [200, 204], 'Ending the offer ' . $offerId);
    }

    /** Takes back an unpublished offer and its item (D-1611); one that is gone already counts as taken back. */
    public function delete(string $token, string $offerId, string $sku): void
    {
        $this->expect($this->send($token, 'DELETE', '/sell/inventory/v1/offer/' . rawurlencode($offerId)), [200, 204, 404], 'Deleting the offer ' . $offerId);
        $this->expect($this->send($token, 'DELETE', '/sell/inventory/v1/inventory_item/' . rawurlencode($sku)), [200, 204, 404], 'Deleting the item ' . $sku);
    }

    /** The quantity of a listed offer (verkauf.md §2 step 3); 0 is refused by eBay — end the offer instead. */
    public function updateQuantity(string $token, string $sku, string $offerId, int $quantity): void
    {
        $this->expect($this->send($token, 'POST', '/sell/inventory/v1/bulk_update_price_quantity', ['requests' => [[
            'sku' => $sku,
            'shipToLocationAvailability' => ['quantity' => $quantity],
            'offers' => [['offerId' => $offerId, 'availableQuantity' => $quantity]],
        ]]]), [200], 'Changing the quantity of ' . $sku);
    }

    public function offerOf(string $token, string $sku): ?string
    {
        $response = $this->send($token, 'GET', '/sell/inventory/v1/offer?' . http_build_query(['sku' => $sku, 'marketplace_id' => self::MARKETPLACE], '', '&', PHP_QUERY_RFC3986));

        if ($response->status === 404) {
            return null;
        }

        $answer = $this->expect($response, [200], 'Reading the offer of ' . $sku);
        $offer  = (string) ($answer['offers'][0]['offerId'] ?? '');

        return $offer === '' ? null : $offer;
    }

    /** His first inventory location, or one created from the postal code (once). */
    public function location(string $token, string $postalCode, string $city): string
    {
        $key = $this->existingLocation($token);

        if ($key !== null) {
            return $key;
        }

        return $this->createLocation($token, $postalCode, $city);
    }

    /** Makes the module's item location from the postal code in the eBay settings. */
    public function createLocation(string $token, string $postalCode, string $city): string
    {
        if (trim($postalCode) === '') {
            throw new EbayApiException('No item location at eBay yet: enter the postal code in the eBay settings.');
        }

        $this->expect($this->send($token, 'POST', '/sell/inventory/v1/location/' . self::LOCATION, [
            'location'      => ['address' => array_filter(['postalCode' => trim($postalCode), 'city' => trim($city), 'country' => 'DE'])],
            'locationTypes' => ['WAREHOUSE'],
            'name'          => 'Taxmod',
            'merchantLocationStatus' => 'ENABLED',
        ]), [200, 201, 204], 'Creating the item location');

        return self::LOCATION;
    }

    /** The first enabled item location at eBay; null when there is none yet. */
    public function existingLocation(string $token): ?string
    {
        $answer = $this->expect($this->send($token, 'GET', '/sell/inventory/v1/location?limit=20'), [200], 'Reading the item locations');

        foreach ((array) ($answer['locations'] ?? []) as $location) {
            $key = (string) ($location['merchantLocationKey'] ?? '');

            if ($key !== '' && strtoupper((string) ($location['merchantLocationStatus'] ?? 'ENABLED')) === 'ENABLED') {
                return $key;
            }
        }

        return null;
    }

    /**
     * His business policies: by name where a part of the name is given, else the default one, else the first.
     *
     * @param array{fulfillment?: string, payment?: string, return?: string} $names
     * @return array{fulfillment: string, payment: string, return: string, domestic?: int}
     */
    public function policies(string $token, array $names = []): array
    {
        $found = $this->findPolicies($token, $names);

        foreach (self::POLICY_LISTS as $kind => $list) {
            $found[$kind] ?? throw new EbayApiException(sprintf('No %s policy in the eBay account: create one under «Geschäftsrichtlinien».', $kind));
        }

        /** @var array{fulfillment: string, payment: string, return: string, domestic?: int} $found */
        return $found;
    }

    private const POLICY_LISTS = ['fulfillment' => 'fulfillmentPolicies', 'payment' => 'paymentPolicies', 'return' => 'returnPolicies'];

    /**
     * Stefan 22.12.: the policies of these kinds without refusing a missing one — null where the account has none, so every gap
     * of a listing can be named at once.
     *
     * @param array{fulfillment?: string, payment?: string, return?: string} $names
     * @param list<string>                                                   $kinds of fulfillment, payment, return
     * @return array{fulfillment?: ?string, payment?: ?string, return?: ?string, domestic?: int}
     */
    public function findPolicies(string $token, array $names = [], array $kinds = ['fulfillment', 'payment', 'return']): array
    {
        $out = [];

        foreach (self::POLICY_LISTS as $kind => $list) {
            if (! in_array($kind, $kinds, true)) {
                continue;
            }

            $answer   = $this->expect($this->send($token, 'GET', '/sell/account/v1/' . $kind . '_policy?marketplace_id=' . self::MARKETPLACE), [200], 'Reading the ' . $kind . ' policies');
            $all      = (array) ($answer[$list] ?? []);

            $out[$kind] = self::choose($all, $kind . 'PolicyId', (string) ($names[$kind] ?? ''));

            if ($kind === 'fulfillment') {
                foreach ($all as $policy) {
                    if ((string) ($policy['fulfillmentPolicyId'] ?? '') === $out[$kind]) {
                        $out['domestic'] = count(self::domesticServices($policy));
                    }
                }
            }
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $policy
     * @return list<string> the codes of its domestic services by priority
     */
    private static function domesticServices(array $policy): array
    {
        $services = [];

        foreach ((array) ($policy['shippingOptions'] ?? []) as $option) {
            if (($option['optionType'] ?? '') !== 'DOMESTIC') {
                continue;
            }

            foreach ((array) ($option['shippingServices'] ?? []) as $service) {
                $services[(int) ($service['sortOrder'] ?? count($services) + 1)] = (string) ($service['shippingServiceCode'] ?? '');
            }
        }

        ksort($services);

        return array_values($services);
    }

    /** eBay's suggestion of a category for a title on ebay.de; '' when it has none. */
    public function suggestCategory(string $token, string $title): string
    {
        $response = $this->send($token, 'GET', '/commerce/taxonomy/v1/category_tree/' . self::TREE . '/get_category_suggestions?' . http_build_query(['q' => mb_substr($title, 0, 80)], '', '&', PHP_QUERY_RFC3986));

        if ($response->status !== 200) {
            return '';
        }

        return (string) ($response->json()['categorySuggestions'][0]['category']['categoryId'] ?? '');
    }

    /**
     * @param list<array<string, mixed>> $policies
     * @return array<string, mixed>|null the first whose name holds $name
     */
    private static function named(array $policies, string $name): ?array
    {
        foreach ($name === '' ? [] : $policies as $policy) {
            if (mb_stripos((string) ($policy['name'] ?? ''), $name) !== false) {
                return (array) $policy;
            }
        }

        return null;
    }

    /**
     * @param list<array<string, mixed>> $policies
     */
    private static function choose(array $policies, string $idKey, string $name): ?string
    {
        $named = self::named($policies, $name);

        if ($named !== null) {
            return (string) $named[$idKey];
        }

        foreach ($policies as $policy) {
            foreach ((array) ($policy['categoryTypes'] ?? []) as $type) {
                if (! empty($type['default'])) {
                    return (string) $policy[$idKey];
                }
            }
        }

        return isset($policies[0][$idKey]) ? (string) $policies[0][$idKey] : null;
    }

    /** @param array<string, mixed>|null $body */
    private function send(string $token, string $method, string $path, ?array $body = null): HttpResponse
    {
        $headers = [
            'Authorization'           => 'Bearer ' . $token,
            'Accept'                  => 'application/json',
            'Content-Language'        => 'de-DE',
            'X-EBAY-C-MARKETPLACE-ID' => self::MARKETPLACE,
        ];

        // eBay refuses a POST without a media type even when it has no body (2005, e.g. publish, withdraw, opt_in).
        if ($body !== null || $method === 'POST') {
            $headers['Content-Type'] = 'application/json';
        }

        $request  = new HttpRequest($method, $this->environment->apiHost() . $path, $headers, $body === null ? '' : (string) json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $response = $this->http->send($request);

        // eBay's 25001 «system error» (HTTP 5xx) is mostly passing: a repeatable call (PUT, GET, DELETE) is tried once more.
        if ($response->status >= 500 && in_array($method, ['PUT', 'GET', 'DELETE'], true)) {
            ($this->pause ?? static fn () => sleep(3))();
            $response = $this->http->send($request);
        }

        return $response;
    }

    /**
     * @param list<int> $ok
     * @return array<string, mixed>
     */
    private function expect(HttpResponse $response, array $ok, string $what): array
    {
        if (! in_array($response->status, $ok, true)) {
            if ($response->status === 403 || $response->status === 401) {
                throw new EbayApiException($what . ': eBay refused (HTTP ' . $response->status . '). Connect again in the eBay settings, so the module may list offers.');
            }

            throw EbayApiException::fromResponse($what, $response);
        }

        return $response->json();
    }
}
