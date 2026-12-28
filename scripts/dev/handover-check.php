<?php declare(strict_types=1);

/**
 * Stefan 28.12.2026 («eBay-Versand raus»): the sales module's shipping steps carry the eBay tools, and «Übergeben» tells eBay
 * the parcel is on its way. Without eBay's keys no call leaves: the sales come from the kept open list.
 *
 *     php scripts/dev/handover-check.php [path/to/wordpress]
 *
 * Writes only this module's stages, notices and kept list and puts them back at the end. On main the checks are red.
 */

$wordpress = $argv[1] ?? (getenv('WP_ROOT') ?: '/home/user/wordpress');

define('WP_USE_THEMES', false);

require rtrim($wordpress, '/') . '/wp-load.php';

spl_autoload_register(static function (string $class): void {
    if (str_starts_with($class, 'TaxEbay\\')) {
        require_once __DIR__ . '/../../src/' . str_replace('\\', '/', substr($class, strlen('TaxEbay\\'))) . '.php';
    }
});

use TaxEbay\Core\Shipping\OpenShipment;
use TaxEbay\WordPress\Plugin;
use TaxEbay\WordPress\Settings;

$bad   = 0;
$check = static function (string $what, bool $ok, string $seen = '') use (&$bad): void {
    echo ($ok ? '  OK   ' : '  FAIL ') . $what . ($ok || $seen === '' ? '' : ' — ' . $seen) . "\n";
    $bad += $ok ? 0 : 1;
};

if (! defined(Plugin::class . '::HANDED_OVER')) {
    echo "  FAIL the module does not hear «Übergeben»\n";
    exit(1);
}

if (! Plugin::salesHasSteps()) {
    $pages = (array) apply_filters('taxmod_logistics_pages', []);
    $check('without the sales module\'s steps (< ' . Plugin::MIN_SALES_STEPS . ') the eBay shipping page stays in the menu',
        array_filter($pages, static fn (mixed $page): bool => is_array($page) && ($page['slug'] ?? '') === 'taxebay-shipping') === [] && ! has_action(Plugin::HANDED_OVER));
    echo $bad === 0 ? "handover-check: all OK (sales module without steps)\n" : "handover-check: {$bad} FAIL\n";
    exit($bad === 0 ? 0 : 1);
}

$admins = get_users(['role' => 'administrator', 'number' => 1, 'fields' => 'ID']);
wp_set_current_user((int) ($admins[0] ?? 1));
// The right for this run only, never written to the user.
add_filter('user_has_cap', static fn (array $caps): array => ['taxmod_ship' => true] + $caps);

$stagesBefore = get_option(Settings::STAGES, null);
$listBefore   = get_transient('taxebay_open_list');
$noticeKey    = 'taxebay_notices_' . get_current_user_id();
delete_transient($noticeKey);

$item = [['title' => 'Voltage Blaster', 'quantity' => 1, 'lineItemId' => '1']];
$sale = static fn (string $order, bool $labelled): OpenShipment => new OpenShipment($order, 'buyer', '2026-12-28', true, $item, ['Max Muster', 'Weg 1', '12345 Ort', 'DE'], 'DE_DEPOST_BRIEF_GROSS', '9.90', 'EUR', $labelled);
set_transient('taxebay_open_list', ['for' => md5(implode(',', array_keys(Settings::resends()))), 'sales' => [$sale('77-1', true), $sale('77-2', false)]], 90);

$pack = apply_filters(Plugin::STEP_ACTIONS, '', ['sale' => 1, 'number' => '77-2', 'platform' => 'eBay', 'stage' => 'stage_pack']);
$check('«Packen» carries the eBay sale\'s «Print insert» and note', str_contains($pack, 'data-taxebay-insert') && str_contains($pack, '-note'), $pack);
$details = apply_filters(Plugin::STEP_DETAILS, '', ['sale' => 1, 'number' => '77-2', 'platform' => 'ebay', 'stage' => 'stage_pack']);
$check('its details show the address, the insert with address and «Mark shipped»', str_contains($details, 'Weg 1') && str_contains($details, 'name="github"') && str_contains($details, 'taxebay_ship'));
$transit = apply_filters(Plugin::STEP_DETAILS, '', ['sale' => 1, 'number' => '77-2', 'platform' => 'ebay', 'stage' => 'stage_transit']);
$check('«Unterwegs» keeps «Mark shipped» while eBay has no number', str_contains($transit, 'taxebay_ship') && ! str_contains($transit, 'name="github"'));
$check('another platform\'s sale gets nothing', apply_filters(Plugin::STEP_ACTIONS, '', ['sale' => 2, 'number' => '77-2', 'platform' => 'Kleinanzeigen', 'stage' => 'stage_pack']) === '');
$check('a sale eBay does not list gets nothing', apply_filters(Plugin::STEP_DETAILS, '', ['sale' => 3, 'number' => '99-9', 'platform' => 'ebay', 'stage' => 'stage_pack']) === '');

do_action(Plugin::HANDED_OVER, [1, 2, 3], [
    ['sale' => 1, 'number' => '77-1', 'platform' => 'eBay'],
    ['sale' => 2, 'number' => '77-2', 'platform' => 'ebay'],
    ['sale' => 3, 'number' => 'K-1', 'platform' => 'Kleinanzeigen'],
]);
$stages = Settings::stages();
$check('the sale with an eBay label is «shipped» without a call', ($stages['77-1']['stage'] ?? '') === 'shipped', wp_json_encode($stages['77-1'] ?? null));
$check('the sale without a bought number is not', ($stages['77-2']['stage'] ?? '') !== 'shipped');
$notices = apply_filters(Plugin::STEP_NOTICES, '', 'stage_transit');
$check('its message stands above the step', str_contains($notices, '77-2') && str_contains($notices, 'notice-error'), $notices);
$check('the message is shown once', apply_filters(Plugin::STEP_NOTICES, '', 'stage_transit') === '');

$pages = (array) apply_filters('taxmod_logistics_pages', []);
$own   = array_values(array_filter($pages, static fn (mixed $page): bool => is_array($page) && ($page['slug'] ?? '') === 'taxebay-shipping'));
$check('the eBay shipping page leaves the menu but stays reachable', ($own[0]['hidden'] ?? false) === true && ($own[0]['area'] ?? '') === 'outbound');

$stagesBefore === null ? delete_option(Settings::STAGES) : update_option(Settings::STAGES, $stagesBefore, false);
$listBefore === false ? delete_transient('taxebay_open_list') : set_transient('taxebay_open_list', $listBefore, 90);
delete_transient($noticeKey);

echo $bad === 0 ? "handover-check: all OK\n" : "handover-check: {$bad} FAIL\n";
exit($bad === 0 ? 0 : 1);
