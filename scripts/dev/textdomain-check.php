<?php declare(strict_types=1);

/**
 * Earth-e2e 21.12.: the messages of the shipping page came in English on a German site — the text domain «taxebay» pointed
 * at the plugin folder, not at languages/. Against a local WordPress (de_DE): the domain names languages/, its texts come
 * in German, and reading the plugin header with translation (as the plugin screens and the updater do) keeps it so.
 *
 *     php scripts/dev/textdomain-check.php [path/to/wordpress]
 */

$wordpress = $argv[1] ?? (getenv('WP_ROOT') ?: '/home/user/wordpress');

define('WP_USE_THEMES', false);

require rtrim($wordpress, '/') . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/plugin.php';

wp_set_current_user(1);

$red = 0;
$check = static function (bool $ok, string $what) use (&$red): void {
    echo ($ok ? '  ok   ' : '  FAIL ') . $what . "\n";
    $red += $ok ? 0 : 1;
};

$file = dirname(__DIR__, 2) . '/wp-tax-api-ebay.php';
$languages = trailingslashit(dirname($file) . '/languages');
$german = str_starts_with(determine_locale(), 'de_');
echo '  locale ' . determine_locale() . "\n";

$check(get_plugin_data($file, false, false)['DomainPath'] === '/languages', 'the plugin header names its language folder');
$path = $GLOBALS['wp_textdomain_registry']->get('taxebay', determine_locale());
$check(is_string($path) && realpath($path) === realpath($languages), 'the text domain points at languages/ (' . var_export($path, true) . ')');
$check(! $german || __('Note on %s saved.', 'taxebay') === 'Notiz an %s gespeichert.', 'a shipping message comes in German');

get_plugin_data($file, false, true);
$path = $GLOBALS['wp_textdomain_registry']->get('taxebay', determine_locale());
$check(is_string($path) && realpath($path) === realpath($languages), 'after reading the header translated it still points at languages/');
$check(! $german || __('Resend of %s taken back.', 'taxebay') === 'Ersatzversand von %s zurückgenommen.', 'and the messages stay German');

echo $red === 0 ? "textdomain-check: all green\n" : "textdomain-check: {$red} FAIL\n";
exit($red === 0 ? 0 : 1);
