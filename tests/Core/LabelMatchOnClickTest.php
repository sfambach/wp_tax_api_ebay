<?php declare(strict_types=1);

namespace TaxEbay\Tests\Core;

use PHPUnit\Framework\TestCase;

/** His report 2026-11-29: the print button asked for the link although DHL's label was there — the click now matches it first. */
final class LabelMatchOnClickTest extends TestCase
{
    public function testTheClickAsksForTheLabelBeforeItGivesUp(): void
    {
        $script = (string) file_get_contents(dirname(__DIR__, 2) . '/assets/label-link.js');

        self::assertLessThan(strpos($script, 'taxebayLabel.noLink'), strpos($script, 'taxebayLabel.match'));
        self::assertStringContainsString("getAttribute('data-taxebay-orders')", $script);
    }

    public function testTheMatchIsAShippingActWithItsHandler(): void
    {
        $root = dirname(__DIR__, 2);
        $plugin = (string) file_get_contents($root . '/src/WordPress/Plugin.php');
        $screen = (string) file_get_contents($root . '/src/WordPress/ShippingScreen.php');

        self::assertStringContainsString("public const LABEL_MATCH = 'taxebay_label_match';", $screen);
        // D-1661: the button is the shared one; its orders go in as an attribute of ListPage::iconButton.
        self::assertStringContainsString("'data-taxebay-orders' => \$orders", $screen);
        self::assertMatchesRegularExpression('/SHIPPING_ACTS = \[[^\]]*ShippingScreen::LABEL_MATCH/', $plugin);
        self::assertStringContainsString("add_action('admin_post_' . ShippingScreen::LABEL_MATCH, \$plugin->safely(\$plugin->handleLabelMatch(...)))", $plugin);
        self::assertStringContainsString("'match'   => add_query_arg(['action' => ShippingScreen::LABEL_MATCH", $plugin);
    }

    public function testThePostStampFillsTheTapeToItsCutEdges(): void
    {
        $script = (string) file_get_contents(dirname(__DIR__, 2) . '/assets/label-link.js');

        // Stefan 30.11. «bis auf die Schnittkanten», «Proportion beibehalten»: the stamp's corner crosses do not shrink the label.
        self::assertStringContainsString("button.getAttribute('data-taxebay-link'), { cutMarks: true })", $script);
    }
}
