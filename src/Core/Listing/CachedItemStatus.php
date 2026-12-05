<?php declare(strict_types=1);

namespace TaxEbay\Core\Listing;

/**
 * The status of an item number through a cache: 'active' one hour, 'ended' one day, a failure ten minutes as unknown,
 * so a public page that asks again does not spend eBay's calls on an item eBay could not answer.
 */
final class CachedItemStatus
{
    public const UNKNOWN = 'unknown';
    public const ACTIVE_TTL = 3600;
    public const ENDED_TTL = 86400;
    public const FAILED_TTL = 600;

    /**
     * @param \Closure(string): mixed               $get   the cached value or false
     * @param \Closure(string, string, int): void   $set
     * @param \Closure(string): string              $ask   'active' or 'ended'; throws when eBay could not answer
     */
    public function __construct(
        private readonly \Closure $get,
        private readonly \Closure $set,
        private readonly \Closure $ask,
    ) {
    }

    public function of(string $itemId): ?string
    {
        $cached = ($this->get)($itemId);

        if (is_string($cached) && $cached !== '') {
            return $cached === self::UNKNOWN ? null : $cached;
        }

        try {
            $status = ($this->ask)($itemId);
        } catch (\Throwable $failure) {
            ($this->set)($itemId, self::UNKNOWN, self::FAILED_TTL);

            throw $failure;
        }

        ($this->set)($itemId, $status, $status === ItemStatusClient::ENDED ? self::ENDED_TTL : self::ACTIVE_TTL);

        return $status;
    }
}
