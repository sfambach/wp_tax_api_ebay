<?php declare(strict_types=1);

namespace TaxEbay\Core\Listing;

/**
 * Stefan 22.12.: what an offer still lacks before eBay takes it, all at once — not one refusal after another.
 */
final class ListingGaps
{
    public const POSTAL_CODE = 'postal_code';
    public const SHIPPING = 'shipping';
    public const CATEGORY = 'category';

    /** @return list<string> the gaps, in the order they are fixed: settings first, then the offer */
    public static function of(bool $hasLocation, string $postalCode, bool $shippingCovered, bool $hasCategory): array
    {
        return array_values(array_filter([
            $hasLocation || trim($postalCode) !== '' ? '' : self::POSTAL_CODE,
            $shippingCovered ? '' : self::SHIPPING,
            $hasCategory ? '' : self::CATEGORY,
        ]));
    }
}
