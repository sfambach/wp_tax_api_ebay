<?php declare(strict_types=1);

namespace TaxEbay\Tests\Core;

use PHPUnit\Framework\TestCase;

/**
 * Matrix no. 4 (stage 1.1): the row's «Print label 62 mm», «Print insert» and «Refresh tracking and eBay» for the ticked rows,
 * the same way as the row. Loads no WordPress: it reads the sources.
 */
final class BulkShippingActsTest extends TestCase
{
    private static function read(string $file): string
    {
        return (string) file_get_contents(dirname(__DIR__, 2) . '/' . $file);
    }

    public function testTheBarOffersTheThreeActsGreyedWithTheirReason(): void
    {
        $screen = self::read('src/WordPress/ShippingScreen.php');

        self::assertStringContainsString('$bulk = self::bulkActs($tab);', $screen);

        foreach (['BULK_LABEL', 'BULK_INSERT', 'BULK_REFRESH'] as $act) {
            self::assertMatchesRegularExpression('/self::' . $act . '\s*=> \[__\(/', $screen, $act . ' is not in the bar');
        }

        // The same conditions as the row's buttons: early tabs and the Etiketten module for the prints, packed/shipped for the carrier.
        self::assertStringContainsString("\$printing = wp_script_is(Plugin::LABEL62, 'registered');", $screen);
        self::assertStringContainsString("\$acts[\$act]['disabled'] = \$reason;", $screen);
        // Printing only sees; the refresh moves parcels on.
        self::assertMatchesRegularExpression('/BULK_LABEL\s*=> \[[^\]]*Rights::VIEW/', $screen);
        self::assertMatchesRegularExpression('/BULK_REFRESH => \[[^\]]*Rights::BULK/', $screen);
    }

    public function testEveryActHasAHandlerAndTheRefreshTakesTheRowsWay(): void
    {
        $plugin = self::read('src/WordPress/Plugin.php');

        self::assertStringContainsString("add_action('admin_post_' . ShippingScreen::BULK_REFRESH, \$plugin->safely(\$plugin->handleBulkRefresh(...)))", $plugin);
        self::assertStringContainsString("add_action('admin_post_' . ShippingScreen::BULK_LABEL, \$plugin->safely(\$plugin->handleBulkPrint(...)))", $plugin);
        self::assertStringContainsString("add_action('admin_post_' . ShippingScreen::BULK_INSERT, \$plugin->safely(\$plugin->handleBulkPrint(...)))", $plugin);
        self::assertMatchesRegularExpression('/SHIPPING_ACTS = \[[^\]]*ShippingScreen::BULK_REFRESH/', $plugin);

        // One queue for the tracking number's link and the bar.
        self::assertSame(2, substr_count($plugin, '$this->queueRefresh('));
        self::assertSame(1, substr_count($plugin, 'update_option(self::REFRESH_QUEUE'));

        // No parcel is left out quietly.
        foreach (['no longer open', 'no tracking number yet', 'at most %2$d parcels at once'] as $said) {
            self::assertStringContainsString($said, $plugin);
        }

        self::assertMatchesRegularExpression('/function handleBulkPrint\(\): void\s*\{\s*\$this->guard\(ShippingScreen::STAGE\);\s*\$this->notice\(false,/', $plugin);
    }

    public function testThePrintsRunTheRowsFunctionRowByRow(): void
    {
        $plugin = self::read('src/WordPress/Plugin.php');
        $bulk = self::read('assets/bulk-print.js');
        $label = self::read('assets/label-link.js');
        $insert = self::read('assets/insert-picture.js');

        self::assertStringContainsString("wp_enqueue_script('taxebay-bulk-print', plugins_url('assets/bulk-print.js', \$main), ['taxebay-label-link', 'taxebay-insert-picture']", $plugin);
        self::assertStringContainsString('window.taxebayPrintLabel = printLabel;', $label);
        self::assertStringContainsString('var result = await printLabel(button);', $label);
        self::assertStringContainsString('window.taxebayPrintInsert = function (page)', $insert);
        self::assertStringContainsString('printInsert(page, function () { return window.open(page, \'_blank\') !== null; })', $insert);
        self::assertStringContainsString('await window.taxebayPrintLabel(button)', $bulk);
        self::assertStringContainsString('await window.taxebayPrintInsert(link.href)', $bulk);
        // A confirm still asking leaves the submit alone; every row says what came of it.
        self::assertStringContainsString('event.defaultPrevented', $bulk);
        self::assertGreaterThanOrEqual(6, substr_count($bulk, 'say('));
    }

    public function testTheNewWordsAreGerman(): void
    {
        $german = (include dirname(__DIR__, 2) . '/languages/taxebay-de_DE.l10n.php')['messages'];

        self::assertSame('Etiketten 62 mm drucken …', $german['Print labels 62 mm …']);
        self::assertSame('Beilagen drucken …', $german['Print inserts …']);
        self::assertSame('Sendungsstatus und eBay aktualisieren', $german['Refresh tracking and eBay']);
        self::assertSame('%1$d von %2$d gedruckt.', $german['%1$d of %2$d printed.']);
        self::assertArrayHasKey('%s not refreshed: no tracking number yet.', $german);
    }
}
