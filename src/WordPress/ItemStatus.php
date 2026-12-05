<?php declare(strict_types=1);

namespace TaxEbay\WordPress;

use TaxEbay\Core\Listing\ItemStatusClient;
use TaxEbay\Core\OAuth\TokenClient;

/**
 * Answers WP Usefull Blocks' `wp_usefull_blocks_ebay_item_status` (block «UB eBay offers»): 'active' or 'ended' for an item
 * number, null when unknown (no keys, eBay unreachable). Cached, so a page view costs at most one call per item and hour.
 */
final class ItemStatus
{
    public const FILTER = 'wp_usefull_blocks_ebay_item_status';
    private const CACHE = 'taxebay_item_status_';
    private const TOKEN = 'taxebay_app_token';
    private const TTL = HOUR_IN_SECONDS;

    public static function boot(): void
    {
        add_filter(self::FILTER, static fn (mixed $previous, mixed $itemId): mixed => is_string($previous) && $previous !== '' ? $previous : self::of((string) $itemId), 10, 2);
    }

    public static function of(string $itemId): ?string
    {
        if (! preg_match('/^\d{9,15}$/', $itemId)) {
            return null;
        }

        $cached = get_transient(self::CACHE . $itemId);

        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        $keys = Settings::appKeys();

        if ($keys === null) {
            return null;
        }

        try {
            $http   = ApiTransport::budgeted();
            $status = (new ItemStatusClient($keys->environment, $http))->status(self::token($keys, $http), $itemId, time());
        } catch (\Throwable $failure) {
            error_log('taxebay item status ' . $itemId . ': ' . $failure->getMessage());

            return null;
        }

        set_transient(self::CACHE . $itemId, $status, $status === ItemStatusClient::ENDED ? DAY_IN_SECONDS : self::TTL);

        return $status;
    }

    private static function token(\TaxEbay\Core\OAuth\AppKeys $keys, \Taxmod\Core\Http\HttpTransport $http): string
    {
        $cached = get_transient(self::TOKEN);

        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        $tokens = (new TokenClient($keys, $http))->applicationToken(time());
        set_transient(self::TOKEN, $tokens->accessToken, max(60, $tokens->accessExpiresAt - time() - 300));

        return $tokens->accessToken;
    }
}
