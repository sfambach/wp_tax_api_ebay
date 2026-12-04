<?php declare(strict_types=1);

namespace TaxEbay\WordPress;

use TaxEbay\Core\Shipping\BuyerLanguage;

/**
 * The words on the parcel insert, in the buyer's language: software strings of the text domain (AR-2), read while the
 * buyer's locale is switched in, so the admin's own language does not decide.
 */
final class InsertWords
{
    /** @return array{thanks: string, docs: string, guide: string, project: string, private: string, enjoy: string, order: string, seller: string} */
    public static function for(string $countryCode): array
    {
        $switched = switch_to_locale(BuyerLanguage::of($countryCode));

        $words = [
            'thanks'  => __('Thank you for your purchase!', 'taxebay'),
            'docs'    => __('Instructions, sources and more projects:', 'taxebay'),
            /* translators: %s: title of the sold item */
            'guide'   => __('Instructions for %s:', 'taxebay'),
            'project' => __('Project (schematics, firmware, instructions):', 'taxebay'),
            'private' => __('Private sale. If anything is wrong, write to me on eBay — we will find a solution.', 'taxebay'),
            'enjoy'   => __('Have fun with it!', 'taxebay'),
            'order'   => __('Order', 'taxebay'),
            'seller'  => __('Seller', 'taxebay'),
        ];

        if ($switched) {
            restore_previous_locale();
        }

        return $words;
    }
}
