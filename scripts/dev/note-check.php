<?php declare(strict_types=1);

/**
 * Stefan 2026-12-21 «notiz hinzufügen» against a local WordPress: every parcel row offers a note in the shared dialog,
 * a saved note stands under the order with its day, it can be changed, and an emptied one is gone again — stored in the
 * real option, read back as the page reads it.
 *
 *     php scripts/dev/note-check.php [path/to/wordpress]
 *
 * Renders only; eBay is never called. Needs the Taxonomy Modeller active (WP_ROOT overrides the path).
 */

$wordpress = $argv[1] ?? (getenv('WP_ROOT') ?: '/home/user/wordpress');

define('WP_USE_THEMES', false);

require rtrim($wordpress, '/') . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/template.php';
require __DIR__ . '/../../vendor/autoload.php';

use TaxEbay\Core\Shipping\OpenShipment;
use TaxEbay\Core\Shipping\Stages;
use TaxEbay\WordPress\Settings;
use TaxEbay\WordPress\ShippingScreen;

wp_set_current_user(1);

$red = 0;
$check = static function (bool $ok, string $what) use (&$red): void {
    echo ($ok ? '  ok   ' : '  FAIL ') . $what . "\n";
    $red += $ok ? 0 : 1;
};

$before = get_option(Settings::NOTES, null);
delete_option(Settings::NOTES);

$order = '00-00000-00000';
$sale = new OpenShipment($order, 'buyer_test', '2026-11-21', true, [['line_item_id' => '1', 'title' => 'Arduino FDC', 'quantity' => 1, 'sku' => '']], ['Erika Muster', 'Musterweg 1', '12345 Musterstadt', 'DE'], 'DE_DeutschePostWarensendung', '7.90', 'EUR', true, 'DE', 'A000TEST000000000001');
$now = time();
$stages = [$order => ['stage' => Stages::SHIPPED, 'at' => $now - 22 * 86400]];
$page = static fn (): string => (new ShippingScreen())->page([$sale], [], 'stefam76', $stages, Stages::SHIPPED, $now, notes: Settings::notes());

$html = $page();
$check(str_contains($html, 'name="action" value="taxebay_note"') && str_contains($html, 'taxmod-dialog-open') && str_contains($html, 'name="note"'), 'the row offers «Add note» in the shared dialog');
$check(str_contains($html, '<textarea') && ! str_contains($html, esc_html__('Note:', 'taxebay')), 'an empty text box, no note shown yet');

foreach ([Stages::OPEN, Stages::PACKED, Stages::RECEIVED] as $tab) {
    $other = (new ShippingScreen())->page([$sale], [], 'stefam76', [$order => ['stage' => $tab, 'at' => $now]], $tab, $now);
    $check(str_contains($other, 'value="taxebay_note"'), 'the note is offered in «' . ShippingScreen::stageName($tab) . '» too');
}

Settings::saveNote([$order], 'asked the buyer <b>on</b> 21.12.', 'admin', $now);
$noted = $page();
$check(str_contains($noted, 'asked the buyer &lt;b&gt;on&lt;/b&gt; 21.12.'), 'the saved note stands in the row, escaped');
// The site runs in German (de_DE): texts are compared as the page translates them.
$check(str_contains($noted, esc_html__('Change note', 'taxebay')) && preg_match('~<textarea[^>]*>\s*asked the buyer &lt;b&gt;on&lt;/b&gt; 21\.12\.\s*</textarea>~', $noted) === 1, 'the dialog now changes it and holds the text');
$check(substr_count($noted, esc_html(sprintf(__('shipped %d days ago — ask after it?', 'taxebay'), 22))) === 1, 'the «ask after it?» hint stays next to the note');

Settings::saveNote([$order], 'asked again', 'admin', $now);
$check(str_contains($page(), 'asked again') && ! str_contains($page(), 'asked the buyer'), 'a changed note replaces the old one');

Settings::saveNote([$order], '   ', 'admin', $now);
$check(Settings::notes() === [] && ! str_contains($page(), esc_html__('Note:', 'taxebay')), 'an emptied note is taken off again');

// Stefan 21.12. «Das Menü ist nicht da»: tabs and search stay inside the Logistik frame when the stock module draws it.
$framed = defined('TAXMOD_STOCK_VERSION');
// esc_url() writes «&» as &#038;, esc_attr() as &amp;.
$check(! $framed || (preg_match('~page=taxmod-lager-modul(&amp;|&#038;|&)module=taxebay-shipping(&amp;|&#038;|&)tab=~', $html) === 1 && ! str_contains($html, 'page=taxebay-shipping')), 'tab links stay in the Logistik frame' . ($framed ? '' : ' (no stock module here)'));
$check(! $framed || str_contains($html, 'name="module" value="taxebay-shipping"'), 'the search keeps the frame');

$before === null ? delete_option(Settings::NOTES) : update_option(Settings::NOTES, $before, false);

echo $red === 0 ? "note-check: all green\n" : "note-check: {$red} FAIL\n";
exit($red === 0 ? 0 : 1);
