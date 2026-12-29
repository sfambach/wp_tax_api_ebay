<?php declare(strict_types=1);

/**
 * Design night check 29.12.2026: when eBay does not answer (or its key does not open), the shipping steps lacked the eBay
 * buttons without a word. Now the step says so once, above its rows (taxmod_sales_stage_notices).
 *
 *     php scripts/dev/stage-notice-check.php [path/to/wordpress]
 *
 * Without eBay's keys no call leaves: «not answering» is the missing key; «answering» is the kept open list. Puts the kept
 * list back at the end. On main the first check is red.
 */

$wordpress = $argv[1] ?? (getenv('WP_ROOT') ?: '/home/user/wordpress');

define('WP_USE_THEMES', false);

require rtrim($wordpress, '/') . '/wp-load.php';

use TaxEbay\WordPress\Plugin;
use TaxEbay\WordPress\Settings;

$bad   = 0;
$check = static function (string $what, bool $ok, string $seen = '') use (&$bad): void {
    echo ($ok ? '  OK   ' : '  FAIL ') . $what . ($ok || $seen === '' ? '' : ' — ' . $seen) . "\n";
    $bad += $ok ? 0 : 1;
};

if (! Plugin::salesHasSteps()) {
    echo "stage-notice-check: skipped (sales module without steps)\n";
    exit(0);
}

$admins = get_users(['role' => 'administrator', 'number' => 1, 'fields' => 'ID']);
wp_set_current_user((int) ($admins[0] ?? 1));
add_filter('user_has_cap', static fn (array $caps): array => ['taxmod_ship' => true] + $caps);

$listBefore = get_transient('taxebay_open_list');
$fresh      = static function (): void {
    foreach (['stepData', 'stepFailure'] as $kept) {
        if (property_exists(Plugin::class, $kept)) {
            (new ReflectionProperty(Plugin::class, $kept))->setValue(null, null);
        }
    }
};

try {
    // eBay not answering: no kept list and no key that opens.
    delete_transient('taxebay_open_list');
    $fresh();
    $notice = (string) apply_filters('taxmod_sales_stage_notices', '', 'stage_pack');
    $check('eBay not answering: the step says so once, above its rows', substr_count($notice, 'notice-warning') === 1 && str_contains($notice, 'eBay'), wp_strip_all_tags($notice));

    // Not a shipping step of this module: nothing asked, nothing said.
    $fresh();
    $check('… a step without eBay tools asks eBay nothing and says nothing', (string) apply_filters('taxmod_sales_stage_notices', '', 'stage_other') === '');

    // eBay answering (the kept list): no warning.
    set_transient('taxebay_open_list', ['for' => md5(implode(',', array_keys(Settings::resends()))), 'sales' => []], 90);
    $fresh();
    $check('eBay answering: no warning', ! str_contains((string) apply_filters('taxmod_sales_stage_notices', '', 'stage_pack'), 'notice-warning'));
} finally {
    $listBefore === false ? delete_transient('taxebay_open_list') : set_transient('taxebay_open_list', $listBefore, 90);
}

echo $bad === 0 ? "stage-notice-check: all OK\n" : "stage-notice-check: {$bad} FAIL\n";
exit($bad === 0 ? 0 : 1);
