<?php declare(strict_types=1);

namespace TaxEbay\WordPress;

use TaxEbay\Core\Api\EbayApiException;
use TaxEbay\Core\Sales\SaleMapper;
use TaxEbay\Core\Sales\SalesClient;

/**
 * N22a (2.0, provisional): the fees eBay charged for sales already in the books, for the sales module to fill in where the
 * sale holds none (most sales came in before the fee was read). Read only; the sales module writes.
 *
 * `apply_filters('taxmod_ebay_order_fees', null, ['orders' => list<string>])` answers order id → fee in €, or a WP_Error.
 * Orders eBay does not return (older than two years, not his) are left out.
 */
final class OrderFees
{
    public const FILTER = 'taxmod_ebay_order_fees';
    /** One look covers at most this many orders, ten calls to eBay. */
    public const MAX_ORDERS = 500;

    public static function boot(): void
    {
        add_filter(self::FILTER, static fn (mixed $previous, mixed $args): mixed => $previous !== null ? $previous : self::of($args), 10, 2);
    }

    private static function of(mixed $args): array|\WP_Error
    {
        if (! current_user_can(\Taxmod\WordPress\Rights::CONFIGURE)) {
            return new \WP_Error('taxebay_forbidden', __('eBay: reading fees is for administrators.', 'taxebay'));
        }

        $ids = is_array($args) && is_array($args['orders'] ?? null) ? $args['orders'] : [];
        $ids = array_slice(array_values(array_unique(array_filter(array_map(static fn (mixed $id): string => trim((string) $id), $ids),
            static fn (string $id): bool => preg_match('/^[0-9][0-9-]{5,40}$/', $id) === 1))), 0, self::MAX_ORDERS);

        if ($ids === []) {
            return [];
        }

        try {
            $keys   = Settings::appKeys() ?? throw new EbayApiException(__('The app keys are missing.', 'taxebay'));
            $orders = (new SalesClient($keys->environment, ApiTransport::budgeted()))->ordersByIds(Plugin::listingToken(), $ids);
        } catch (EbayApiException $e) {
            return new \WP_Error('taxebay_fees', $e->getMessage());
        }

        $out = [];

        foreach ($orders as $order) {
            $fee = SaleMapper::fee($order);

            if ($fee !== null && is_string($order['orderId'] ?? null)) {
                $out[$order['orderId']] = $fee;
            }
        }

        return $out;
    }
}
