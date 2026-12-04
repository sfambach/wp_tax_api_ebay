<?php declare(strict_types=1);

namespace TaxEbay\Core\OAuth;

/**
 * What the module asks his consent for: read orders and fees, read who he is, report a shipment (D-976), and list his
 * offers with the business policies of his account (INF-074, D-977). A connection made before the last two asks again.
 */
final class Scopes
{
    /** @return list<string> */
    public static function all(): array
    {
        return [
            'https://api.ebay.com/oauth/api_scope',
            'https://api.ebay.com/oauth/api_scope/sell.fulfillment',
            'https://api.ebay.com/oauth/api_scope/sell.finances',
            'https://api.ebay.com/oauth/api_scope/commerce.identity.readonly',
            'https://api.ebay.com/oauth/api_scope/sell.inventory',
            'https://api.ebay.com/oauth/api_scope/sell.account.readonly',
        ];
    }

    public static function asString(): string
    {
        return implode(' ', self::all());
    }
}
