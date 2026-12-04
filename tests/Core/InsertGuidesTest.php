<?php declare(strict_types=1);

namespace TaxEbay\Tests\Core;

use PHPUnit\Framework\TestCase;
use TaxEbay\Core\Shipping\InsertGuides;

/** D-1690 (Idealbild P2): a QR code per item's instructions on the insert, no link in the listing; the field only a preset. */
final class InsertGuidesTest extends TestCase
{
    private const FOUND = [
        '12-1' => [['item' => 'ISA card', 'addresses' => ['https://www.fambach.net/?p=1']]],
        '12-2' => [['item' => 'Cable', 'addresses' => ['https://www.fambach.net/?p=2']], ['item' => 'ISA card', 'addresses' => ['https://www.fambach.net/?p=1']]],
    ];

    public function testOneCodePerInstructionsAddress(): void
    {
        self::assertSame([
            ['item' => 'ISA card', 'address' => 'https://www.fambach.net/?p=1'],
            ['item' => 'Cable', 'address' => 'https://www.fambach.net/?p=2'],
        ], InsertGuides::of(self::FOUND, ''));
    }

    public function testATypedAddressReplacesWhatWasFound(): void
    {
        self::assertSame([['item' => '', 'address' => 'https://github.com/sfambach/x']], InsertGuides::of(self::FOUND, 'https://github.com/sfambach/x'));
    }

    public function testThePresetLeavesTheFoundOnes(): void
    {
        $one = ['12-1' => self::FOUND['12-1']];

        self::assertSame('https://www.fambach.net/?p=1', InsertGuides::preset($one));
        self::assertSame([['item' => 'ISA card', 'address' => 'https://www.fambach.net/?p=1']], InsertGuides::of($one, InsertGuides::preset($one)));
        self::assertSame('', InsertGuides::preset(self::FOUND));
        self::assertSame([], InsertGuides::of([], ''));
    }

    public function testTheInsertDrawsEveryCode(): void
    {
        $root = dirname(__DIR__, 2);
        $script = (string) file_get_contents($root . '/assets/insert-picture.js');
        $screen = (string) file_get_contents($root . '/src/WordPress/ShippingScreen.php');

        self::assertStringContainsString('parts.codes.forEach(', $script);
        self::assertStringContainsString("parts.codes.map(function (entry) { return image(entry.code); })", $script);
        self::assertStringContainsString("'codes'        => array_map(", $screen);
        self::assertStringContainsString("apply_filters(self::INSTRUCTIONS, [], \$orderIds)", $screen);
        self::assertStringNotContainsString('site_code', $script . $screen);
    }
}
