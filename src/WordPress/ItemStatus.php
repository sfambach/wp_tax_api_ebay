<?php declare(strict_types=1);

namespace TaxEbay\WordPress;

use TaxEbay\Core\Listing\CachedItemStatus;
use TaxEbay\Core\Listing\ItemStatusClient;
use TaxEbay\Core\OAuth\TokenClient;

/**
 * Answers WP Usefull Blocks' `wp_usefull_blocks_ebay_item_status` (block «UB eBay offers»): 'active' or 'ended' for an item
 * number, null when unknown (no keys, eBay unreachable). Cached (CachedItemStatus): at most one call per item and hour, after a failure none for ten minutes.
 */
final class ItemStatus
{
    public const FILTER = 'wp_usefull_blocks_ebay_item_status';
    private const CACHE = 'taxebay_item_status_';
    private const TOKEN = 'taxebay_app_token';

    public static function boot(): void
    {
        add_filter(self::FILTER, static fn (mixed $previous, mixed $itemId): mixed => is_string($previous) && $previous !== '' ? $previous : self::of((string) $itemId), 10, 2);
    }

    public static function of(string $itemId): ?string
    {
        if (! preg_match('/^\d{9,15}$/', $itemId)) {
            return null;
        }

        $keys = Settings::appKeys();

        if ($keys === null) {
            return null;
        }

        $cache = new CachedItemStatus(
            static fn (string $id): mixed => get_transient(self::CACHE . $id),
            static function (string $id, string $status, int $ttl): void {
                set_transient(self::CACHE . $id, $status, $ttl);
            },
            static function (string $id) use ($keys): string {
                $http = ApiTransport::budgeted();

                return (new ItemStatusClient($keys->environment, $http))->status(self::token($keys, $http), $id, time());
            },
        );

        try {
            return $cache->of($itemId);
        } catch (\Throwable $failure) {
            error_log('taxebay item status ' . $itemId . ': ' . $failure->getMessage());

            return null;
        }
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
