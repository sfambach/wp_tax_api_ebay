<?php declare(strict_types=1);

/**
 * 2.0 G4 (Stefan 27.12.): the service the buyer took, kept by order from every read of the open sales, so the sales module can
 * preset a sale's shipping method without asking eBay — kept only when new or changed, the newest 500, never autoloaded.
 *
 *     php scripts/dev/order-service-check.php [path/to/wordpress]
 *
 * Writes only its own option and puts the one found back at the end. On main the checks are red.
 */

$wordpress = $argv[1] ?? (getenv('WP_ROOT') ?: '/home/user/wordpress');

define('WP_USE_THEMES', false);

require rtrim($wordpress, '/') . '/wp-load.php';

// Only this module's classes from here: the modeller's are the site's.
spl_autoload_register(static function (string $class): void {
    if (str_starts_with($class, 'TaxEbay\\')) {
        require_once __DIR__ . '/../../src/' . str_replace('\\', '/', substr($class, strlen('TaxEbay\\'))) . '.php';
    }
});

use TaxEbay\Core\Shipping\OpenShipment;
use TaxEbay\WordPress\Plugin;

$bad   = 0;
$check = static function (string $what, bool $ok, string $seen = '') use (&$bad): void {
    echo ($ok ? '  OK   ' : '  FAIL ') . $what . ($ok || $seen === '' ? '' : ' — ' . $seen) . "\n";
    $bad += $ok ? 0 : 1;
};

if (! method_exists(Plugin::class, 'keepServices')) {
    echo "  FAIL the module keeps no service by order\n";
    exit(1);
}

$option = 'taxebay_order_services';
$before = get_option($option, null);
delete_option($option);
$sale = static fn (string $order, string $service): OpenShipment => new OpenShipment($order, 'buyer', '2026-12-27', true, [], [], $service, '9.90', 'EUR');

Plugin::keepServices([$sale('11-1', 'DE_DEPOST_BRIEF_GROSS'), $sale('11-2', ''), $sale('', 'DHL_DE_PAKET_BIS_2')]);
$check('an open sale\'s service is kept by its order', Plugin::orderService('11-1') === 'DE_DEPOST_BRIEF_GROSS');
$check('an order without service, or a service without order, is not', Plugin::orderService('11-2') === '' && count((array) get_option($option)) === 1);
$check('the sales module asks it through «taxmod_ebay_order_service»', ! has_filter(Plugin::ORDER_SERVICE) || apply_filters(Plugin::ORDER_SERVICE, '', '11-1') === 'DE_DEPOST_BRIEF_GROSS');
$check('an order never read answers nothing', Plugin::orderService('99-9') === '');

global $wpdb;
$check('the map is never autoloaded', in_array($wpdb->get_var($wpdb->prepare("SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", $option)), ['no', 'off'], true));

$writes = 0;
$count  = static function () use (&$writes): void { $writes++; };
add_action('update_option_' . $option, $count);
Plugin::keepServices([$sale('11-1', 'DE_DEPOST_BRIEF_GROSS')]);
$check('the same read again writes nothing', $writes === 0);
Plugin::keepServices([$sale('11-1', 'DHL_DE_PAKET_BIS_2')]);
$check('a changed service is written', $writes === 1 && Plugin::orderService('11-1') === 'DHL_DE_PAKET_BIS_2');

Plugin::keepServices(array_map(static fn (int $i): OpenShipment => $sale('22-' . $i, 'DE_DHLPackchen'), range(1, 520)));
$kept = (array) get_option($option);
$check('only the newest 500 stay', count($kept) === 500 && ! isset($kept['11-1']) && isset($kept['22-520']));

delete_option($option);
if ($before !== null) {
    add_option($option, $before, '', false);
}

echo $bad === 0 ? "\nall green\n" : "\n$bad red\n";
exit($bad === 0 ? 0 : 1);
