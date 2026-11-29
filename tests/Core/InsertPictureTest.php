<?php declare(strict_types=1);

namespace TaxEbay\Tests\Core;

use PHPUnit\Framework\TestCase;

/** D-1595 (Stefan 29.11.: «für das Einlegeetikett … immer noch der Druckdialog»): the insert goes as a picture to the print service. */
final class InsertPictureTest extends TestCase
{
    public function testTheInsertTakesThePrintServicesDialog(): void
    {
        $root = dirname(__DIR__, 2);
        $script = (string) file_get_contents($root . '/assets/insert-picture.js');
        $plugin = (string) file_get_contents($root . '/src/WordPress/Plugin.php');
        $screen = (string) file_get_contents($root . '/src/WordPress/ShippingScreen.php');

        self::assertStringContainsString('taxmodLabel62.runPicture(canvas', $script);
        self::assertStringContainsString("'&as=picture'", $script);
        self::assertStringContainsString("wp_enqueue_script('taxebay-insert-picture', plugins_url('assets/insert-picture.js', \$main), [self::LABEL62]", $plugin);
        self::assertStringContainsString("=== 'picture'", $plugin);
        self::assertStringContainsString('public function insertParts(', $screen);
        self::assertSame(2, substr_count($screen, 'data-taxebay-insert'));
        self::assertStringContainsString('{ title: canvas.jobName,', $script);
        self::assertStringContainsString("'title'        => sprintf(__('Insert %s', 'taxebay')", $screen);
    }

    public function testThePageStaysTheFallback(): void
    {
        $script = (string) file_get_contents(dirname(__DIR__, 2) . '/assets/insert-picture.js');

        self::assertStringContainsString("typeof taxmodLabel62.runPicture !== 'function'", $script);
        self::assertStringContainsString("window.open(page, '_blank')", $script);
    }
}
