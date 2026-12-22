<?php declare(strict_types=1);

/**
 * Load time 22.12. (live page times after modeller 0.2.445): an option starting «taxmod» written by a form moved the modeller's
 * snapshot generation, and the next page read the large Lager nodes anew. This module names its process options through the
 * modeller's filter `taxmod_quiet_options` (wp-taxonomy-modeler#919): writing each of them in a POST keeps the generation, a
 * setting of this module still moves it. Before that modeller the check prints SKIP.
 *
 *     php scripts/dev/quiet-options-check.php /path/to/wordpress
 */

$root = $argv[1] ?? getenv('WP_ROOT') ?: '/home/user/wordpress';

define('WP_ADMIN', true);
define('WP_USE_THEMES', false);
require rtrim($root, '/') . '/wp-load.php';

$modeller = getenv('TAXMOD_ROOT') ?: WP_PLUGIN_DIR . '/wp-taxonomy-modeler';
require $modeller . '/scripts/dev/lib/no-write.php';

use Taxmod\WordPress\Persistence\Query;
use Taxmod\WordPress\Persistence\ShapeSnapshots;

wp_set_current_user(1);
$bad   = 0;
$check = static function (bool $ok, string $what, string $detail = '') use (&$bad): void {
    echo ($ok ? '  OK   ' : '  FAIL ') . $what . ($ok || $detail === '' ? '' : " — $detail") . "\n";
    $bad += $ok ? 0 : 1;
};

$quiet   = ['taxmod_ebay_calls', 'taxmod_ebay_listed_today', 'taxmod_ebay_stages', 'taxmod_ebay_tracking', 'taxmod_ebay_disputes', 'taxmod_ebay_resends', 'taxmod_ebay_notes', 'taxmod_ebay_deletion_log', 'taxmod_ebay_deletion_problem', 'taxmod_ebay_sales_started'];
$setting = 'taxmod_ebay_listing';
$names   = apply_filters('taxmod_quiet_options', []);
$check(is_array($names) && array_diff($quiet, $names) === [], 'the module names its process options as quiet', implode(', ', array_diff($quiet, is_array($names) ? $names : [])));
$check(is_array($names) && ! in_array($setting, $names, true), 'but not its setting ' . $setting);

if (! defined(ShapeSnapshots::class . '::QUIET_FILTER')) {
    echo "  SKIP this modeller asks no filter for quiet options: the generation moves as before\n";
    exit($bad === 0 ? 0 : 1);
}

global $wpdb;
$generation = static fn (): string => (string) $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", ShapeSnapshots::GENERATION));
$act        = static function (string $option) use ($generation): array {
    (new ReflectionProperty(Query::class, 'modelWritten'))->setValue(null, 0);
    ShapeSnapshots::forgetRequest();
    $before = $generation();
    $_SERVER['REQUEST_METHOD'] = 'POST';
    update_option($option, ['check' => microtime(true)], false);
    $_SERVER['REQUEST_METHOD'] = 'GET';
    ShapeSnapshots::endOfRequest();

    return [$before, $generation()];
};

foreach ($quiet as $option) {
    [$before, $after] = $act($option);
    $check($before === $after, $option . ' written by a form keeps the generation', "{$before} → {$after}");
}

[$before, $after] = $act($setting);
$check($before !== $after, 'the setting ' . $setting . ' written by a form still moves it', "{$before} → {$after}");

echo $bad === 0 ? "all green\n" : "{$bad} FAILED\n";
exit($bad === 0 ? 0 : 1);
