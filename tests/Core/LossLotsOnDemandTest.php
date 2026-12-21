<?php declare(strict_types=1);

namespace TaxEbay\Tests\Core;

use PHPUnit\Framework\TestCase;

/** Live checks 50/52: «Shipped» and «Received» took 70/78 MB — the stock module read its whole book for the lots of «Send again». */
final class LossLotsOnDemandTest extends TestCase
{
    public function testThePageNeverAsksTheStockModuleForLots(): void
    {
        $root = dirname(__DIR__, 2);
        $plugin = (string) file_get_contents($root . '/src/WordPress/Plugin.php');
        $screen = (string) file_get_contents($root . '/src/WordPress/ShippingScreen.php');

        self::assertSame(1, substr_count($plugin, 'apply_filters(self::LOSS_LOTS'));
        self::assertMatchesRegularExpression('/function handleLossLots\(\): void\s*\{\s*\$this->guard\(ShippingScreen::LOSS_LOTS\);\s*\$lots = has_filter\(self::LOSS_LOTS\) \? \(array\) apply_filters\(self::LOSS_LOTS/', $plugin);
        self::assertMatchesRegularExpression('/bool \$stockLots = false[,)]/', $screen);
        self::assertStringContainsString("'data-taxebay-lots' => '1'", $screen);
    }

    public function testTheDialogFetchesTheLotsAsAShippingAct(): void
    {
        $root = dirname(__DIR__, 2);
        $plugin = (string) file_get_contents($root . '/src/WordPress/Plugin.php');
        $script = (string) file_get_contents($root . '/assets/loss-lots.js');

        self::assertMatchesRegularExpression('/SHIPPING_ACTS = \[[^\]]*ShippingScreen::LOSS_LOTS/', $plugin);
        self::assertStringContainsString("add_action('admin_post_' . ShippingScreen::LOSS_LOTS, \$plugin->safely(\$plugin->handleLossLots(...)))", $plugin);
        self::assertStringContainsString('fetch(taxebayLots.url', $script);
        self::assertStringContainsString("select[data-taxebay-lots]", $script);
        // Check 54: with one option the modeller draws the select disabled with a hidden twin (D-1504); filled, both must go.
        self::assertStringContainsString('select.disabled = false;', $script);
        self::assertStringContainsString('hidden.remove();', $script);
    }
}
