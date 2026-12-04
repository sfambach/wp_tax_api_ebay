<?php declare(strict_types=1);

namespace TaxEbay\Core\Shipping;

/**
 * The QR codes of a parcel insert (Idealbild P2, D-1690): one per item's instructions as the sales module found them; the
 * address he types replaces them. An item without instructions gets none — the insert then points to the site.
 */
final class InsertGuides
{
    /**
     * @param array<string, list<array{item: string, addresses: list<string>}>> $found order id → items with instructions
     * @param string $typed the address in the field, empty when he typed none
     * @return list<array{item: string, address: string}> one entry per address; `item` empty for a typed one
     */
    public static function of(array $found, string $typed): array
    {
        $out = [];

        foreach ($found as $items) {
            foreach ($items as $entry) {
                foreach ($entry['addresses'] as $address) {
                    $out[$address] ??= ['item' => $entry['item'], 'address' => $address];
                }
            }
        }

        // The field shows the found address; only a different one replaces what was found.
        if ($typed !== '' && ! isset($out[$typed])) {
            return [['item' => '', 'address' => $typed]];
        }

        return array_values($out);
    }

    /**
     * What the field shows before he types: the one found address, or nothing where there are none or several.
     *
     * @param array<string, list<array{item: string, addresses: list<string>}>> $found
     */
    public static function preset(array $found): string
    {
        $all = self::of($found, '');

        return count($all) === 1 ? $all[0]['address'] : '';
    }
}
