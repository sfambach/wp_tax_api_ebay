<?php declare(strict_types=1);

namespace TaxEbay\Tests\Core;

use PHPUnit\Framework\TestCase;

/** Live check 50: «Shipped» took 70 MB at no rows — the stock module read its whole book for lots no row offered. */
final class LossLotsOnDemandTest extends TestCase
{
    public function testThePageAsksTheStockModuleOnlyWhenARowDrawsTheResendDialog(): void
    {
        $root = dirname(__DIR__, 2);
        $plugin = (string) file_get_contents($root . '/src/WordPress/Plugin.php');
        $screen = (string) file_get_contents($root . '/src/WordPress/ShippingScreen.php');

        self::assertStringContainsString('static fn (): array => (array) apply_filters(self::LOSS_LOTS, [])', $plugin);
        self::assertStringNotContainsString('? (array) apply_filters(self::LOSS_LOTS', $plugin);
        self::assertStringContainsString('?\Closure $lossLots = null): string', $screen);
        self::assertStringContainsString('$this->lossLotsRead ??= ($this->lossLots)();', $screen);
    }
}
