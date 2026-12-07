<?php declare(strict_types=1);

namespace TaxEbay\Core\Listing;

/**
 * One offer as the sales module hands it over to be listed (INF-074, D-976): the SKU is the offer's record (`taxmod-<id>`),
 * so every eBay offer belongs to exactly one record. Prices in euro; the postage overrides the shipping policy's first
 * domestic service, the tracked postage its second (Stefan 07.12.: the buyer chooses Großbrief 1,80 € or 2,90 € with tracking).
 * A shipping policy named at the offer wins over the one in the settings.
 */
final class Listing
{
    /**
     * @param list<string>               $images  HTTPS addresses, eBay copies them
     * @param array<string, list<string>> $aspects item specifics, e.g. «Marke» → [«Markenlos»]
     */
    public function __construct(
        public readonly int $record,
        public readonly string $title,
        public readonly string $description,
        public readonly int $quantity,
        public readonly float $price,
        public readonly ?float $postage,
        public readonly array $images,
        public readonly string $categoryId = '',
        public readonly string $condition = 'NEW',
        public readonly array $aspects = [],
        public readonly ?float $postageTracked = null,
        public readonly string $shippingPolicy = '',
    ) {
    }

    public function sku(): string
    {
        return 'taxmod-' . $this->record;
    }

    /** @return array<string, mixed> `mixed`: eBay's JSON nests */
    public function inventoryItem(): array
    {
        return [
            'availability' => ['shipToLocationAvailability' => ['quantity' => max(0, $this->quantity)]],
            'condition'    => $this->condition,
            'product'      => array_filter([
                'title'       => mb_substr($this->title, 0, 80),
                'description' => $this->description,
                'aspects'     => $this->aspects === [] ? ['Marke' => ['Markenlos']] : $this->aspects,
                'imageUrls'   => array_values(array_slice($this->images, 0, 24)),
            ], static fn (mixed $v): bool => $v !== [] && $v !== ''),
        ];
    }

    /**
     * @param array{fulfillment: string, payment: string, return: string, domestic?: int} $policies `domestic`: how many domestic
     *        services the shipping policy has; an override for a service it lacks is left out (eBay would refuse it)
     * @return array<string, mixed>
     */
    public function offer(string $marketplace, string $location, string $categoryId, array $policies): array
    {
        $listingPolicies = [
            'fulfillmentPolicyId' => $policies['fulfillment'],
            'paymentPolicyId'     => $policies['payment'],
            'returnPolicyId'      => $policies['return'],
        ];

        $overrides = self::overrides([1 => $this->postage, 2 => $this->postageTracked], $policies['domestic'] ?? 1);

        if ($overrides !== []) {
            $listingPolicies['shippingCostOverrides'] = $overrides;
        }

        return [
            'sku'                  => $this->sku(),
            'marketplaceId'        => $marketplace,
            'format'               => 'FIXED_PRICE',
            'availableQuantity'    => max(0, $this->quantity),
            'categoryId'           => $categoryId,
            'listingDescription'   => $this->description,
            'listingPolicies'      => $listingPolicies,
            'pricingSummary'       => ['price' => self::money($this->price)],
            'merchantLocationKey'  => $location,
        ];
    }

    /**
     * @param array<int, ?float> $costs priority → euro
     * @return list<array<string, mixed>>
     */
    private static function overrides(array $costs, int $services): array
    {
        $out = [];

        foreach ($costs as $priority => $cost) {
            if ($cost !== null && $priority <= max(1, $services)) {
                $out[] = ['priority' => $priority, 'shippingServiceType' => 'DOMESTIC', 'shippingCost' => self::money($cost)];
            }
        }

        return $out;
    }

    /** @return array{value: string, currency: string} eBay's form of an amount in Euro (also the combined shipping, Shop S2) */
    public static function money(float $euro): array
    {
        return ['value' => number_format($euro, 2, '.', ''), 'currency' => 'EUR'];
    }
}
