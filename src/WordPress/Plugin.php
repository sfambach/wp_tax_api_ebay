<?php declare(strict_types=1);

namespace TaxEbay\WordPress;

use DateTimeImmutable;
use SimpleXMLElement;
use TaxEbay\Core\Mail\EbayMailParser;
use Taxmod\Core\Import\Mail\ShopMailParser;
use Taxmod\Core\Exception\SecretDoesNotOpen;
use TaxEbay\Core\Api\EbayApiException;
use TaxEbay\Core\OAuth\AppKeys;
use TaxEbay\Core\OAuth\IdentityClient;
use TaxEbay\Core\OAuth\TokenClient;
use TaxEbay\Core\Purchases\PurchaseMapper;
use TaxEbay\Core\Purchases\PurchasesClient;
use TaxEbay\Core\Shipping\DhlLabelLink;
use TaxEbay\Core\Shipping\InsertGuides;
use TaxEbay\Core\Shipping\LabelMatch;
use TaxEbay\Core\Shipping\OpenShipment;
use TaxEbay\Core\Shipping\ParcelList;
use TaxEbay\Core\Shipping\Parcels;
use TaxEbay\Core\Shipping\Resends;
use TaxEbay\Core\Shipping\ShippingClient;
use TaxEbay\Core\Shipping\Stages;
use Taxmod\WordPress\Admin\StatusBar;

/**
 * The boundary: menu, connect, the OAuth return, the connection test. It wires WordPress to the core and decides nothing.
 *
 * @see https://github.com/sfambach/wp-taxonomy-modeler/blob/main/docs/pakete/ebay/konzept.md
 */
final class Plugin
{
    /** «Versand», the right of the shipping module (D-1632, before in the modeller's table); named as its filter names are. */
    private const SHIP_RIGHT = 'taxmod_ship';

    /** tax_mail keeps a DHL label 30 days, or 14 after it was printed; the label text cached here goes with it. */
    private const LABEL_KEEP_DAYS = 30;
    private const LABEL_KEEP_AFTER_PRINT_DAYS = 14;
    /** wp_tax_stock's main menu for incoming goods, outgoing goods and stock (TaxmodStock\WordPress\Plugin::MENU). */
    private const LOGISTICS_MENU = 'taxmod-logistik';
    /** A buyer's inquiry waits days for an answer; three hours keep the Post-Order calls far below their cap. */
    private const DISPUTE_CHECK_SECONDS = 3 * 3600;

    /** D-1168: the stock module's filters for a resend's goods (wp_tax_stock ≥ 0.42.0). */
    private const LOSS_LOTS = 'taxmod_stock_loss_lots';
    private const BOOK_LOSS = 'taxmod_stock_book_loss';
    private const CANCEL_LOSS = 'taxmod_stock_cancel_loss';

    public const VERSION    = '0.0.127';

    /**
     * The oldest modeller this release stands on (U3, W1-07): the gate asks it and the notice names it, so the two cannot drift.
     * A plain string — read before the modeller is loaded, it must name none of its classes (outage of 26.11.2026).
     *
     * D-1409, D-1415: the shared parser frame, HTTP block, ListPage::acting, ListPage::date/money/button (0.2.174, D-1500); the rights table
     * (0.2.237, D-1585); every button through ListPage::button/iconButton (0.2.305, D-1661).
     */
    // Screen::title since 0.2.438 (wp-taxonomy-modeler#892).
    public const MIN_MODELLER = '0.2.438';

    /** The eBay connection is set up in the configuration (D-1585); the shipping page and its acts are shipping. */
    public const CAPABILITY = \Taxmod\WordPress\Rights::CONFIGURE;

    /** The acts of the shipping page; every other act changes the connection. */
    private const SHIPPING_ACTS = [ShippingScreen::SHIP, ShippingScreen::RESEND, ShippingScreen::RESEND_TRACKING, ShippingScreen::RESEND_UNDO, ShippingScreen::NOTE, ShippingScreen::STAGE, ShippingScreen::LABEL_PDF, ShippingScreen::LABEL_PRINTED, ShippingScreen::LABEL_MATCH, ShippingScreen::INSERT, ShippingScreen::DHL_REFRESH, ShippingScreen::LOSS_LOTS];
    public const PAGE       = 'taxebay';

    /** The OAuth state of one user's pending consent — it plays the nonce for the return from eBay. */
    /** Shop S2: writes the sales module's postage scale as eBay's combined shipping. */
    public const COMBINED_SHIPPING = 'taxebay_combined_shipping';
    /** eBay's domestic services on ebay.de, kept a week. */
    public const SERVICES_CACHE = 'taxebay_shipping_services';

    /** Shop S2: the sales module's postage scale, `['base', 'step', 'cap']` in Euro. */
    public const POSTAGE_SCALE = 'taxmod_sales_postage_scale';

    private const STATE = 'taxebay_state_';

    /** Messages for the next page view of one user, after a redirect. */
    private const NOTICES = 'taxebay_notices_';

    /** D-1258: the stage counts of the last shipping page, so the Warenausgang's overview never calls eBay. */
    private const STAGE_COUNTS = 'taxebay_stage_counts';

    // D-1435 (3): eBay's list of open sales, kept briefly so a view and the action after it ask eBay once.
    private const OPEN_LIST = 'taxebay_open_list';
    private const OPEN_LIST_SECONDS = 90;

    /**
     * 2.0 G4 (Stefan 27.12.): the service the buyer took, by order, kept from every read of the open sales, so the sales module
     * can preset a sale's shipping method without asking eBay: `apply_filters(ORDER_SERVICE, '', $orderId)` → service code or ''.
     */
    public const ORDER_SERVICE = 'taxmod_ebay_order_service';

    private const ORDER_SERVICES = 'taxebay_order_services';

    /** The newest orders kept; older ones have long been shipped. */
    private const ORDER_SERVICES_KEPT = 500;

    // D-1435 (2), (3): the work that waits on DHL, GLS or eBay runs in WP-Cron, never in a page view.
    private const REFRESH_HOOK = 'taxebay_refresh_tracking';
    private const REFRESH_QUEUE = 'taxebay_refresh_queue';

    /** @var list<string> process options for the modeller's filter taxmod_quiet_options */
    public const QUIET_OPTIONS = [OptionCallLedger::OPTION, Settings::LISTED_TODAY, Settings::STAGES, Settings::TRACKING, Settings::DISPUTES,
        Settings::RESENDS, Settings::NOTES, AccountDeletionEndpoint::LOG, AccountDeletionEndpoint::PROBLEM, EbaySource::SALES_STARTED, self::ORDER_SERVICES];
    private const LABELS_HOOK = 'taxebay_fetch_labels';
    private const LABEL_FETCHES_PER_RUN = 10;

    public static function boot(): void
    {
        $plugin = new self();

        // D-1500: the German texts in languages/ — WordPress finds a plugin's own folder only when asked. Earth-e2e 21.12.: the
        // folder is named at once, so a text asked for before init (just-in-time loading) looks there too, and the header's
        // «Domain Path» keeps get_plugin_data() from pointing the domain at the plugin folder itself (messages came in English).
        if (isset($GLOBALS['wp_textdomain_registry']) && $GLOBALS['wp_textdomain_registry'] instanceof \WP_Textdomain_Registry) {
            $GLOBALS['wp_textdomain_registry']->set_custom_path('taxebay', dirname(__DIR__, 2) . '/languages');
        }

        add_action('init', static fn () => load_plugin_textdomain('taxebay', false, dirname(plugin_basename(dirname(__DIR__, 2) . '/wp-tax-api-ebay.php')) . '/languages'), 1);

        // An older modeller than MIN_MODELLER says so — asked by version, not by loading its classes (D-1187).
        add_action('admin_notices', static function (): void {
            if (class_exists(\Taxmod\WordPress\Plugin::class, false) && version_compare(\Taxmod\WordPress\Plugin::VERSION, self::MIN_MODELLER, '<')) {
                print '<div class="notice notice-warning"><p><strong>Taxmod eBay:</strong> ' . esc_html(sprintf(
                    /* translators: %s: the oldest Taxonomy Modeller version this release needs */
                    __('needs the Taxonomy Modeller %s or later.', 'taxebay'),
                    self::MIN_MODELLER
                )) . '</p></div>';
            }
        });
        add_action('admin_menu', $plugin->registerMenu(...), 20);
        add_action(self::REFRESH_HOOK, static function (): void {
            $plugin = new self();

            // D-1254 without a page: the cause goes to the log, the message to the next view of the one who clicked.
            try {
                $plugin->runRefresh();
            } catch (\Throwable $failure) {
                error_log('taxebay refresh: ' . $failure::class . ': ' . $failure->getMessage() . ' @ ' . $failure->getFile() . ':' . $failure->getLine());
                /* translators: %s: the error message */
                $plugin->notice(false, sprintf(__('The action failed: %s', 'taxebay'), $failure->getMessage()));
            }
        });
        add_action(self::LABELS_HOOK, self::fetchLabels(...));
        add_filter('taxmod_config_tabs', $plugin->registerTab(...));
        // Load time 22.12.: the call ledger, today's listings, the parcels' stages, tracking, disputes, resends and notes and the
        // deletion log are process state, never a field of the model; named here, an eBay act keeps the modeller's kept snapshots
        // (taxmod_quiet_options, wp-taxonomy-modeler#919; an older modeller asks no filter). Keys, connection and listing settings move them.
        add_filter('taxmod_quiet_options', static fn (mixed $names): array => [...(is_array($names) ? $names : []), ...self::QUIET_OPTIONS]);
        add_filter('taxmod_import_sources', static fn (array $sources): array => [...$sources, new EbaySource()]);
        // ⚠️ *D-1006: the eBay mails are read here, not in Taxmod Mail, which only fetches them (needs modeller 0.1.81).*
        add_filter('taxmail_parsers', static fn (array $parsers): array => ($reader = self::mailReader()) === null ? $parsers : [...$parsers, $reader]);
        add_action('rest_api_init', AccountDeletionEndpoint::register(...));
        add_action('admin_menu', $plugin->registerShippingPage(...), 21);
        // Stefan 28.12.2026 («eBay-Versand raus»): the sales module's shipping steps own the process bar and carry this page's tools;
        // the eBay shipping page stays reachable by its address but leaves the menu.
        // Prüftor D-1881 (D-1422): only with a sales module that has the steps; an older one keeps the page and its process bar.
        if (self::salesHasSteps()) {
            add_action(self::HANDED_OVER, $plugin->handedOver(...), 10, 2);
            add_filter(self::STEP_ACTIONS, static fn (mixed $html, mixed $context = []): string => self::stepPart($html, $context, 'buttons'), 10, 2);
            add_filter(self::STEP_DETAILS, static fn (mixed $html, mixed $context = []): string => self::stepPart($html, $context, 'details'), 10, 2);
            add_filter(self::STEP_NOTICES, $plugin->stepNotices(...), 10, 2);
            add_filter('taxmod_logistics_pages', static fn (mixed $pages): array => [...(is_array($pages) ? $pages : []), ['slug' => ShippingScreen::PAGE, 'area' => 'outbound', 'hidden' => true]]);
            add_action('admin_enqueue_scripts', self::enqueueOnSteps(...));
        } else {
            // D-1258: the Warenausgang's overview opens with the process bar of this module's stages.
            add_filter('taxmod_logistics_process_bar', self::processBar(...), 10, 2);
        }
        // INF-074, D-977: the sales module lists offers through these filters; the process stays there (D-1632).
        Listings::boot();
        OrderFees::boot();
        add_filter(self::ORDER_SERVICE, static fn (mixed $previous, mixed $order = ''): mixed => is_string($previous) && $previous !== ''
            ? $previous
            : self::orderService(is_scalar($order) ? (string) $order : ''), 10, 2);
        // Public pages hide links to listings that ended (WP Usefull Blocks «UB eBay offers»).
        ItemStatus::boot();

        // ⚠️ *Only where admin-post.php answers: `ShippingScreen::…` alone compiled the 38 KB shipping page on every page view (D-1187).
        // boot() itself runs on plugins_loaded, after the modeller has loaded; a second plugins_loaded hook added here never ran
        // and left every eBay action without its handler (0.0.73).*
        if (! method_exists(\Taxmod\WordPress\Plugin::class, 'handlesAdminActions') || \Taxmod\WordPress\Plugin::handlesAdminActions()) {
            add_action('admin_post_taxebay_save_keys', $plugin->safely($plugin->handleSaveKeys(...)));
            add_action('admin_post_taxebay_connect', $plugin->safely($plugin->handleConnect(...)));
            add_action('admin_post_taxebay_return', $plugin->safely($plugin->handleReturn(...)));
            add_action('admin_post_taxebay_check', $plugin->safely($plugin->handleCheck(...)));
            add_action('admin_post_' . self::COMBINED_SHIPPING, $plugin->safely($plugin->handleCombinedShipping(...)));
            add_action('admin_post_taxebay_disconnect', $plugin->safely($plugin->handleDisconnect(...)));
            add_action('admin_post_taxebay_export', $plugin->safely($plugin->handleExport(...)));
            add_action('admin_post_taxebay_ship', $plugin->safely($plugin->handleShip(...)));
            add_action('admin_post_taxebay_insert', $plugin->safely($plugin->handleInsert(...)));
            add_action('admin_post_taxebay_stage', $plugin->safely($plugin->handleStage(...)));
            foreach (Stages::ALL as $stage) {
                add_action('admin_post_' . ShippingScreen::BULK_TO . $stage, $plugin->safely($plugin->handleBulkStage(...)));
            }
            add_action('admin_post_taxebay_label_pdf', $plugin->safely($plugin->handleLabelPdf(...)));
            add_action('admin_post_' . ShippingScreen::LABEL_PRINTED, $plugin->safely($plugin->handleLabelPrinted(...)));
            add_action('admin_post_' . ShippingScreen::LABEL_MATCH, $plugin->safely($plugin->handleLabelMatch(...)));
            add_action('admin_post_' . ShippingScreen::DHL_REFRESH, $plugin->safely($plugin->handleDhlRefresh(...)));
            add_action('admin_post_' . ShippingScreen::RESEND, $plugin->safely($plugin->handleResend(...)));
            add_action('admin_post_' . ShippingScreen::RESEND_TRACKING, $plugin->safely($plugin->handleResendTracking(...)));
            add_action('admin_post_' . ShippingScreen::RESEND_UNDO, $plugin->safely($plugin->handleResendUndo(...)));
            add_action('admin_post_' . ShippingScreen::LOSS_LOTS, $plugin->safely($plugin->handleLossLots(...)));
            add_action('admin_post_' . ShippingScreen::NOTE, $plugin->safely($plugin->handleNote(...)));
        }
    }

    /**
     * The «eBay» tab of the modeller's Configuration page (D-945); the core checks capability and nonce before save.
     *
     * @param array<string, array<string, mixed>> $tabs
     * @return array<string, array<string, mixed>>
     */
    public function registerTab(array $tabs): array
    {
        $tabs['ebay'] = [
            'title'  => __('eBay', 'taxebay'),
            'render' => fn (): string => (new SettingsScreen())->fields($this->takeNotices()),
            'save'   => static fn (array $post): bool => self::saveKeys($post),
            'guide'  => static fn (): string => (new SettingsScreen())->guide(),
            'version' => self::VERSION,
            'reader'  => self::mailReader(),
        ];

        // The shared layout of D-981: the modeller draws access, fetch interval and settings in that order.
        if (SettingsScreen::sharedLayout()) {
            $tabs['ebay'] = [
                ...$tabs['ebay'],
                'credentials' => fn (): string => (new SettingsScreen())->credentials($this->takeNotices()),
                'test'        => static fn (): string => self::testConnection(),
                'forget'      => static function (): void {
                    Settings::forget();
                    Settings::forgetKeys();
                },
                'source'      => 'ebay',
                'render'      => static fn (): string => (new SettingsScreen())->settings(),
            ];
        }

        return $tabs;
    }

    /** The reader of eBay's mails, once; null while the modeller lacks the mail contract (before 0.1.81). */
    public static function mailReader(): ?EbayMailParser
    {
        static $reader = null;

        return $reader ??= class_exists(ShopMailParser::class) ? new EbayMailParser(self::VERSION) : null;
    }

    /** Only for a modeller without the tabs of D-945: then the module keeps its own page. */
    public function registerMenu(): void
    {
        if (self::hasConfigTabs()) {
            return;
        }

        $parent = isset($GLOBALS['admin_page_hooks']['taxmod']) ? 'taxmod' : 'options-general.php';

        add_submenu_page(
            $parent,
            __('eBay connection', 'taxebay'),
            __('eBay', 'taxebay'),
            self::CAPABILITY,
            self::PAGE,
            function (): void {
                print (new SettingsScreen())->page($this->takeNotices());
            }
        );
    }

    public static function settingsUrl(): string
    {
        return self::hasConfigTabs()
            // D-1741 (09.12.2026): the tab stands where the logistics puts it (Logistik › Einstellungen › Module).
            ? (method_exists(\Taxmod\WordPress\Admin\SettingsScreen::class, 'tabUrl') ? \Taxmod\WordPress\Admin\SettingsScreen::tabUrl('ebay') : admin_url('admin.php?page=taxmod-settings&tab=' . 'ebay'))
            : admin_url('admin.php?page=' . self::PAGE);
    }

    private static function hasConfigTabs(): bool
    {
        return defined('Taxmod\WordPress\Admin\SettingsScreen::TABS_FILTER');
    }

    public function handleConnect(): void
    {
        $keys = $this->keysOrBack('taxebay_connect');
        $state = wp_generate_password(32, false);
        set_transient(self::STATE . get_current_user_id(), $state, 15 * MINUTE_IN_SECONDS);

        // eBay's own host, which wp_safe_redirect would refuse.
        wp_redirect((new TokenClient($keys, ApiTransport::budgeted()))->consentUrl($state));
        exit;
    }

    /** eBay sends him back here with `code` and `state`; the state stands in for the nonce (CD-5). */
    public function handleReturn(): void
    {
        if (! current_user_can(self::CAPABILITY)) {
            self::fail(__('You may not change the eBay connection.', 'taxebay'));
        }

        $key = self::STATE . get_current_user_id();
        $expected = (string) get_transient($key);
        delete_transient($key);
        $state = isset($_GET['state']) ? sanitize_text_field(wp_unslash($_GET['state'])) : '';

        if ($expected === '' || ! hash_equals($expected, $state)) {
            self::fail(__('This answer from eBay does not belong to a connection you started. Please connect again.', 'taxebay'));
        }

        $code = isset($_GET['code']) ? sanitize_text_field(wp_unslash($_GET['code'])) : '';
        $keys = Settings::appKeys();

        if ($code === '' || $keys === null) {
            $this->notice(false, __('eBay sent no consent code — the connection was declined or cancelled.', 'taxebay'));
            $this->back();
        }

        try {
            $http = ApiTransport::budgeted();
            $tokens = (new TokenClient($keys, $http))->exchangeCode($code, time());
            $username = (new IdentityClient($keys->environment, $http))->username($tokens->accessToken);
            Settings::saveConnection(Settings::vault()->seal((string) $tokens->refreshToken), (int) $tokens->refreshExpiresAt, $username);
            /* translators: %s: eBay user name */
            $this->notice(true, sprintf(__('Connected as %s.', 'taxebay'), $username));
        } catch (EbayApiException $failure) {
            /* translators: %s: eBay's answer */
            $this->notice(false, sprintf(__('Not connected: %s', 'taxebay'), $failure->getMessage()));
        }

        $this->back();
    }

    /** Shop S2: the postage scale as combined shipping rules at eBay (each further article, maximum per order). */
    public function handleCombinedShipping(): void
    {
        $keys  = $this->keysOrBack(self::COMBINED_SHIPPING);
        $scale = apply_filters(self::POSTAGE_SCALE, null);

        if (! is_array($scale)) {
            $this->notice(false, __('The sales module names no postage scale.', 'taxebay'));
            $this->back();
        }

        try {
            $done = (new \TaxEbay\Core\Listing\CombinedShipping($keys->environment, ApiTransport::budgeted()))
                ->apply(self::listingToken(), (float) ($scale['step'] ?? 0), (float) ($scale['cap'] ?? 0));
            /* translators: %s: what was written */
            $this->notice(true, sprintf(__('✓ Combined shipping at eBay: %s.', 'taxebay'), implode('; ', $done)));
        } catch (EbayApiException $e) {
            /* translators: %s: reason */
            $this->notice(false, sprintf(__('Combined shipping not written: %s', 'taxebay'), $e->getMessage()));
        }

        $this->back();
    }

    /**
     * eBay's domestic services on ebay.de (code → name, carrier), kept a week; empty while not connected. Throws when eBay fails.
     *
     * @return array<string, array{name: string, carrier: string}>
     */
    public static function shippingServices(bool $fresh = false): array
    {
        $kept = $fresh ? false : get_transient(self::SERVICES_CACHE);

        if (is_array($kept) && $kept !== []) {
            return $kept;
        }

        $keys = Settings::appKeys();

        if ($keys === null || Settings::connection() === null) {
            return [];
        }

        $services = (new \TaxEbay\Core\Listing\ShippingPolicyMaker($keys->environment, ApiTransport::budgeted()))->services(self::listingToken());

        set_transient(self::SERVICES_CACHE, $services, WEEK_IN_SECONDS);

        return $services;
    }

    /** A service's eBay name from the kept list only — a page never asks eBay for it; unknown, the code stays. */
    public static function serviceName(string $code): string
    {
        $kept = get_transient(self::SERVICES_CACHE);
        $name = is_array($kept) && is_array($kept[$code] ?? null) ? trim((string) ($kept[$code]['name'] ?? '')) : '';

        return $name !== '' ? $name : $code;
    }

    public function handleCheck(): void
    {
        $this->keysOrBack('taxebay_check');
        $result = self::testConnection();
        $this->notice(str_starts_with($result, '✓'), $result);
        $this->back();
    }

    /** One sentence for the modeller's «Test connection» (D-981) and the old link: who eBay says this site is. */
    public static function testConnection(): string
    {
        $keys = Settings::appKeys();
        $connection = Settings::connection();

        if ($keys === null || $connection === null) {
            return __('Not connected yet: save the keys, then «Connect to eBay».', 'taxebay');
        }

        try {
            $http = ApiTransport::budgeted();
            $tokens = (new TokenClient($keys, $http))->refresh(Settings::vault()->open($connection['refresh']), time(), $connection['scopes'] ?? null);

            /* translators: %s: eBay user name */
            return sprintf(__('✓ Connection works: eBay knows this site as %s.', 'taxebay'), (new IdentityClient($keys->environment, $http))->username($tokens->accessToken));
        } catch (EbayApiException | SecretDoesNotOpen $failure) {
            /* translators: %s: reason */
            return sprintf(__('Connection test failed: %s', 'taxebay'), $failure->getMessage());
        }
    }

    /**
     * His purchases of the last 90 days as eBay delivers them, as a JSON file — to compare them with what the model
     * holds from the mails. Reads only; nothing reaches the inbox.
     */
    public function handleExport(): void
    {
        $keys = $this->keysOrBack('taxebay_export');
        $connection = Settings::connection();

        if ($connection === null) {
            $this->notice(false, __('Not connected yet.', 'taxebay'));
            $this->back();
        }

        try {
            $http = ApiTransport::budgeted();
            $token = (new TokenClient($keys, $http))->refresh(Settings::vault()->open($connection['refresh']), time(), $connection['scopes'] ?? null)->accessToken;
            $now = new DateTimeImmutable('now');
            $orders = (new PurchasesClient($keys->environment, $http))
                ->ordersCreatedBetween($token, $now->modify('-' . (PurchasesClient::MAX_DAYS_BACK - 1) . ' days'), $now);
        } catch (EbayApiException | SecretDoesNotOpen $failure) {
            /* translators: %s: reason */
            $this->notice(false, sprintf(__('Export failed: %s', 'taxebay'), $failure->getMessage()));
            $this->back();
        }

        $mapper = new PurchaseMapper();
        $rows = array_map(static fn (SimpleXMLElement $order): array => [
            ...$mapper->map($order)->toArray(),
            'order_numbers' => $mapper->orderNumbers($order),
            'order_status'  => (string) $order->OrderStatus,
            'paid_at'       => (string) ($order->PaidTime ?? ''),
        ], $orders);

        nocache_headers();
        header('Content-Type: application/json; charset=utf-8');
        header('Content-Disposition: attachment; filename="ebay-purchases-' . gmdate('Y-m-d') . '.json"');
        echo wp_json_encode(['exported_at' => $now->format(DATE_ATOM), 'orders' => $rows], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    /** «eBay shipping» under the modeller's menu (D-976). */
    public function registerShippingPage(): void
    {
        // Outgoing goods belong to the «Logistik» menu of wp_tax_stock ≥ 0.3.0 (D-1004); without it the old place.
        $parent = match (true) {
            isset($GLOBALS['admin_page_hooks'][self::LOGISTICS_MENU]) => self::LOGISTICS_MENU,
            isset($GLOBALS['admin_page_hooks']['taxmod'])            => 'taxmod',
            default                                                  => 'tools.php',
        };

        $hook = add_submenu_page($parent, __('eBay shipping', 'taxebay'), __('eBay shipping', 'taxebay'), self::SHIP_RIGHT, ShippingScreen::PAGE, function (): void {
            $tab = isset($_GET['tab']) ? sanitize_key(wp_unslash($_GET['tab'])) : Stages::OPEN;
            $orderBy = isset($_GET['orderby']) ? sanitize_key(wp_unslash($_GET['orderby'])) : 'date';
            $list = new ParcelList(
                isset($_GET['s']) ? sanitize_text_field(wp_unslash($_GET['s'])) : '',
                isset($_GET['label']) ? sanitize_key(wp_unslash($_GET['label'])) : '',
                isset($_GET['paid']) ? sanitize_key(wp_unslash($_GET['paid'])) : '',
                in_array($orderBy, ParcelList::ORDER_BY, true) ? $orderBy : 'date',
                isset($_GET['order']) && sanitize_key(wp_unslash($_GET['order'])) === 'desc',
            );
            $stages = Settings::stages();
            $carrier = [];
            $disputes = [];

            try {
                $open = self::shownWithTracking(self::accessToken(), $tab, $stages, $list, $carrier, $disputes);
            } catch (EbayApiException | SecretDoesNotOpen $failure) {
                $open = $failure->getMessage();
            }

            if (is_array($open)) {
                set_transient(self::STAGE_COUNTS, Stages::counts(Parcels::of($open), $stages, time()), DAY_IN_SECONDS);
            }

            $labels = self::dhlLabels();
            // D-1168: the stock a resend's goods can leave; only on the tabs a resend starts from.
            // Live checks 50/52: the lots come when a resend dialog opens (handleLossLots); the stock module reads its whole book for them.
            $stockLots = in_array($tab, Resends::FROM, true) && has_filter(self::LOSS_LOTS);

            print (new ShippingScreen())->page($open, $this->takeNotices(), self::seller(), $stages, $tab, time(), $list, $labels, $carrier, is_array($open) ? self::labelsByOrder($open, $labels) : [], $disputes, Settings::resends(), $stockLots, Settings::notes());
        });

        if ($hook !== false) {
            add_action('load-' . $hook, self::enqueueLabelPrint(...));
            add_action('load-' . $hook, self::enqueueLossLots(...));
        }
    }

    /**
     * The Warenausgang's process bar (D-1258): the shipping stages with the counts of the last shipping page, each arrow into its
     * tab; without those counts the stages stand bare. Never a call to eBay here.
     */
    public static function processBar(string $html, string $area): string
    {
        if ($area !== 'outbound' || $html !== '' || ! current_user_can(self::SHIP_RIGHT) || ! method_exists(StatusBar::class, 'process')) {
            return $html;
        }

        $counts = get_transient(self::STAGE_COUNTS);
        $steps = [];

        foreach (Stages::ALL as $stage) {
            $steps[] = is_array($counts) && isset($counts[$stage]) ? [$stage, ShippingScreen::stageName($stage), (int) $counts[$stage]] : [$stage, ShippingScreen::stageName($stage)];
        }

        return StatusBar::process($steps, '', static fn (string $stage): string => ShippingScreen::address(['tab' => $stage]));
    }

    /** Stefan 28.12.2026: «Übergeben» in the sales module's step «Packen» (wp_tax_log_sales SalesService::HANDED_OVER). */
    public const HANDED_OVER = 'taxmod_sales_handed_over';
    /** The row buttons, row details and messages of the sales module's shipping steps (wp_tax_log_sales StagePage). */
    public const STEP_ACTIONS = 'taxmod_sales_stage_actions';
    public const STEP_DETAILS = 'taxmod_sales_stage_details';
    public const STEP_NOTICES = 'taxmod_sales_stage_notices';
    /** The shipping module's tracking numbers of the shipments bought for sales (wp_tax_shipping Plugin::NUMBERS_OF_SALES). */
    public const NUMBERS_OF_SALES = 'taxmod_shipping_numbers_of_sales';
    /** The sales module's shipping steps → this module's stages; their pages are `taxmod-wa-…` (StagePage::slug). */
    private const STEP_STAGES = ['stage_sold' => Stages::OPEN, 'stage_provide' => Stages::OPEN, 'stage_pack' => Stages::PACKED, 'stage_transit' => Stages::SHIPPED, 'stage_delivered' => Stages::RECEIVED];
    private const STEP_PAGES = 'taxmod-wa-';
    /** The first sales module with the shipping steps' filters and «Übergeben» naming platform and order (D-1881). */
    public const MIN_SALES_STEPS = '1.9.7';

    /** Asked by version, not by loading the sales module's classes (D-1422). */
    public static function salesHasSteps(): bool
    {
        return defined('TAXMOD_SALES_VERSION') && version_compare((string) constant('TAXMOD_SALES_VERSION'), self::MIN_SALES_STEPS, '>=');
    }
    /** The shipping module's carrier codes → eBay's (ShippingClient::CARRIERS). */
    private const CARRIER_OF = ['dhl' => 'DHL', 'post' => 'DEUTSCHE_POST', 'hermes' => 'HERMES', 'dpd' => 'DPD', 'gls' => 'GLS', 'ups' => 'UPS'];

    /** @var array{open: list<OpenShipment>, labels: array<string, string>}|null eBay's open sales once per page; [] when eBay did not answer */
    private static ?array $stepData = null;

    /**
     * One part of an eBay sale's row in a shipping step — its buttons or its details (ShippingScreen::stepParts); any other sale,
     * or eBay not answering, leaves the given markup. One call to eBay per page, kept OPEN_LIST_SECONDS.
     */
    private static function stepPart(mixed $html, mixed $context, string $part): string
    {
        $html  = is_string($html) ? $html : '';
        $order = is_array($context) && strtolower((string) ($context['platform'] ?? '')) === 'ebay' ? trim((string) ($context['number'] ?? '')) : '';
        $stage = self::STEP_STAGES[is_array($context) ? (string) ($context['stage'] ?? '') : ''] ?? null;

        if ($order === '' || $stage === null || ! current_user_can(self::SHIP_RIGHT)) {
            return $html;
        }

        foreach (Parcels::of(self::stepData()['open']) as $parcel) {
            if (in_array($order, array_map(static fn (OpenShipment $sale): string => $sale->orderId, $parcel), true)) {
                $parts = (new ShippingScreen())->stepParts($parcel, self::seller(), $stage, self::$stepData['labels'][$parcel[0]->orderId] ?? '', Settings::resends(),
                    Settings::notes(), has_filter(self::LOSS_LOTS) && in_array($stage, Resends::FROM, true));

                return $part === 'buttons' ? trim($html . ' ' . $parts['buttons']) : $html . $parts['note'] . $parts['details'];
            }
        }

        return $html;
    }

    /** @var string|null why eBay's open sales could not be read for the shipping steps (null: read, or not asked yet) */
    private static ?string $stepFailure = null;

    /**
     * eBay's open sales and their labels, read once per page for the shipping steps; when eBay does not answer or the key does
     * not open, none — and the reason is kept for stepNotices().
     *
     * @return array{open: list<OpenShipment>, labels: array<string, string>}
     */
    private static function stepData(): array
    {
        if (self::$stepData === null) {
            try {
                $open = self::openList();
                self::$stepData = ['open' => $open, 'labels' => self::labelsByOrder($open, self::dhlLabels())];
            } catch (EbayApiException | SecretDoesNotOpen $failure) {
                self::$stepData    = ['open' => [], 'labels' => []];
                self::$stepFailure = $failure->getMessage();
            }
        }

        return self::$stepData;
    }

    /**
     * The messages of this module's acts (reported shipped, failed) above the shipping step they were done in — and, once, that
     * eBay did not answer, so the eBay buttons of its rows are missing (design night check 29.12.: before, they were missing silently).
     */
    public function stepNotices(mixed $html, mixed $step = ''): string
    {
        $html = is_string($html) ? $html : '';

        if (! current_user_can(self::SHIP_RIGHT)) {
            return $html;
        }

        // The notices stand above the rows, so the step asks eBay here — the one read per page the rows use too.
        if (is_string($step) && isset(self::STEP_STAGES[$step])) {
            self::stepData();
        }

        if (self::$stepFailure !== null) {
            /* translators: %s: eBay's error message */
            $html .= '<div class="notice notice-warning inline"><p>' . esc_html(sprintf(__('eBay did not answer: %s. The eBay buttons are missing in this view.', 'taxebay'), rtrim(self::$stepFailure, '. '))) . '</p></div>';
        }

        foreach ($this->takeNotices() as $notice) {
            $html .= '<div class="notice ' . ($notice['ok'] ? 'notice-success' : 'notice-error') . ' inline"><p>' . esc_html($notice['text']) . '</p></div>';
        }

        return $html;
    }

    /**
     * Stefan 28.12.2026: «Übergeben» tells eBay the parcel is on its way — the tracking number of the postage bought for the sale
     * (Versand module) with its carrier. A sale with an eBay label eBay knows already; a sale without a number gets a message, and
     * «Mark shipped» stays in its row under «Unterwegs».
     *
     * @param mixed $ids   the sales' record ids
     * @param mixed $sales list of ['sale' => id, 'number' => order number, 'platform' => name]
     */
    public function handedOver(mixed $ids, mixed $sales = []): void
    {
        $byOrder = [];

        foreach (is_array($sales) ? $sales : [] as $sale) {
            if (is_array($sale) && strtolower((string) ($sale['platform'] ?? '')) === 'ebay' && trim((string) ($sale['number'] ?? '')) !== '') {
                $byOrder[trim((string) $sale['number'])] = (int) ($sale['sale'] ?? 0);
            }
        }

        if ($byOrder === []) {
            return;
        }

        try {
            $open    = self::openSales(array_keys($byOrder));
            $numbers = self::numbersOfSales(array_values(array_filter($byOrder)));
            $token   = null;
            $client  = null;

            foreach ($open as $sale) {
                $bought  = $numbers[$byOrder[$sale->orderId] ?? 0] ?? null;
                $number  = is_array($bought) ? (string) (((array) ($bought['numbers'] ?? []))[0] ?? '') : '';
                $carrier = is_array($bought) ? (self::CARRIER_OF[strtolower((string) ($bought['carrier'] ?? ''))] ?? '') : '';

                if ($sale->labelled || $sale->tracking !== '') {
                    Settings::saveStage([$sale->orderId], Stages::SHIPPED, time());
                    continue;
                }

                if ($number === '' || $carrier === '') {
                    /* translators: %s: eBay order number */
                    $this->notice(false, sprintf(__('%s: no tracking number of a bought postage — report it to eBay in the row («Mark shipped»).', 'taxebay'), $sale->orderId));
                    continue;
                }

                $token ??= self::accessToken();
                $client ??= self::shippingClient();
                $client->markShipped($token, $sale->orderId, $sale->items, $carrier, (string) preg_replace('/[^A-Za-z0-9]/', '', $number), gmdate('Y-m-d\TH:i:s.000\Z'));
                Settings::saveStage([$sale->orderId], Stages::SHIPPED, time());
                self::forgetOpenList();
                /* translators: %s: eBay order number */
                $this->notice(true, sprintf(__('%s reported as shipped.', 'taxebay'), $sale->orderId));
            }
        } catch (EbayApiException | SecretDoesNotOpen $failure) {
            /* translators: %s: the error message */
            $this->notice(false, sprintf(__('eBay was not told of the handover: %s', 'taxebay'), $failure->getMessage()));
        }
    }

    /**
     * The shipping module's numbers by sale; a shipping module that cannot read its shipments (roles not set) answers none,
     * so «Übergeben» still goes through and the sale keeps «Mark shipped».
     *
     * @param list<int> $saleIds
     * @return array<int|string, mixed>
     */
    private static function numbersOfSales(array $saleIds): array
    {
        try {
            return (array) apply_filters(self::NUMBERS_OF_SALES, [], $saleIds);
        } catch (\Throwable $failure) {
            error_log('taxebay handover: ' . $failure::class . ': ' . $failure->getMessage());

            return [];
        }
    }

    /** The insert, 62 mm label and «Send again» scripts on the sales module's shipping steps too. */
    private static function enqueueOnSteps(): void
    {
        $page   = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';
        $module = isset($_GET['module']) ? sanitize_key(wp_unslash($_GET['module'])) : '';

        if ($page === 'taxmod-lager-modul' && str_starts_with($module, self::STEP_PAGES) && current_user_can(self::SHIP_RIGHT)) {
            self::enqueueLabelPrint();
            self::enqueueLossLots();
        }
    }

    /** The Etiketten module's script for 62 mm postage, attached by its handle only (D-1507). */
    public const LABEL62 = 'taxmod-label62';

    /** D-1507: the label PDF is read in the browser by the Etiketten module's script and never uploaded; without that module there is no button. */
    private static function enqueueLabelPrint(): void
    {
        if (! wp_script_is(self::LABEL62, 'registered')) {
            return;
        }

        $main = dirname(__DIR__, 2) . '/wp-tax-api-ebay.php';
        wp_enqueue_script('taxebay-label-link', plugins_url('assets/label-link.js', $main), [self::LABEL62], self::VERSION, true);
        // D-1595: the insert as a picture through the same print dialog; the Dancing Script of his signature (his wish 2026-10-23).
        wp_enqueue_style('taxebay-insert-font', 'https://fonts.googleapis.com/css2?family=Dancing+Script:wght@600&display=block', [], null);
        wp_enqueue_script('taxebay-insert-picture', plugins_url('assets/insert-picture.js', $main), [self::LABEL62], self::VERSION, true);
        wp_localize_script('taxebay-label-link', 'taxebayLabel', [
            'failed' => __('The label could not be read:', 'taxebay'),
            'noLink'  => __('Paste the «print label» link from DHL\'s mail first.', 'taxebay'),
            // Not wp_nonce_url(): that escapes & for HTML, and this goes to a script.
            'fetch'   => add_query_arg(['action' => ShippingScreen::LABEL_PDF, '_wpnonce' => wp_create_nonce(ShippingScreen::LABEL_PDF)], admin_url('admin-post.php')),
            'printed' => add_query_arg(['action' => ShippingScreen::LABEL_PRINTED, '_wpnonce' => wp_create_nonce(ShippingScreen::LABEL_PRINTED)], admin_url('admin-post.php')),
            'match'   => add_query_arg(['action' => ShippingScreen::LABEL_MATCH, '_wpnonce' => wp_create_nonce(ShippingScreen::LABEL_MATCH)], admin_url('admin-post.php')),
        ]);
    }

    /** The script that fills the lot choice of «Send again» when its dialog opens. */
    private static function enqueueLossLots(): void
    {
        $main = dirname(__DIR__, 2) . '/wp-tax-api-ebay.php';
        wp_enqueue_script('taxebay-loss-lots', plugins_url('assets/loss-lots.js', $main), [], self::VERSION, true);
        wp_localize_script('taxebay-loss-lots', 'taxebayLots', [
            'url' => add_query_arg(['action' => ShippingScreen::LOSS_LOTS, '_wpnonce' => wp_create_nonce(ShippingScreen::LOSS_LOTS)], admin_url('admin-post.php')),
        ]);
    }

    /**
     * The stock lots a resend's goods can leave (D-1168), as pairs so the stock module's order holds in the browser.
     * Asked only when a «Send again» dialog opens (live checks 50/52).
     */
    public function handleLossLots(): void
    {
        $this->guard(ShippingScreen::LOSS_LOTS);
        $lots = has_filter(self::LOSS_LOTS) ? (array) apply_filters(self::LOSS_LOTS, []) : [];
        $pairs = [];

        foreach ($lots as $lot => $name) {
            $pairs[] = [(string) absint($lot), sanitize_text_field((string) $name)];
        }

        wp_send_json($pairs);
    }

    /**
     * Label links tax_mail read from DHL's mails (tax_mail ≥ 0.3.0); only links this plugin would fetch are kept.
     *
     * @return list<array{cart: string, date: string, links: list<string>, printed_at: ?int}>
     */
    private static function dhlLabels(): array
    {
        $labels = [];

        foreach ((array) apply_filters('taxmail_shipping_labels', []) as $label) {
            $links = array_values(array_filter(array_map('strval', (array) ($label['links'] ?? [])), DhlLabelLink::accepts(...)));

            if ($links !== []) {
                $labels[] = ['cart' => (string) ($label['cart'] ?? ''), 'date' => (string) ($label['date'] ?? ''), 'links' => $links, 'printed_at' => self::printedAt($label['printed_at'] ?? null)];
            }
        }

        return $labels;
    }

    /** tax_mail's printed_at as a timestamp, whether it hands over seconds or a date string; null when not printed. */
    private static function printedAt(mixed $value): ?int // mixed: tax_mail does not fix the format
    {
        if (is_int($value) || (is_string($value) && ctype_digit($value))) {
            return (int) $value > 0 ? (int) $value : null;
        }

        $time = is_string($value) && $value !== '' ? strtotime($value) : false;

        return $time === false ? null : $time;
    }

    /** The eBay user name his account is connected as. */
    private static function seller(): string
    {
        return Settings::connection()['username'] ?? '';
    }

    /** One tracking number for every sale of the parcel (Parcels). */
    public function handleShip(): void
    {
        $this->guard(ShippingScreen::SHIP);
        $wanted = self::orderIds(isset($_POST['orders']) ? sanitize_text_field(wp_unslash($_POST['orders'])) : '');
        $carrier = strtoupper(isset($_POST['carrier']) ? sanitize_key(wp_unslash($_POST['carrier'])) : '');
        $tracking = (string) preg_replace('/[^A-Za-z0-9]/', '', isset($_POST['tracking']) ? sanitize_text_field(wp_unslash($_POST['tracking'])) : '');

        try {
            $sales = self::openSales($wanted);

            if ($tracking === '' || $sales === []) {
                throw new EbayApiException(__('Order not open any more, or no tracking number.', 'taxebay'));
            }

            $token = self::accessToken();
            $client = self::shippingClient();

            self::forgetOpenList();

            foreach ($sales as $sale) {
                $client->markShipped($token, $sale->orderId, $sale->items, $carrier, $tracking, gmdate('Y-m-d\TH:i:s.000\Z'));
                Settings::saveStage([$sale->orderId], Stages::SHIPPED, time());
                /* translators: %s: eBay order number */
                $this->notice(true, sprintf(__('%s reported as shipped.', 'taxebay'), $sale->orderId));
            }
        } catch (EbayApiException | SecretDoesNotOpen $failure) {
            $this->notice(false, $failure->getMessage());
        }

        wp_safe_redirect(wp_get_referer() ?: ShippingScreen::address());
        exit;
    }

    /**
     * D-1168: the parcel goes out a second time. The goods leave stock as a loss naming the sale, the parcel goes back to
     * «Open», the first tracking number stays on record. eBay is not told.
     */
    public function handleResend(): void
    {
        $this->guard(ShippingScreen::RESEND);
        $orders = self::orderIds(isset($_POST['orders']) ? sanitize_text_field(wp_unslash($_POST['orders'])) : '');
        $reason = isset($_POST['reason']) ? sanitize_key(wp_unslash($_POST['reason'])) : '';
        $reason = in_array($reason, Resends::REASONS, true) ? $reason : Resends::OTHER;
        $note = isset($_POST['note']) ? sanitize_text_field(wp_unslash($_POST['note'])) : '';
        $tracking = Resends::cleanNumber(isset($_POST['tracking']) ? sanitize_text_field(wp_unslash($_POST['tracking'])) : '');
        $lot = absint($_POST['lot'] ?? 0);
        $quantity = isset($_POST['quantity']) ? sanitize_text_field(wp_unslash($_POST['quantity'])) : '1';

        try {
            $sales = self::openSales($orders);

            if ($sales === []) {
                throw new EbayApiException(__('Order not found at eBay.', 'taxebay'));
            }

            $ids = array_map(static fn (OpenShipment $sale): string => $sale->orderId, $sales);
            $stages = Settings::stages();
            $stage = Stages::of($sales, $stages, time());
            $known = Settings::trackingNumbers();
            $resends = Settings::resends();
            $previous = Resends::trackingOf($resends, $ids) ?: implode(', ', array_unique(array_filter(array_map(static fn (string $id): string => $known[$id] ?? '', $ids))));
            $sale = SaleRecord::lookup();
            $deal = 0;

            if ($lot > 0) {
                $record = $sale?->find($ids[0]);
                $booked = apply_filters(self::BOOK_LOSS, null, [
                    'sale'     => $record?->recordId ?? 0,
                    'lot'      => $lot,
                    'quantity' => $quantity,
                    /* translators: 1: reason, 2: eBay order numbers */
                    'reason'   => sprintf(__('Verlust: Ersatzversand (%1$s) · eBay %2$s', 'taxebay'), ShippingScreen::reasonNames()[$reason], implode(', ', $ids)) . ($note === '' ? '' : ' · ' . $note),
                    'date'     => current_time('Y-m-d'),
                    /* translators: %s: eBay order numbers */
                    'title'    => sprintf(__('Verlust Ersatzversand eBay %s', 'taxebay'), implode(', ', $ids)),
                ]);

                if ($booked instanceof \WP_Error) {
                    throw new EbayApiException($booked->get_error_message());
                }

                if (! is_int($booked)) {
                    throw new EbayApiException(__('The stock module did not book the goods — is Taxmod Stock 0.42.0 or newer active?', 'taxebay'));
                }

                $deal = $booked;
            }

            Settings::saveResends(Resends::add($resends, $ids, [
                'at' => time(), 'reason' => $reason, 'note' => $note, 'tracking' => $tracking, 'previous_tracking' => $previous,
                'previous_stage' => $stage, 'deal' => $deal, 'who' => wp_get_current_user()->display_name,
            ]));
            Settings::saveStage($ids, Stages::OPEN, time());

            if ($tracking !== '' && $sale !== null) {
                $this->keepOnSale($sale->addTracking($ids[0], $tracking));
            }

            /* translators: %s: eBay order numbers */
            $this->notice(true, sprintf(__('%s goes out again: back in «Open».', 'taxebay'), implode(', ', $ids)) . ($deal > 0 ? ' ' . __('The goods are booked as a loss.', 'taxebay') : ''));
        } catch (EbayApiException | SecretDoesNotOpen $failure) {
            $this->notice(false, $failure->getMessage());
        }

        wp_safe_redirect(wp_get_referer() ?: ShippingScreen::address());
        exit;
    }

    /** D-1168: the new parcel's number, entered when the label came after the resend (his case: DHL sent it by mail). */
    public function handleResendTracking(): void
    {
        $this->guard(ShippingScreen::RESEND_TRACKING);
        $orders = self::orderIds(isset($_POST['orders']) ? sanitize_text_field(wp_unslash($_POST['orders'])) : '');
        $tracking = Resends::cleanNumber(isset($_POST['tracking']) ? sanitize_text_field(wp_unslash($_POST['tracking'])) : '');
        $resends = Settings::resends();

        if ($tracking === '' || Resends::latest($resends, $orders) === null) {
            $this->notice(false, __('Enter the tracking number of the new parcel.', 'taxebay'));
        } else {
            Settings::saveResends(Resends::withTracking($resends, $orders, $tracking));
            $sale = SaleRecord::lookup();

            if ($sale !== null) {
                $this->keepOnSale($sale->addTracking($orders[0], $tracking));
            }

            /* translators: %s: tracking number */
            $this->notice(true, sprintf(__('Tracking number %s kept for the new parcel.', 'taxebay'), $tracking));
        }

        wp_safe_redirect(wp_get_referer() ?: ShippingScreen::address());
        exit;
    }

    /** Stefan 2026-12-21 «notiz hinzufügen»: his note on the parcel; an empty one takes it off again. */
    public function handleNote(): void
    {
        $this->guard(ShippingScreen::NOTE);
        $orders = self::orderIds(isset($_POST['orders']) ? sanitize_text_field(wp_unslash($_POST['orders'])) : '');
        $text = isset($_POST['note']) ? sanitize_textarea_field(wp_unslash($_POST['note'])) : '';

        if ($orders === []) {
            $this->notice(false, __('No order named.', 'taxebay'));
        } else {
            Settings::saveNote($orders, $text, wp_get_current_user()->display_name, time());
            $this->notice(true, sprintf(
                /* translators: %s: eBay order numbers */
                trim($text) === '' ? __('Note on %s taken off.', 'taxebay') : __('Note on %s saved.', 'taxebay'),
                implode(', ', $orders)
            ));
        }

        wp_safe_redirect(wp_get_referer() ?: ShippingScreen::address());
        exit;
    }

    /** D-1168, his rule «jeder Schritt rückgängig»: the loss is cancelled, the number taken off, the stage restored. */
    public function handleResendUndo(): void
    {
        $this->guard(ShippingScreen::RESEND_UNDO);
        $orders = self::orderIds(isset($_POST['orders']) ? sanitize_text_field(wp_unslash($_POST['orders'])) : '');
        [$kept, $latest] = Resends::undo(Settings::resends(), $orders);

        if ($latest === null) {
            $this->notice(false, __('Nothing to take back.', 'taxebay'));
            wp_safe_redirect(wp_get_referer() ?: ShippingScreen::address());
            exit;
        }

        if ((int) ($latest['deal'] ?? 0) > 0) {
            $cancelled = apply_filters(self::CANCEL_LOSS, null, ['deal' => (int) $latest['deal'], 'who' => wp_get_current_user()->display_name]);

            if (! is_int($cancelled)) {
                $this->notice(false, $cancelled instanceof \WP_Error ? $cancelled->get_error_message() : __('The stock module did not cancel the loss — is Taxmod Stock active?', 'taxebay'));
                wp_safe_redirect(wp_get_referer() ?: ShippingScreen::address());
                exit;
            }
        }

        Settings::saveResends($kept);
        $tracking = (string) ($latest['tracking'] ?? '');
        $sale = $tracking === '' ? null : SaleRecord::lookup();

        if ($sale !== null) {
            $this->keepOnSale($sale->removeTracking($orders[0], $tracking));
        }

        $stage = (string) ($latest['previous_stage'] ?? Stages::SHIPPED);
        Settings::saveStage($orders, in_array($stage, Stages::ALL, true) ? $stage : Stages::SHIPPED, time());
        /* translators: %s: eBay order numbers */
        $this->notice(true, sprintf(__('Resend of %s taken back.', 'taxebay'), implode(', ', $orders)));
        wp_safe_redirect(wp_get_referer() ?: ShippingScreen::address());
        exit;
    }

    private function keepOnSale(true|\WP_Error $written): void
    {
        if ($written instanceof \WP_Error) {
            /* translators: %s: error message */
            $this->notice(false, sprintf(__('The tracking number could not be written to the sale: %s', 'taxebay'), $written->get_error_message()));
        }
    }

    /** Ticked rows move to the tab the bulk action names (ListPage's bulk bar posts the handler as its action). */
    public function handleBulkStage(): void
    {
        $this->guard(ShippingScreen::STAGE);
        $selected = isset($_POST['selected']) ? (array) wp_unslash($_POST['selected']) : [];
        $this->moveTo(
            substr(current_action(), strlen('admin_post_' . ShippingScreen::BULK_TO)),
            self::orderIds(implode(',', array_map(static fn ($one): string => sanitize_text_field((string) $one), $selected)))
        );
    }

    /** A parcel moves one tab on or back (D-985); eBay knows nothing of it, it is his note only. */
    public function handleStage(): void
    {
        $this->guard(ShippingScreen::STAGE);
        $this->moveTo(
            isset($_POST['stage']) ? sanitize_key(wp_unslash($_POST['stage'])) : '',
            self::orderIds(isset($_POST['orders']) ? sanitize_text_field(wp_unslash($_POST['orders'])) : '')
        );
    }

    /** @param list<string> $orders */
    private function moveTo(string $stage, array $orders): void
    {
        if (! in_array($stage, Stages::ALL, true) || $orders === []) {
            $this->notice(false, __('Pick an action and at least one parcel.', 'taxebay'));
        } else {
            if ($stage === Stages::SHIPPED || $stage === Stages::RECEIVED) {
                $orders = $this->onlyLabelled($orders);
            }

            Settings::saveStage($orders, $stage, time());
        }

        wp_safe_redirect(wp_get_referer() ?: ShippingScreen::address());
        exit;
    }

    /**
     * Without an eBay label, eBay learns of the parcel only from «Mark shipped»; a bulk move past it would skip that.
     *
     * @param list<string> $orderIds
     * @return list<string>
     */
    private function onlyLabelled(array $orderIds): array
    {
        try {
            $sales = self::openSales($orderIds);
        } catch (EbayApiException | SecretDoesNotOpen $failure) {
            $this->notice(false, $failure->getMessage());

            return [];
        }

        $stages = Settings::stages();
        $kept = array_values(array_map(static fn (OpenShipment $sale): string => $sale->orderId, array_filter(
            $sales,
            static fn (OpenShipment $sale): bool => $sale->labelled || in_array($stages[$sale->orderId]['stage'] ?? '', [Stages::SHIPPED, Stages::RECEIVED], true)
        )));
        $skipped = array_diff($orderIds, $kept);

        if ($skipped !== []) {
            /* translators: %s: eBay order numbers */
            $this->notice(false, sprintf(__('%s skipped: no eBay label — report the tracking number with «Mark shipped» first.', 'taxebay'), implode(', ', $skipped)));
        }

        return $kept;
    }

    /**
     * The label PDF behind the link in DHL's mail, fetched here because the browser may not read another site's
     * answer. Only that one DHL address is fetched (DhlLabelLink); the PDF is passed through, not stored.
     */
    public function handleLabelPdf(): void
    {
        $this->guard(ShippingScreen::LABEL_PDF);
        $url = isset($_GET['url']) ? esc_url_raw(wp_unslash($_GET['url']), ['https']) : '';

        if (! DhlLabelLink::accepts($url)) {
            self::fail(__('That is not a DHL label link.', 'taxebay'));
        }

        $body = self::labelPdf($url);

        if ($body === null) {
            self::fail(__('DHL did not hand out the label — the link may have expired.', 'taxebay'));
        }

        nocache_headers();
        header('Content-Type: application/pdf');
        header('X-Content-Type-Options: nosniff');
        print $body; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a PDF, not HTML
        exit;
    }

    /**
     * The browser printed a label: tax_mail learns it (and deletes the label 14 days on), and the label text cached
     * here — the recipient's name and address — goes no later than that.
     */
    public function handleLabelPrinted(): void
    {
        $this->guard(ShippingScreen::LABEL_PRINTED);
        $url = isset($_POST['url']) ? esc_url_raw(wp_unslash($_POST['url']), ['https']) : '';

        if (! DhlLabelLink::accepts($url)) {
            self::fail(__('That is not a DHL label link.', 'taxebay'));
        }

        foreach (self::dhlLabels() as $label) {
            if ($label['cart'] !== '' && in_array($url, $label['links'], true)) {
                do_action('taxmail_shipping_label_printed', $label['cart']);
                break;
            }
        }

        $key = self::labelKey($url);
        $lines = get_transient($key);

        if (is_array($lines)) {
            set_transient($key, $lines, self::LABEL_KEEP_AFTER_PRINT_DAYS * DAY_IN_SECONDS);
        }

        status_header(204);
        exit;
    }

    /**
     * The print button found the label field empty (D-1435: a label mail read since the page was built is matched only from
     * the next view on): his click reads the waiting label PDFs now and answers the link of this parcel's label, or ''.
     */
    public function handleLabelMatch(): void
    {
        $this->guard(ShippingScreen::LABEL_MATCH);

        try {
            $sales = self::openSales(self::orderIds(isset($_GET['orders']) ? sanitize_text_field(wp_unslash($_GET['orders'])) : ''));
        } catch (EbayApiException | SecretDoesNotOpen $failure) {
            self::fail($failure->getMessage());
        }

        $labels = self::dhlLabels();
        $missing = [];

        foreach ($labels as $label) {
            $keep = self::labelKeep($label);

            foreach ($label['links'] as $link) {
                if ($keep > 0 && ! is_array(get_transient(self::labelKey($link)))) {
                    $missing[$link] = $keep;
                }
            }
        }

        self::fetchLabels($missing);
        $link = $sales === [] ? '' : (self::labelsByOrder($sales, $labels)[$sales[0]->orderId] ?? '');

        wp_send_json(['link' => $link]);
    }

    /**
     * Seconds a label's text is kept: as long as tax_mail keeps the label.
     *
     * @param array{printed_at: ?int} $label
     */
    private static function labelKeep(array $label): int
    {
        return $label['printed_at'] === null ? self::LABEL_KEEP_DAYS * DAY_IN_SECONDS : $label['printed_at'] + self::LABEL_KEEP_AFTER_PRINT_DAYS * DAY_IN_SECONDS - time();
    }

    private static function labelKey(string $link): string
    {
        return 'taxebay_label_' . md5($link);
    }

    /** The PDF behind a DHL label link, or null when DHL does not hand it out; callers check the link first. */
    private static function labelPdf(string $url): ?string
    {
        $response = wp_remote_get($url, ['timeout' => 20, 'redirection' => 0]);
        $body = is_wp_error($response) ? '' : wp_remote_retrieve_body($response);

        return wp_remote_retrieve_response_code($response) === 200 && str_starts_with($body, '%PDF') ? $body : null;
    }

    /**
     * Which DHL label belongs to which shown parcel, read from the recipient printed on each label. A label's text is
     * kept as long as tax_mail keeps the label — 30 days, or 14 after printing — so each PDF is fetched once.
     *
     * @param list<OpenShipment> $sales
     * @param list<array{cart: string, date: string, links: list<string>, printed_at: ?int}> $labels
     * @return array<string, string> order id → label link
     */
    private static function labelsByOrder(array $sales, array $labels): array
    {
        $parcels = array_values(array_filter(Parcels::of($sales), static fn (array $parcel): bool => $parcel[0]->labelled));

        if ($parcels === [] || $labels === []) {
            return [];
        }

        $byOrder = [];
        $missing = [];

        foreach ($labels as $label) {
            $keep = self::labelKeep($label);

            foreach ($label['links'] as $link) {
                $key = self::labelKey($link);

                if ($keep <= 0) {
                    delete_transient($key);
                    continue;
                }

                $lines = get_transient($key);

                if (! is_array($lines)) {
                    // D-1435: the PDF is fetched in the background; the label matches from the next view on.
                    $missing[$link] = $keep;
                    continue;
                }

                foreach ($parcels as $parcel) {
                    if (LabelMatch::fits(array_map('strval', $lines), $parcel)) {
                        foreach ($parcel as $sale) {
                            $byOrder[$sale->orderId] ??= $link;
                        }
                    }
                }
            }
        }

        if ($missing !== [] && wp_next_scheduled(self::LABELS_HOOK) === false) {
            wp_schedule_single_event(time(), self::LABELS_HOOK, [$missing]);
        }

        return $byOrder;
    }

    /**
     * WP-Cron (D-1435): reads the label PDFs the page found missing, LABEL_FETCHES_PER_RUN at a time, the rest in the next run.
     *
     * @param mixed $missing link → seconds to keep the text; `mixed`: what WP-Cron hands back
     */
    public static function fetchLabels(mixed $missing): void
    {
        $missing = is_array($missing) ? $missing : [];
        $fetched = 0;

        foreach ($missing as $link => $keep) {
            if (! is_string($link) || ! DhlLabelLink::accepts($link) || is_array(get_transient(self::labelKey($link)))) {
                unset($missing[$link]);
                continue;
            }

            if (++$fetched > self::LABEL_FETCHES_PER_RUN) {
                break;
            }

            $pdf = self::labelPdf($link);
            $keep = max(1, (int) $keep);
            set_transient(self::labelKey($link), $pdf === null ? [] : self::labelLines($pdf), $pdf === null ? min(HOUR_IN_SECONDS, $keep) : $keep);
            unset($missing[$link]);
        }

        if ($missing !== []) {
            wp_schedule_single_event(time() + MINUTE_IN_SECONDS, self::LABELS_HOOK, [$missing]);
        }
    }

    /**
     * D-1511: the label's printed text comes from the label module, the one reader of postage PDFs; without it no label matches.
     *
     * @return list<string>
     */
    private static function labelLines(string $pdf): array
    {
        return array_values(array_map('strval', (array) apply_filters('taxmod_label_pdf_text', [], $pdf)));
    }

    public function handleInsert(): void
    {
        $this->guard(ShippingScreen::INSERT);

        try {
            $sales = self::openSales(self::orderIds(isset($_GET['orders']) ? sanitize_text_field(wp_unslash($_GET['orders'])) : ''));
        } catch (EbayApiException | SecretDoesNotOpen $failure) {
            self::fail($failure->getMessage());
        }

        if ($sales === []) {
            self::fail(__('Order not open any more.', 'taxebay'));
        }

        $typed = isset($_GET['github']) ? esc_url_raw(trim((string) wp_unslash($_GET['github'])), ['https']) : '';
        // D-1690: a QR code per item's instructions, found by the sales module; a typed address replaces them.
        $guides = InsertGuides::of(ShippingScreen::guidesOf(array_map(static fn (OpenShipment $sale): string => $sale->orderId, $sales)), $typed);

        // D-1595: the parts for the picture the print service prints; the page below stays the browser's print.
        if (isset($_GET['as']) && sanitize_key(wp_unslash($_GET['as'])) === 'picture') {
            wp_send_json((new ShippingScreen())->insertParts($sales, Settings::insertFormat(), self::seller(), $guides));
        }

        nocache_headers();
        header('Content-Type: text/html; charset=utf-8');
        print (new ShippingScreen())->insert($sales, Settings::insertFormat(), self::seller(), $guides);
        exit;
    }

    /** @return list<string> */
    private static function orderIds(string $list): array
    {
        return array_values(array_filter(array_map('trim', explode(',', $list)), static fn (string $id): bool => $id !== ''));
    }

    /**
     * The open sales among these ids; one read for all (CD-7).
     *
     * @param list<string> $orderIds
     * @return list<OpenShipment>
     */
    private static function openSales(array $orderIds): array
    {
        return array_values(array_filter(self::openList(), static fn (OpenShipment $sale): bool => in_array($sale->orderId, $orderIds, true)));
    }

    /**
     * eBay's open sales, kept OPEN_LIST_SECONDS (D-1435): the page and the click after it ask eBay once. A change of the
     * resends asks anew, and so does every act that changes eBay's side.
     *
     * @return list<OpenShipment>
     */
    private static function openList(?string $token = null): array
    {
        $resends = array_keys(Settings::resends());
        $for = md5(implode(',', $resends));
        $kept = get_transient(self::OPEN_LIST);

        if (is_array($kept) && ($kept['for'] ?? '') === $for && is_array($kept['sales'] ?? null)) {
            return array_values(array_filter($kept['sales'], static fn (mixed $sale): bool => $sale instanceof OpenShipment));
        }

        $sales = self::shippingClient()->open($token ?? self::accessToken(), self::labelledSince(), $resends);
        set_transient(self::OPEN_LIST, ['for' => $for, 'sales' => $sales], self::OPEN_LIST_SECONDS);
        self::keepServices($sales);

        return $sales;
    }

    /** 2.0 G4: the service code of an order read before, '' when none was. */
    public static function orderService(string $orderId): string
    {
        $kept = get_option(self::ORDER_SERVICES, []);

        return is_array($kept) && is_string($kept[$orderId] ?? null) ? $kept[$orderId] : '';
    }

    /**
     * 2.0 G4: the open sales' service codes into the kept map — written only when one is new or changed, the newest
     * ORDER_SERVICES_KEPT kept, never autoloaded.
     *
     * @param list<OpenShipment> $sales
     */
    public static function keepServices(array $sales): void
    {
        $kept = get_option(self::ORDER_SERVICES, []);
        $kept = is_array($kept) ? $kept : [];
        $new  = $kept;

        foreach ($sales as $sale) {
            if ($sale->orderId !== '' && $sale->service !== '' && ($new[$sale->orderId] ?? '') !== $sale->service) {
                unset($new[$sale->orderId]);
                $new[$sale->orderId] = $sale->service;
            }
        }

        if ($new !== $kept) {
            update_option(self::ORDER_SERVICES, array_slice($new, -self::ORDER_SERVICES_KEPT, null, true), false);
        }
    }

    private static function forgetOpenList(): void
    {
        delete_transient(self::OPEN_LIST);
    }

    /**
     * @param list<OpenShipment> $sales
     * @param array<string, array<string, mixed>> $carrier
     */
    private static function lastCarrierWord(array $sales, array &$carrier): void
    {
        foreach ($sales as $sale) {
            $number = trim(explode(',', $sale->tracking)[0]);
            $word = $number === '' ? null : self::tracking($number, false);

            if (is_array($word) && isset($word['stage'])) {
                $carrier[$sale->orderId] = $word;
            }
        }
    }

    /**
     * What a carrier module says about a tracking number, with `carrier` set to the one that knows it: DHL first, GLS
     * when DHL has nothing (D-1132). A refresh asks only the carrier that already knows the number (D-1435), so no daily
     * calls are spent on the other. Without the GLS module, GLS's filter answers null and this is DHL alone.
     *
     * @return array<string, mixed>|null `mixed`: the carrier module's array
     */
    private static function tracking(string $number, bool $refresh): ?array
    {
        $stored = self::carrierAnswer('taxmod_gls_tracking', $number, false, 'GLS');

        if ($refresh && $stored !== null && ($stored['known'] ?? true) !== false) {
            return self::carrierAnswer('taxmod_gls_tracking', $number, true, 'GLS');
        }

        // D-1435: the carrier that knows the number is its stored answer; a number DHL knows never costs a GLS call.
        $storedDhl = $refresh ? self::carrierAnswer('taxmod_dhl_tracking', $number, false, 'DHL') : null;

        if ($storedDhl !== null && ($storedDhl['known'] ?? true) !== false) {
            return self::carrierAnswer('taxmod_dhl_tracking', $number, true, 'DHL') ?? $storedDhl;
        }

        $dhl = self::carrierAnswer('taxmod_dhl_tracking', $number, $refresh, 'DHL');

        if ($dhl !== null && ($dhl['known'] ?? true) !== false) {
            return $dhl;
        }

        $gls = $refresh ? self::carrierAnswer('taxmod_gls_tracking', $number, true, 'GLS') : $stored;

        return $gls !== null && ($gls['known'] ?? true) !== false ? $gls : $dhl;
    }

    /** @return array<string, mixed>|null `mixed`: the carrier module's array */
    private static function carrierAnswer(string $filter, string $number, bool $refresh, string $carrier): ?array
    {
        $word = $refresh ? apply_filters($filter, null, $number, 'refresh') : apply_filters($filter, null, $number);

        return is_array($word) && isset($word['stage']) ? ['carrier' => $carrier] + $word : null;
    }

    /**
     * Asks eBay for open buyer inquiries and cases on the refreshed orders and keeps the answer for the page.
     *
     * @param list<string> $orderIds
     */
    private function refreshDisputes(array $orderIds): void
    {
        if ($orderIds === []) {
            return;
        }

        $found = [];
        $unread = 0;

        try {
            $token = self::accessToken();
            $client = self::shippingClient();

            foreach ($orderIds as $orderId) {
                $open = $client->disputes($token, $orderId);

                if ($open === null) {
                    ++$unread;
                } else {
                    $found[$orderId] = $open;
                }
            }
        } catch (EbayApiException | SecretDoesNotOpen $failure) {
            $this->notice(false, __('eBay buyer inquiries could not be read:', 'taxebay') . ' ' . $failure->getMessage());
        }

        Settings::saveDisputes($found, time());

        if ($unread > 0) {
            $this->notice(false, sprintf(
                /* translators: %d: number of orders */
                _n('eBay did not answer about inquiries for %d order; the last state stays.', 'eBay did not answer about inquiries for %d orders; the last state stays.', $unread, 'taxebay'),
                $unread
            ));
        }
    }

    /**
     * The scheduled check of the inbox fetch: open buyer inquiries and cases of the parcels in «shipped», each at most
     * every DISPUTE_CHECK_SECONDS, so the page has them without a click (his expectation, 2026-10-27). Never throws —
     * the purchases and sales of the same run must not fail over it.
     */
    public static function checkDisputes(string $token): void
    {
        try {
            $client = self::shippingClient();
            $stages = Settings::stages();
            $noted = Settings::disputes();
            $found = [];

            foreach (Parcels::of(self::openList($token)) as $parcel) {
                if (Stages::of($parcel, $stages, time()) !== Stages::SHIPPED) {
                    continue;
                }

                foreach ($parcel as $sale) {
                    if ((int) ($noted[$sale->orderId]['at'] ?? 0) > time() - self::DISPUTE_CHECK_SECONDS) {
                        continue;
                    }

                    $open = $client->disputes($token, $sale->orderId);

                    if ($open !== null) {
                        $found[$sale->orderId] = $open;
                    }
                }
            }

            Settings::saveDisputes($found, time());
        } catch (EbayApiException) {
            return;
        }
    }

    /**
     * «Refresh» (D-1435): the parcels go into a queue that WP-Cron works off, so the page does not wait on DHL's five
     * seconds per call. Only «packed» and «shipped» ask the carrier (his rule, 2026-10-27).
     */
    public function handleDhlRefresh(): void
    {
        $this->guard(ShippingScreen::DHL_REFRESH);
        $tab = isset($_GET['tab']) ? sanitize_key(wp_unslash($_GET['tab'])) : '';
        $list = isset($_GET['parcels']) ? sanitize_text_field(wp_unslash($_GET['parcels'])) : '';
        $queue = get_option(self::REFRESH_QUEUE, []);
        $queue = is_array($queue) ? $queue : [];
        $parcels = is_array($queue['parcels'] ?? null) ? $queue['parcels'] : [];

        foreach (array_slice(explode(';', $list), 0, ShippingScreen::REFRESH_AT_ONCE) as $parcel) {
            if (preg_match('/^([0-9A-Za-z-]+(?:,[0-9A-Za-z-]+)*):([0-9A-Za-z]{6,40})$/', $parcel, $parts) === 1) {
                $parcels[$parts[2]] = ['orders' => explode(',', $parts[1]), 'tab' => $tab];
            }
        }

        update_option(self::REFRESH_QUEUE, ['user' => get_current_user_id(), 'parcels' => $parcels], false);

        if ($parcels !== [] && wp_next_scheduled(self::REFRESH_HOOK) === false) {
            wp_schedule_single_event(time(), self::REFRESH_HOOK);
        }

        $this->notice(true, __('Refresh is queued and runs in the background; the result shows here on the next page view.', 'taxebay'));

        $open = isset($_GET[ShippingScreen::OPEN_HISTORY]) ? sanitize_text_field(wp_unslash($_GET[ShippingScreen::OPEN_HISTORY])) : '';
        $back = remove_query_arg(ShippingScreen::OPEN_HISTORY, wp_get_referer() ?: ShippingScreen::address());
        wp_safe_redirect($open === '' ? $back : add_query_arg(ShippingScreen::OPEN_HISTORY, rawurlencode($open), $back));
        exit;
    }

    /**
     * WP-Cron (D-1435): asks the carriers for the queued parcels and moves them on — a scan takes «packed» to «shipped»,
     * delivery takes «shipped» to «received». Answers that still hold are not asked again (the carrier modules decide).
     * The messages go to the person who clicked.
     */
    public function runRefresh(): void
    {
        $queue = get_option(self::REFRESH_QUEUE, []);
        delete_option(self::REFRESH_QUEUE);
        $parcels = is_array($queue) && is_array($queue['parcels'] ?? null) ? $queue['parcels'] : [];

        if ($parcels === []) {
            return;
        }

        wp_set_current_user((int) ($queue['user'] ?? 0));
        $stages = Settings::stages();
        $failed = [];
        $asked = [];

        foreach ($parcels as $number => $parcel) {
            $orders = array_values(array_filter(array_map('strval', (array) ($parcel['orders'] ?? []))));
            array_push($asked, ...$orders);
            $word = self::tracking((string) $number, true);

            if (! is_array($word) || ! isset($word['stage'])) {
                $failed[] = (string) $number;

                continue;
            }

            foreach ($orders as $orderId) {
                $current = $stages[$orderId]['stage'] ?? (string) ($parcel['tab'] ?? '');

                if (! in_array($current, [Stages::PACKED, Stages::SHIPPED], true)) {
                    continue;
                }

                $target = Stages::afterCarrier($current, (string) $word['stage']);

                if ($target !== null) {
                    Settings::saveStage([$orderId], $target, time());
                }
            }
        }

        $this->refreshDisputes($asked);

        $answered = count($parcels) - count($failed);

        if ($answered > 0) {
            $this->notice(true, sprintf(
                /* translators: %d: number of parcels */
                _n('Tracking status refreshed for %d parcel.', 'Tracking status refreshed for %d parcels.', $answered, 'taxebay'),
                $answered
            ));
        }

        // No answer keeps the last one; say so instead of leaving him to wonder (2026-10-27).
        if ($failed !== []) {
            $this->notice(false, sprintf(
                /* translators: %s: tracking numbers */
                __('DHL gave no answer for %s (no key, daily budget used up or a DHL error); the last state stays.', 'taxebay'),
                implode(', ', $failed)
            ));
        }
    }

    /** Orders eBay counts as shipped stay readable as long as his stage notes last (D-985). */
    private static function labelledSince(): string
    {
        return gmdate('Y-m-d\\TH:i:s.000\\Z', time() - Settings::STAGE_DAYS * DAY_IN_SECONDS);
    }

    /**
     * All sales for the tab counts; tracking numbers only for the parcels of the tab he looks at — one call each.
     *
     * @param array<string, array{stage: string, at: int}> $stages updated where the carrier moved a parcel on
     * @param array<string, array<string, mixed>> $carrier order id → the DHL module's word on it; `mixed` is its array
     * @param array<string, list<array{kind: string, id: string, status: string, respond_by: string}>> $disputes order id → open inquiries and cases
     * @return list<OpenShipment>
     */
    private static function shownWithTracking(string $token, string $tab, array &$stages, ParcelList $list, array &$carrier, array &$disputes = []): array
    {
        $client = self::shippingClient();
        $resends = Settings::resends();
        $open = self::openList();
        $shown = [];
        $inTab = array_values(array_filter(Parcels::of($open), static fn (array $parcel): bool => Stages::of($parcel, $stages, time()) === $tab));

        // The search reads tracking numbers too, so filters other than the search decide which parcels get them.
        foreach ((new ParcelList('', $list->label, $list->paid))->apply($inTab) as $parcel) {
            foreach ($parcel as $sale) {
                $shown[$sale->orderId] = true;
            }
        }

        // A tracking number does not change once the label is bought: eBay is asked only for those not known yet.
        $known = Settings::trackingNumbers();
        $toShow = array_values(array_filter($open, static fn (OpenShipment $sale): bool => isset($shown[$sale->orderId])));
        $tracked = array_merge(
            array_map(static fn (OpenShipment $sale): OpenShipment => $sale->withTracking($known[$sale->orderId]), array_values(array_filter($toShow, static fn (OpenShipment $sale): bool => $sale->labelled && ($known[$sale->orderId] ?? '') !== ''))),
            $client->tracked($token, array_values(array_filter($toShow, static fn (OpenShipment $sale): bool => ! $sale->labelled || ($known[$sale->orderId] ?? '') === '')))
        );
        Settings::saveTrackingNumbers(array_filter(array_combine(
            array_map(static fn (OpenShipment $sale): string => $sale->orderId, $tracked),
            array_map(static fn (OpenShipment $sale): string => $sale->tracking, $tracked)
        ) ?: [], static fn (string $number): bool => $number !== ''), time());
        // D-1168: a parcel sent again is followed by its new number, which eBay may never learn.
        $tracked = array_map(static fn (OpenShipment $sale): OpenShipment => ($new = Resends::trackingOf($resends, [$sale->orderId])) === '' ? $sale : $sale->withTracking($new), $tracked);
        $byId = array_combine(array_map(static fn (OpenShipment $sale): string => $sale->orderId, $tracked), $tracked);
        // Only what DHL said last; asking anew is a click away (his wish, 2026-10-27), so the page loads fast.
        self::lastCarrierWord($tracked, $carrier);

        // What eBay said at the last refresh; asking anew is the refresh's job (his rule, 2026-10-27).
        $stored = Settings::disputes();

        foreach ($tracked as $sale) {
            if (($stored[$sale->orderId]['open'] ?? []) !== []) {
                $disputes[$sale->orderId] = $stored[$sale->orderId]['open'];
            }
        }

        return array_map(static fn (OpenShipment $sale): OpenShipment => $byId[$sale->orderId] ?? $sale, $open);
    }

    private static function shippingClient(): ShippingClient
    {
        return new ShippingClient((Settings::appKeys() ?? throw new EbayApiException(__('The app keys are missing.', 'taxebay')))->environment, ApiTransport::budgeted());
    }

    /** INF-074: the access token for {@see Listings}, the same as every other call of the module. */
    public static function listingToken(): string
    {
        return self::accessToken();
    }

    private static function accessToken(): string
    {
        $keys = Settings::appKeys() ?? throw new EbayApiException(__('The app keys are missing.', 'taxebay'));
        $connection = Settings::connection() ?? throw new EbayApiException(__('Not connected to eBay yet.', 'taxebay'));

        $kept = get_transient(Settings::ACCESS_TOKEN);

        // Sealed like every secret of the module (D-951); kept for its own lifetime less a margin, so a page view
        // does not start with a call to eBay.
        if (is_string($kept) && $kept !== '') {
            try {
                return Settings::vault()->open($kept);
            } catch (SecretDoesNotOpen) {
                delete_transient(Settings::ACCESS_TOKEN);
            }
        }

        $tokens = (new TokenClient($keys, ApiTransport::budgeted()))->refresh(Settings::vault()->open($connection['refresh']), time(), $connection['scopes'] ?? null);
        $lifetime = $tokens->accessExpiresAt - time() - 300;

        if ($lifetime > 0) {
            set_transient(Settings::ACCESS_TOKEN, Settings::vault()->seal($tokens->accessToken), $lifetime);
        }

        return $tokens->accessToken;
    }

    /** The fallback page's own form; the tab saves through the modeller. */
    public function handleSaveKeys(): void
    {
        $this->guard('taxebay_save_keys');
        $this->notice(true, self::saveKeys(wp_unslash($_POST)) ? __('Keys saved.', 'taxebay') : __('Saved, but the keys are incomplete.', 'taxebay'));
        $this->back();
    }

    /**
     * Validates and sanitizes the key fields; capability and nonce are checked by the caller.
     *
     * @param array<string, mixed> $post already unslashed
     * @return bool whether the keys are complete now
     */
    private static function saveKeys(array $post): bool
    {
        $field = static fn (string $name): string => is_string($post[$name] ?? null) ? trim(sanitize_text_field($post[$name])) : '';
        if (is_array($post['taxebay_listing'] ?? null)) {
            $l    = array_map(static fn (mixed $v): string => is_string($v) ? trim(sanitize_text_field($v)) : '', $post['taxebay_listing']);
            $trim = static fn (string $v): string => trim(str_replace("\u{00A0}", ' ', $v));
            Settings::saveListing([
                'postal_code' => $trim($l['postal_code'] ?? ''),
                'city'        => $trim($l['city'] ?? ''),
                'fulfillment' => $trim($l['fulfillment'] ?? ''),
                'payment'     => $trim($l['payment'] ?? ''),
                'return'      => $trim($l['return'] ?? ''),
                'limit'       => max(1, (int) $trim($l['limit'] ?? '')),
            ]);
        }

        if (isset($post['taxebay_insert_format'])) {
            Settings::saveInsertFormat(sanitize_key($field('taxebay_insert_format')));
        }

        // Under the shared layout the modeller stores the interval; an absent field must not switch fetching off.
        if (isset($post['taxebay_schedule'])) {
            Settings::saveSchedule(sanitize_key($field('taxebay_schedule')));
        }

        if (Settings::keysFromConstants() !== null) {
            return true;
        }

        // The flag field always sends «0» beside the box (InputKind::Flag), so only «1» means sandbox.
        Settings::saveKeys($field('taxebay_client_id'), $field('taxebay_client_secret'), $field('taxebay_runame'), $field('taxebay_sandbox') === '1');

        return Settings::appKeys() !== null;
    }

    /** Forgets the token here; the consent at eBay stays until he revokes it in his eBay account. */
    public function handleDisconnect(): void
    {
        $this->guard('taxebay_disconnect');
        Settings::forget();
        self::forgetOpenList();
        $this->notice(true, __('Disconnected. To revoke the consent at eBay as well, remove the app in your eBay account settings.', 'taxebay'));
        $this->back();
    }

    /** CD-5, in this order: capability, then nonce. */
    /**
     * No act ends on an empty page (D-1254): the modeller's `ListPage::act` catches the failure, logs it and shows it on the
     * page the button sat on. An older modeller gets the same from here.
     */
    private function safely(\Closure $handler): \Closure
    {
        return function () use ($handler): void {
            if (method_exists(\Taxmod\WordPress\Admin\ListPage::class, 'act')) {
                \Taxmod\WordPress\Admin\ListPage::act(static function () use ($handler): string {
                    $handler();

                    return '';
                });
            }

            try {
                $handler();
            } catch (\Throwable $failure) {
                error_log('taxebay: ' . $failure::class . ': ' . $failure->getMessage() . ' @ ' . $failure->getFile() . ':' . $failure->getLine());
                self::fail($failure->getMessage());
            }
        };
    }

    /** A refusal with its message and the way back (D-1254), never a bare `wp_die()`. */
    private static function fail(string $message): never
    {
        if (method_exists(\Taxmod\WordPress\Admin\ListPage::class, 'fail')) {
            \Taxmod\WordPress\Admin\ListPage::fail($message);
        }

        $back = (string) wp_get_referer();
        wp_die(esc_html($message), esc_html__('eBay', 'taxebay'), ['response' => 200, 'link_url' => esc_url($back !== '' ? $back : ShippingScreen::address()), 'link_text' => esc_html__('Back', 'taxebay')]);
    }

    private function guard(string $action): void
    {
        $shipping = in_array($action, self::SHIPPING_ACTS, true);

        if (! current_user_can($shipping ? self::SHIP_RIGHT : self::CAPABILITY)) {
            self::fail($shipping ? __('You may not ship eBay orders.', 'taxebay') : __('You may not change the eBay connection.', 'taxebay'));
        }

        if (method_exists(\Taxmod\WordPress\Admin\ListPage::class, 'nonce')) {
            \Taxmod\WordPress\Admin\ListPage::nonce($action);

            return;
        }

        $nonce = isset($_REQUEST['_wpnonce']) ? sanitize_text_field(wp_unslash($_REQUEST['_wpnonce'])) : '';

        if (! wp_verify_nonce($nonce, $action)) {
            self::fail(__('The page was open too long — reload it and try again.', 'taxebay'));
        }
    }

    private function keysOrBack(string $action): AppKeys
    {
        $this->guard($action);
        $keys = Settings::appKeys();

        if ($keys === null) {
            $this->notice(false, __('The app keys are missing — enter and save them first, or define them in wp-config.php.', 'taxebay'));
            $this->back();
        }

        return $keys;
    }

    private function back(): never
    {
        wp_safe_redirect(self::settingsUrl());
        exit;
    }

    private function notice(bool $ok, string $text): void
    {
        $key = self::NOTICES . get_current_user_id();
        $notices = get_transient($key);
        $notices = is_array($notices) ? $notices : [];
        $notices[] = ['ok' => $ok, 'text' => $text];
        set_transient($key, $notices, 10 * MINUTE_IN_SECONDS);
    }

    /** @return list<array{ok: bool, text: string}> */
    private function takeNotices(): array
    {
        $key = self::NOTICES . get_current_user_id();
        $notices = get_transient($key);
        delete_transient($key);

        return is_array($notices)
            ? array_values(array_map(static fn (mixed $n): array => ['ok' => (bool) ($n['ok'] ?? false), 'text' => (string) ($n['text'] ?? '')], $notices))
            : [];
    }
}
