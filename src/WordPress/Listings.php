<?php declare(strict_types=1);

namespace TaxEbay\WordPress;

use TaxEbay\Core\Api\EbayApiException;
use TaxEbay\Core\Listing\InventoryClient;
use TaxEbay\Core\Listing\Listing;
use TaxEbay\Core\Listing\ListingGaps;
use TaxEbay\Core\Listing\ListingText;
use TaxEbay\Core\Listing\ShippingPolicyMaker;

/**
 * INF-074, D-977: listing an offer is the sales module's process (D-1632); this module only talks to eBay. The sales module
 * asks through filters, each answering what came in when another callback answered first:
 *
 * - `taxmod_ebay_listing_ready` → '' when listing works, else why not;
 * - `taxmod_ebay_listing_check` (`['text' => …]`) → the parts eBay would refuse (D-1690: no addresses);
 * - `taxmod_ebay_listing_prepare` (`['record', 'title', 'text', 'quantity', 'price', 'postage', 'images', 'category']`, optional
 *   `shipping` = `[['name', 'service', 'carrier', 'cost']]`, Stefan 07.12.) → `['offer_id', 'category']`: item and offer at eBay,
 *   unpublished; with `shipping` the module writes a shipping policy of just these services (named by them) and uses it;
 * - `taxmod_ebay_shipping_services` → `[code => ['name', 'carrier']]`: eBay's domestic services on ebay.de (kept a week), the list
 *   the shipping module seeds its methods from;
 * - `taxmod_ebay_listing_publish` (`['offer_id']`) → `['listing_id']`, only for administrators and within the day's limit (D-978);
 * - `taxmod_ebay_listing_end` (`['offer_id']`) → true: the listing ends, the offer stays;
 * - `taxmod_ebay_listing_delete` (`['offer_id', 'record']`) → true: a prepared offer taken back (D-1611);
 * - `taxmod_ebay_listing_quantity` (`['offer_id', 'record', 'quantity']`) → true: the quantity on offer (Shop S2, after a sale
 *   on another channel); at 0 the sales module ends the listing instead;
 * - `taxmod_ebay_listing_migrate` (`['record', 'listing_id']`) → `['offer_id', 'listing_id']`: a listing he made by hand gets the SKU
 *   `taxmod-<record>` and is taken over into the Inventory API (Stefan 02.01.2027); it keeps running;
 * - `taxmod_ebay_seller_items` → the address of his other offers on ebay.de (seller from the connection), '' when not connected
 *   (Stefan 28.12.: «Link zu meinen anderen Angeboten»).
 *
 * Shop S2: the module registers itself as the channel «ebay» in the sales module's `taxmod_sales_channels` — an array, so it
 * needs no class of that module (modular, Stefan 06.12.).
 *
 * A failure answers a WP_Error with a message fit to show.
 */
final class Listings
{
    public const READY = 'taxmod_ebay_listing_ready';
    public const CHECK = 'taxmod_ebay_listing_check';
    public const PREPARE = 'taxmod_ebay_listing_prepare';
    public const PUBLISH = 'taxmod_ebay_listing_publish';
    public const END = 'taxmod_ebay_listing_end';
    public const DELETE = 'taxmod_ebay_listing_delete';
    public const QUANTITY = 'taxmod_ebay_listing_quantity';
    public const MIGRATE = 'taxmod_ebay_listing_migrate';
    public const SERVICES = 'taxmod_ebay_shipping_services';
    public const CHANNELS = 'taxmod_sales_channels';
    public const PREFIX = 'taxmod_ebay_listing_';
    public const SELLER_ITEMS = 'taxmod_ebay_seller_items';

    /** D-978: listing is for administrators only — the right to configure Taxmod (D-1585), as the eBay connection itself. */
    public const RIGHT = \Taxmod\WordPress\Rights::CONFIGURE;

    public static function boot(): void
    {
        add_filter(self::CHANNELS, static fn (mixed $channels): array => (is_array($channels) ? $channels : []) + ['ebay' => [
            'label'   => 'eBay',
            'prefix'  => self::PREFIX,
            'address' => 'https://www.ebay.de/itm/%s',
        ]]);
        add_filter(self::QUANTITY, static fn (mixed $previous, mixed $args): mixed => $previous !== null ? $previous : self::safely(static function () use ($args): bool {
            self::mayList();
            $quantity = is_array($args) ? (int) ($args['quantity'] ?? 0) : 0;
            $record   = is_array($args) ? (int) ($args['record'] ?? 0) : 0;

            if ($quantity < 1 || $record < 1) {
                throw new EbayApiException(__('eBay: a quantity needs the offer and at least one piece – end the offer instead.', 'taxebay'));
            }

            self::client()->updateQuantity(Plugin::listingToken(), 'taxmod-' . $record, self::offerId($args), $quantity);

            return true;
        }), 10, 2);
        add_filter(self::SERVICES, static fn (mixed $previous): mixed => $previous !== null ? $previous : self::safely(static function (): array {
            self::mayList();

            return Plugin::shippingServices(true);
        }), 10, 1);
        add_filter(self::SELLER_ITEMS, static fn (mixed $previous): mixed => is_string($previous) && $previous !== '' ? $previous
            : ListingText::sellerItems((string) (Settings::connection()['username'] ?? '')), 10, 1);
        add_filter(self::READY, static fn (mixed $previous): mixed => is_string($previous) ? $previous : self::notReady(), 10, 1);
        add_filter(self::CHECK, static fn (mixed $previous, mixed $args): mixed => is_array($previous) ? $previous
            : ListingText::offending(is_array($args) ? (string) ($args['text'] ?? '') : ''), 10, 2);
        add_filter(self::PREPARE, static fn (mixed $previous, mixed $args): mixed => $previous !== null ? $previous : self::safely(static fn (): array => self::prepare(is_array($args) ? $args : [])), 10, 2);
        add_filter(self::MIGRATE, static fn (mixed $previous, mixed $args): mixed => $previous !== null ? $previous : self::safely(static fn (): array => self::migrate(is_array($args) ? $args : [])), 10, 2);
        add_filter(self::PUBLISH, static fn (mixed $previous, mixed $args): mixed => $previous !== null ? $previous : self::safely(static fn (): array => self::publish(is_array($args) ? $args : [])), 10, 2);
        add_filter(self::END, static fn (mixed $previous, mixed $args): mixed => $previous !== null ? $previous : self::safely(static function () use ($args): bool {
            self::client()->withdraw(Plugin::listingToken(), self::offerId($args));

            return true;
        }), 10, 2);
        add_filter(self::DELETE, static fn (mixed $previous, mixed $args): mixed => $previous !== null ? $previous : self::safely(static function () use ($args): bool {
            self::client()->delete(Plugin::listingToken(), self::offerId($args), 'taxmod-' . (int) (is_array($args) ? ($args['record'] ?? 0) : 0));

            return true;
        }), 10, 2);
    }

    /** '' when an offer can be listed, else the reason, fit to show. */
    public static function notReady(): string
    {
        return match (true) {
            Settings::appKeys() === null    => __('eBay: the app keys are missing.', 'taxebay'),
            Settings::connection() === null => __('eBay: not connected yet.', 'taxebay'),
            ! Settings::canList()           => __('eBay: listing needs new rights – press «Connect again» in the eBay settings.', 'taxebay'),
            default                         => '',
        };
    }

    /**
     * @param array<string, mixed> $args
     * @return array{offer_id: string, category: string}
     */
    private static function prepare(array $args): array
    {
        self::mayList();
        $text      = (string) ($args['text'] ?? '');
        $offending = ListingText::offending($text . "\n" . (string) ($args['title'] ?? ''));

        if ($offending !== []) {
            /* translators: %s: the addresses found in the text */
            throw new EbayApiException(sprintf(__('eBay allows no addresses in an offer (D-1690): %s', 'taxebay'), implode(', ', $offending)));
        }

        $listing = new Listing(
            (int) ($args['record'] ?? 0),
            trim((string) ($args['title'] ?? '')),
            ListingText::html($text),
            (int) ($args['quantity'] ?? 0),
            (float) ($args['price'] ?? 0),
            isset($args['postage']) && $args['postage'] !== null && $args['postage'] !== '' ? (float) $args['postage'] : null,
            array_values(array_filter(array_map('strval', (array) ($args['images'] ?? [])), static fn (string $url): bool => str_starts_with($url, 'https://'))),
        );
        $shipping = self::shipping($args['shipping'] ?? []);

        if ($listing->record <= 0 || $listing->title === '' || $listing->price <= 0) {
            throw new EbayApiException(__('eBay: an offer needs a record, a title and a price.', 'taxebay'));
        }

        $token    = Plugin::listingToken();
        $client   = self::client();
        $settings = Settings::listing();
        $maker    = new ShippingPolicyMaker((Settings::appKeys() ?? throw new EbayApiException(__('The app keys are missing.', 'taxebay')))->environment, ApiTransport::budgeted());
        $category = trim((string) ($args['category'] ?? ''));
        $category = $category !== '' ? $category : $client->suggestCategory($token, $listing->title);

        // Stefan 22.12.: everything eBay still lacks is read first and named at once; nothing is written at eBay before.
        // A private account reads no business policies before its opt-in: then it has none, and the opt-in follows the gaps.
        $kinds    = $shipping !== [] ? ['payment', 'return'] : ['fulfillment', 'payment', 'return'];
        $location = $client->existingLocation($token);
        $policies = $maker->isOptedIn($token)
            ? $client->findPolicies($token, ['fulfillment' => $settings['fulfillment'], 'payment' => $settings['payment'], 'return' => $settings['return']], $kinds)
            : array_fill_keys($kinds, null);
        $gaps     = ListingGaps::of($location !== null, $settings['postal_code'], $shipping !== [] || ($policies['fulfillment'] ?? null) !== null, $category !== '');

        if ($gaps !== []) {
            throw new EbayApiException(self::gapsText($gaps));
        }

        $maker->optIn($token);
        $location ??= $client->createLocation($token, $settings['postal_code'], $settings['city']);
        // A private account has none of its own: the module makes «payment through eBay» and «private sale, no returns».
        $policies['payment'] ??= $maker->standing($token, 'payment');
        $policies['return']  ??= $maker->standing($token, 'return');

        if ($shipping !== []) {
            // Stefan 07.12.: the methods chosen at the offer, as one policy of just these; their prices stand in it, no override.
            $made     = $maker->apply($token, ShippingPolicyMaker::nameFor(array_column($shipping, 'name')), $shipping);
            $policies = ['fulfillment' => $made['id'], 'domestic' => 0] + $policies;
            $listing  = $listing->withoutPostage();
        }

        /** @var array{fulfillment: string, payment: string, return: string, domestic?: int} $policies */
        return ['offer_id' => $client->prepare($token, $listing, $location, $category, $policies), 'category' => $category];
    }

    /**
     * @param array<string, mixed> $args
     * @return array{offer_id: string, listing_id: string}
     */
    private static function migrate(array $args): array
    {
        self::mayList();
        $record  = (int) ($args['record'] ?? 0);
        $listing = trim((string) ($args['listing_id'] ?? ''));

        if ($record <= 0 || $listing === '') {
            throw new EbayApiException(__('eBay: taking over needs the offer and the eBay item number.', 'taxebay'));
        }

        $token = Plugin::listingToken();
        $keys  = Settings::appKeys() ?? throw new EbayApiException(__('The app keys are missing.', 'taxebay'));
        // eBay migrates only listings on business policies; a private account gets them with the opt-in.
        (new ShippingPolicyMaker($keys->environment, ApiTransport::budgeted()))->optIn($token);
        (new \TaxEbay\Core\Listing\SkuReviser($keys->environment, ApiTransport::budgeted()))->setSku($token, $listing, 'taxmod-' . $record);
        $taken = self::client()->migrate($token, $listing);

        return ['offer_id' => $taken['offer_id'], 'listing_id' => $listing];
    }

    /** @param list<string> $gaps of {@see ListingGaps} */
    private static function gapsText(array $gaps): string
    {
        $texts = [
            ListingGaps::POSTAL_CODE => __('enter postal code and city of the item location under Einstellungen › eBay › «Listing offers»', 'taxebay'),
            ListingGaps::SHIPPING    => __('choose at least one shipping method at the offer (field «Versandarten»)', 'taxebay'),
            ListingGaps::CATEGORY    => __('eBay suggested no category for this title: enter the category number at the offer', 'taxebay'),
        ];

        /* translators: %s: what is still missing, separated by semicolons */
        return sprintf(__('eBay: before listing, please %s.', 'taxebay'), implode('; ', array_map(static fn (string $gap): string => $texts[$gap] ?? $gap, $gaps)));
    }

    /**
     * @param array<string, mixed> $args
     * @return array{listing_id: string}
     */
    private static function publish(array $args): array
    {
        self::mayList();
        $today = current_time('Y-m-d');

        if (Settings::listedToday($today) >= Settings::listing()['limit']) {
            /* translators: %d: the day's limit */
            throw new EbayApiException(sprintf(__('Today\'s limit of %d new listings is reached (D-978); change it in the eBay settings.', 'taxebay'), Settings::listing()['limit']));
        }

        $listing = self::client()->publish(Plugin::listingToken(), self::offerId($args));
        Settings::countListed($today);

        return ['listing_id' => $listing];
    }

    /**
     * @return list<array{name: string, code: string, carrier: string, cost: float}> the methods handed in that name a service
     */
    private static function shipping(mixed $methods): array
    {
        $out = [];

        foreach (is_array($methods) ? $methods : [] as $method) {
            $code = is_array($method) ? trim((string) ($method['service'] ?? '')) : '';

            if ($code !== '') {
                $out[] = ['name' => trim((string) ($method['name'] ?? $code)), 'code' => $code, 'carrier' => trim((string) ($method['carrier'] ?? '')), 'cost' => (float) ($method['cost'] ?? 0)];
            }
        }

        return $out;
    }

    private static function mayList(): void
    {
        if (! current_user_can(self::RIGHT)) {
            throw new EbayApiException(__('Only administrators may list offers at eBay (D-978).', 'taxebay'));
        }

        $why = self::notReady();

        if ($why !== '') {
            throw new EbayApiException($why);
        }
    }

    private static function offerId(mixed $args): string
    {
        $id = is_array($args) ? trim((string) ($args['offer_id'] ?? '')) : '';

        return $id !== '' ? $id : throw new EbayApiException(__('eBay: the offer has no offer id yet – prepare it first.', 'taxebay'));
    }

    private static function client(): InventoryClient
    {
        return new InventoryClient((Settings::appKeys() ?? throw new EbayApiException(__('The app keys are missing.', 'taxebay')))->environment, ApiTransport::budgeted());
    }

    private static function safely(\Closure $work): mixed
    {
        try {
            return $work();
        } catch (\TaxEbay\Core\Listing\OptInPending $e) {
            error_log('Taxmod eBay listing: ' . $e->getMessage());

            return new \WP_Error('taxebay_listing', __('eBay: the account was just switched to business policies; eBay needs a while for that. Please try again later.', 'taxebay'));
        } catch (EbayApiException $e) {
            return new \WP_Error('taxebay_listing', $e->getMessage());
        } catch (\Throwable $e) {
            error_log('Taxmod eBay listing: ' . $e->getMessage());

            return new \WP_Error('taxebay_listing', __('eBay: listing failed, see the error log.', 'taxebay'));
        }
    }
}
