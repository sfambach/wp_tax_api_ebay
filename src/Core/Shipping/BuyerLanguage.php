<?php declare(strict_types=1);

namespace TaxEbay\Core\Shipping;

/**
 * The language of the parcel insert: the buyer's, not the admin's — the reader is the buyer. German for the German-speaking
 * countries, English for everyone else. The words themselves are software strings of the text domain (AR-2).
 */
final class BuyerLanguage
{
    public const GERMAN = 'de_DE';
    public const ENGLISH = 'en_US';

    private const GERMAN_COUNTRIES = ['DE', 'AT', 'CH', 'LI', 'LU'];

    public static function of(string $countryCode): string
    {
        return in_array(strtoupper($countryCode), self::GERMAN_COUNTRIES, true) ? self::GERMAN : self::ENGLISH;
    }
}
