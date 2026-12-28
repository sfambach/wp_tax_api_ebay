<?php declare(strict_types=1);

namespace TaxEbay\WordPress;

use Taxmod\WordPress\Admin\Bar;
use Taxmod\WordPress\Admin\Screen;
use Taxmod\WordPress\Admin\StatusBar;
use Taxmod\WordPress\Admin\Table;
use Taxmod\Core\Description\InputKind;
use Taxmod\WordPress\Draw\SelectMarkup;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;
use Taxmod\WordPress\Admin\Link;
use Taxmod\WordPress\Admin\ListPage;
use TaxEbay\Core\Shipping\InsertGuides;
use TaxEbay\Core\Shipping\Notes;
use TaxEbay\Core\Shipping\OpenShipment;
use TaxEbay\Core\Shipping\ParcelList;
use TaxEbay\Core\Shipping\Parcels;
use TaxEbay\Core\Shipping\Resends;
use TaxEbay\Core\Shipping\ShippingClient;
use TaxEbay\Core\Shipping\Stages;

/**
 * The page «Shipping» (D-976): his eBay sales not shipped yet, read live from eBay on every view. Per sale: print
 * the insert for the parcel, report tracking number and carrier to eBay.
 *
 * @see https://github.com/sfambach/wp-taxonomy-modeler/blob/main/docs/pakete/ebay/verkauf.md §6
 */
final class ShippingScreen
{
    /** @var array<string, list<array<string, mixed>>> */
    private array $resends = [];

    private bool $stockLots = false;

    /** @var array<string, array{text: string, at: int, who: string}> order id → his note on the parcel */
    private array $notes = [];

    /** @var array<string, list<array{item: string, addresses: list<string>}>> D-1690: order id → its items' instructions */
    private array $guides = [];

    public const PAGE = 'taxebay-shipping';
    /** Stefan 21.12. «Das Menü ist nicht da»: the stock module frames module pages here, with the Logistik navigation (D-1053). */
    private const FRAME = 'taxmod-lager-modul';
    public const SHIP = 'taxebay_ship';
    public const INSERT = 'taxebay_insert';

    /** D-1690: the sales module's answer where a sold item's instructions live (wp_tax_log_sales ≥ 0.0.25). */
    public const INSTRUCTIONS = 'taxmod_sales_instructions';
    public const STAGE = 'taxebay_stage';
    public const LABEL_PDF = 'taxebay_label_pdf';
    public const LABEL_PRINTED = 'taxebay_label_printed';
    public const LABEL_MATCH = 'taxebay_label_match';

    /** A parcel this long in «shipped» without arriving is worth asking after. */
    private const OVERDUE_DAYS = 7;

    private const BULK_FORM = 'taxebay-bulk';
    private const SEARCH_FORM = 'taxebay-search';

    /** Bulk moves post to `admin_post_<this><stage>`; ListPage's bulk bar names the handler in its action field. */
    public const BULK_TO = 'taxebay_to_';
    public const DHL_REFRESH = 'taxebay_dhl_refresh';
    /** DHL answers one call every five seconds; ten keep a click under a minute (wp_tax_api_dhl 0.0.10). */
    public const REFRESH_AT_ONCE = 10;
    /** Query argument naming the parcel whose history opens after a refresh. */
    public const OPEN_HISTORY = 'taxebay_open';
    /** D-1168: send a parcel a second time, enter the new parcel's number, take the resend back. */
    public const RESEND = 'taxebay_resend';
    public const RESEND_TRACKING = 'taxebay_resend_tracking';
    public const RESEND_UNDO = 'taxebay_resend_undo';
    /** Live checks 50/52: the stock lots of «Send again» come when the dialog opens — the stock module reads its whole book for them. */
    public const LOSS_LOTS = 'taxebay_loss_lots';
    /** Stefan 2026-12-21 «notiz hinzufügen»: his own note on a parcel, shown in the row. */
    public const NOTE = 'taxebay_note';

    /**
     * D-1373, G16, D-1665: the page kind «Liste» — the stage views at the top, then the one list with its head «eBay shipping (n)»
     * (D-1526), its bar and its table. Without a list (eBay did not answer) the reason stands at the top instead.
     *
     * @param array{count: int, notice: string, bar: string, table: string}|null $list `notice`, `bar`, `table` escaped HTML
     */
    private static function framed(string $top, ?array $list = null): string
    {
        return Screen::list(__('eBay shipping', 'taxebay'), $list === null ? [] : [['kinds' => __('eBay shipping', 'taxebay')] + $list], $top, Plugin::VERSION, 'eBay');
    }

    /** RW2 (2.0): the tab «Alle», every parcel whatever its stage. */
    public const ALL_TAB = 'all';

    /**
     * The shipping list in the modeller's shared list page (D-989): tabs by stage (D-985), search and filters, rows with
     * their buttons on the right and the details below.
     *
     * @param list<OpenShipment>|string $open the sales, or why they could not be read
     * @param list<array{ok: bool, text: string}> $notices
     * @param array<string, array{stage: string, at: int}> $stages his stage notes (D-985)
     * @param list<array{cart: string, date: string, links: list<string>}> $dhlLabels label links tax_mail found in DHL's mails, newest first
     * @param array<string, array<string, mixed>> $carrier order id → what the DHL module says; `mixed`: its array
     * @param array<string, string> $labelLinks order id → the DHL label link whose recipient is this parcel's
     * @param array<string, list<array{kind: string, id: string, status: string, respond_by: string}>> $disputes order id → open inquiries and cases
     * @param array<string, list<array<string, mixed>>> $resends order id → its resends (D-1168); `mixed`: Resends' note
     * @param bool $stockLots whether the stock module offers lots the goods of a resend can leave; the dialog fetches them when it opens
     * @param array<string, array{text: string, at: int, who: string}> $notes order id → his note on the parcel
     */
    public function page(array|string $open, array $notices, string $seller, array $stages, string $tab, int $now, ParcelList $list = new ParcelList(), array $dhlLabels = [], array $carrier = [], array $labelLinks = [], array $disputes = [], array $resends = [], bool $stockLots = false, array $notes = []): string
    {
        $this->resends = $resends;
        $this->stockLots = $stockLots;
        $this->notes = $notes;

        // RW2 (2.0): «Alle» beside the stages — every parcel once, each row with its own stage's acts.
        $tab = in_array($tab, Stages::ALL, true) || $tab === self::ALL_TAB ? $tab : Stages::OPEN;
        $html = '';

        foreach ($notices as $notice) {
            $html .= '<div class="notice ' . ($notice['ok'] ? 'notice-success' : 'notice-error') . ' inline"><p>' . esc_html($notice['text']) . '</p></div>';
        }

        if (Settings::needsReconnect()) {
            $html .= '<div class="notice notice-warning inline"><p>' . esc_html__('Reporting a shipment needs a new consent: press «Connect again» in the eBay tab.', 'taxebay')
                // Design-Crawl 09.12.: the access data live in the configuration (area «Modeller», D-1682); the link says it leaves the tab.
                . ' ' . (class_exists(\Taxmod\WordPress\Admin\Link::class) ? \Taxmod\WordPress\Admin\Link::to(Plugin::settingsUrl(), __('eBay tab', 'taxebay')) : '<a href="' . esc_url(Plugin::settingsUrl()) . '">' . esc_html__('eBay tab', 'taxebay') . '</a>') . '</p></div>';
        }

        if (is_string($open)) {
            return self::framed($html . '<p>' . esc_html($open) . '</p>');
        }

        $byStage = array_fill_keys(Stages::ALL, []);
        $stageOf = [];

        foreach (Parcels::of($open) as $parcel) {
            $stage                          = Stages::of($parcel, $stages, $now);
            $byStage[$stage][]              = $parcel;
            $stageOf[$parcel[0]->orderId]   = $stage;
        }

        $tabs = [];
        $bulk = [];

        foreach (Stages::ALL as $stage) {
            $tabs[] = [$stage, self::stageName($stage), count($list->apply($byStage[$stage]))];

            if ($stage !== $tab) {
                /* translators: %s: name of a tab */
                $bulk[self::BULK_TO . $stage] = sprintf(__('Move to «%s»', 'taxebay'), self::stageName($stage));
            }
        }

        $everything = array_merge([], ...array_values($byStage));
        $tabs[]     = [self::ALL_TAB, __('All', 'taxebay'), count($list->apply($everything))];
        $shown      = $list->apply($tab === self::ALL_TAB ? $everything : $byStage[$tab]);
        $this->guides = in_array($tab, [Stages::OPEN, Stages::PACKED], true)
            ? self::guidesOf(array_merge([], ...array_map(static fn (array $parcel): array => array_map(static fn (OpenShipment $sale): string => $sale->orderId, $parcel), $shown)))
            : [];
        // D-1462/D-1500: search, filters and «refresh» stand in the list's one bar; D-1526: the count in the list's head.
        $views = StatusBar::views($tabs, $tab, static fn (string $stage): string => self::url($list, ['tab' => $stage]));
        $bar   = Bar::bulk(
            self::BULK_FORM,
            self::STAGE,
            $bulk,
            '',
            ListPage::filters(self::SEARCH_FORM, [
                ['label', ['' => __('All labels', 'taxebay'), ParcelList::LABEL_EBAY => __('eBay label', 'taxebay'), ParcelList::LABEL_OWN => __('Own label', 'taxebay')], $list->label, __('Label', 'taxebay')],
                ['paid', ['' => __('Paid and unpaid', 'taxebay'), ParcelList::PAID => __('Paid', 'taxebay'), ParcelList::UNPAID => __('Not paid yet', 'taxebay')], $list->paid, __('Payment', 'taxebay')],
            ]) . self::refreshAll($shown, $tab, $carrier),
            search: ListPage::searchBox(self::SEARCH_FORM, $list->search, __('Order, buyer, item, tracking…', 'taxebay'), array_filter(self::where() + ['tab' => $tab, 'orderby' => $list->orderBy === 'date' ? '' : $list->orderBy, 'order' => $list->descending ? 'desc' : '']), __('Search parcels', 'taxebay'))
        );

        $rows = '';

        foreach ($shown as $parcel) {
            $rows .= $this->row($parcel, $seller, $tab === self::ALL_TAB ? ($stageOf[$parcel[0]->orderId] ?? Stages::OPEN) : $tab, $stages, $now, $carrier[$parcel[0]->orderId] ?? null, $labelLinks[$parcel[0]->orderId] ?? '', array_merge(...array_map(static fn (OpenShipment $sale): array => $disputes[$sale->orderId] ?? [], $parcel)));
        }

        if ($rows === '') {
            $rows = '<tr class="no-items"><td class="colspanchange" colspan="7">' . esc_html__('Nothing here.', 'taxebay') . '</td></tr>';
        }

        return self::framed($views, [
            'count'  => count($shown),
            'notice' => $html,
            'bar'    => $bar,
            'table'  => Table::list([
                self::column($list, 'date', __('Order', 'taxebay'), '12em'),
                self::column($list, 'buyer', __('Buyer', 'taxebay'), '13em'),
                [__('Items', 'taxebay')],
                self::column($list, 'total', __('Total', 'taxebay'), '7em'),
                [__('Tracking number', 'taxebay'), '12em'],
            ], $rows) . self::dhlChoices($dhlLabels),
        ]);
    }

    /** @return array{0: string, 1: string, 2: string, 3: string} a sortable column for Table::list() */
    private static function column(ParcelList $list, string $key, string $label, string $width): array
    {
        $current = $list->orderBy === $key;

        return [$label, $width, self::url($list, ['orderby' => $key === 'date' ? '' : $key, 'order' => $current && ! $list->descending ? 'desc' : '']), $current ? ($list->descending ? 'desc' : 'asc') : ''];
    }

    /**
     * The links tax_mail read from DHL's mails, offered in every label field when no label matched.
     *
     * @param list<array{cart: string, date: string, links: list<string>}> $dhlLabels
     */
    private static function dhlChoices(array $dhlLabels): string
    {
        $options = '';

        foreach ($dhlLabels as $label) {
            $at = strtotime($label['date']);

            foreach ($label['links'] as $number => $link) {
                $options .= '<option value="' . esc_attr($link) . '" label="' . esc_attr(trim($label['cart'] . ' · ' . ($at === false ? '' : ListPage::date($at, true)) . (count($label['links']) > 1 ? ' #' . ($number + 1) : ''), ' ·')) . '"></option>';
            }
        }

        return '<datalist id="taxebay-dhl-labels">' . $options . '</datalist>';
    }

    /**
     * The page address with his current search, filters and order, changed by `$change`.
     *
     * @param array<string, string> $change
     */
    private static function url(ParcelList $list, array $change): string
    {
        $query = array_filter(self::where() + [
            's'       => trim($list->search),
            'label'   => $list->label,
            'paid'    => $list->paid,
            'orderby' => $list->orderBy === 'date' ? '' : $list->orderBy,
            'order'   => $list->descending ? 'desc' : '',
        ]);

        return admin_url('admin.php?' . http_build_query(array_filter(array_merge($query, $change)), '', '&'));
    }

    /**
     * Where the page lives: inside the Logistik frame of the stock module when it is there (its navigation stays beside the
     * page), else the page on its own.
     *
     * @return array{page: string, module?: string}
     */
    public static function where(): array
    {
        return defined('TAXMOD_STOCK_VERSION') ? ['page' => self::FRAME, 'module' => self::PAGE] : ['page' => self::PAGE];
    }

    /** @param array<string, string> $query */
    public static function address(array $query = []): string
    {
        return add_query_arg(self::where() + $query, admin_url('admin.php'));
    }

    public static function stageName(string $stage): string
    {
        return match ($stage) {
            Stages::PACKED   => __('Packed', 'taxebay'),
            Stages::SHIPPED  => __('Shipped', 'taxebay'),
            Stages::RECEIVED => __('Received', 'taxebay'),
            default          => __('Open', 'taxebay'),
        };
    }

    /**
     * One parcel: what to know at a glance in the cells, the next steps as buttons on the right, the rest below.
     *
     * @param non-empty-list<OpenShipment> $parcel sales to one buyer at one address — one parcel
     * @param array<string, array{stage: string, at: int}> $stages
     * @param array<string, mixed>|null $carrier the DHL module's word on the tracking number
     * @param list<array{kind: string, id: string, status: string, respond_by: string}> $disputes open inquiries and cases of the parcel's orders
     */
    private function row(array $parcel, string $seller, string $stage, array $stages, int $now, ?array $carrier, string $labelLink, array $disputes = []): string
    {
        $first = $parcel[0];
        $ids = array_map(static fn (OpenShipment $sale): string => $sale->orderId, $parcel);
        $orders = implode(',', $ids);
        $key = 'taxebay-' . md5($orders);
        $paid = array_reduce($parcel, static fn (bool $all, OpenShipment $sale): bool => $all && $sale->paid, true);
        $labelled = array_reduce($parcel, static fn (bool $all, OpenShipment $sale): bool => $all && $sale->labelled, true);
        $early = in_array($stage, [Stages::OPEN, Stages::PACKED], true);
        $since = $stages[$first->orderId]['at'] ?? null;
        $overdue = $stage === Stages::SHIPPED && $since !== null && $since < $now - self::OVERDUE_DAYS * 86400;
        $tracking = implode(', ', array_unique(array_filter(array_map(static fn (OpenShipment $sale): string => $sale->tracking, $parcel))));
        $items = [];

        foreach ($parcel as $sale) {
            foreach ($sale->items as $item) {
                $items[] = esc_html($item['quantity'] . ' × ' . $item['title']);
            }
        }

        $place = trim((string) ($first->address[count($first->address) - 2] ?? ''));
        $cells = [
            '<strong>' . implode('<br>', array_map(self::orderLink(...), $ids)) . '</strong><br><small>' . esc_html($first->orderedAt) . ' · '
                . ($paid ? esc_html__('paid', 'taxebay') : '<span class="taxmod-alert">' . esc_html__('not all paid yet', 'taxebay') . '</span>') . '</small>'
                . ($overdue ? '<br><small class="taxmod-alert">' . esc_html(sprintf(
                    /* translators: %d: days */
                    __('shipped %d days ago — ask after it?', 'taxebay'),
                    intdiv($now - (int) $since, 86400)
                )) . '</small>' : '')
                . self::disputeNotes($disputes)
                . $this->noteLine($ids),
            esc_html($first->buyer) . ($place === '' ? '' : '<br><small>' . esc_html($place) . '</small>'),
            implode('<br>', $items),
            esc_html(ListPage::money(ParcelList::total($parcel), $first->currency)),
            ($tracking === '' ? '—' : self::trackingHistory($tracking, $carrier, $ids, $stage)) . '<br><small>' . esc_html($labelled ? __('eBay label', 'taxebay') : __('Own label', 'taxebay')) . '</small>'
                . $this->resendNote($ids)
                . ($carrier === null ? '' : (self::hasEvents($carrier) ? '' : '<br><small' . (($carrier['stage'] ?? '') === 'problem' ? ' class="taxmod-alert"' : '') . '>' . esc_html(self::carrierName($carrier) . ': ' . self::carrierWord($carrier)) . '</small>')
                    . (isset($carrier['checked_at']) && is_numeric($carrier['checked_at']) ? '<br><small class="taxmod-quiet">' . esc_html(sprintf(
                        /* translators: %s: date and time */
                        __('as of %s', 'taxebay'),
                        ListPage::date((int) $carrier['checked_at'], true)
                    )) . '</small>' : '')),
        ];

        $buttons = self::printButtons($ids, $seller, $early, $labelled);

        $back = Stages::previous($stage);
        $next = Stages::next($stage);

        // Without an eBay label, «shipped» comes only with the tracking number reported in the details.
        if ($next === Stages::SHIPPED && ! $labelled) {
            $next = null;
        }

        $buttons .= $this->noteButton($ids, $orders, $key);

        if ($back !== null) {
            $buttons .= $this->stageButton($orders, $back, '←', false, sprintf(
                /* translators: %s: name of a tab */
                __('Back to «%s»', 'taxebay'),
                self::stageName($back)
            ));
        }

        if ($next !== null) {
            $buttons .= $this->stageButton($orders, $next, self::stageName($next) . ' →', true, '');
        }

        return ListPage::row(self::BULK_FORM, $orders, $cells, $buttons, $this->details($parcel, $ids, $orders, $key, $early, $labelled, $paid, $labelLink, $stage));
    }

    /**
     * «Print insert» and, with an eBay label, «Print label 62 mm» while the parcel is not out yet.
     *
     * @param list<string> $ids
     */
    private static function printButtons(array $ids, string $seller, bool $early, bool $labelled): string
    {
        $orders  = implode(',', $ids);
        $buttons = '';

        if ($early) {
            $buttons .= ListPage::iconButton('media-text', __('Print insert', 'taxebay'), self::insertUrl($orders), attributes: ['target' => '_blank', 'data-taxebay-insert' => '']) . ' ';
        }

        // D-1507: the 62 mm print is the Etiketten module's; without it the button is left out.
        if ($early && $labelled && wp_script_is(Plugin::LABEL62, 'registered')) {
            $buttons .= ListPage::iconButton('printer', __('Print label 62 mm', 'taxebay'), action: 'taxebay-label',
                attributes: ['data-taxebay-link' => self::reference($ids, $seller), 'data-taxebay-input' => 'taxebay-' . md5($orders) . '-label', 'data-taxebay-orders' => $orders]) . ' ';
        }

        return $buttons;
    }

    /**
     * Stefan 28.12.2026 («eBay-Versand raus»): the parcel's own buttons and tools in a row of the sales module's shipping steps —
     * insert, 62 mm label, note, «Mark shipped», send again, the links to eBay — the same as on this page, without its stage
     * buttons: the step there moves the sale.
     *
     * @param non-empty-list<OpenShipment> $parcel
     * @param array<string, list<array<string, mixed>>> $resends
     * @param array<string, array{text: string, at: int, who: string}> $notes
     * @return array{buttons: string, details: string, note: string} escaped HTML
     */
    public function stepParts(array $parcel, string $seller, string $stage, string $labelLink, array $resends, array $notes, bool $stockLots): array
    {
        $this->resends   = $resends;
        $this->notes     = $notes;
        $this->stockLots = $stockLots;
        $ids      = array_map(static fn (OpenShipment $sale): string => $sale->orderId, $parcel);
        $orders   = implode(',', $ids);
        $key      = 'taxebay-' . md5($orders);
        $paid     = array_reduce($parcel, static fn (bool $all, OpenShipment $sale): bool => $all && $sale->paid, true);
        $labelled = array_reduce($parcel, static fn (bool $all, OpenShipment $sale): bool => $all && $sale->labelled, true);
        $early    = in_array($stage, [Stages::OPEN, Stages::PACKED], true);
        $this->guides = $early ? self::guidesOf($ids) : [];

        return [
            'buttons' => self::printButtons($ids, $seller, $early, $labelled) . $this->noteButton($ids, $orders, $key),
            'details' => $this->details($parcel, $ids, $orders, $key, $early, $labelled, $paid, $labelLink, $stage),
            'note'    => $this->noteLine($ids) . $this->resendNote($ids),
        ];
    }

    /**
     * Address, sales, the insert with a project link, the label link, «Mark shipped» and the links to eBay.
     *
     * @param non-empty-list<OpenShipment> $parcel
     * @param list<string> $ids
     */
    private function details(array $parcel, array $ids, string $orders, string $key, bool $early, bool $labelled, bool $paid, string $labelLink, string $stage): string
    {
        $first = $parcel[0];
        $lines = [];

        foreach ($parcel as $sale) {
            // Prüftor D-1881: the service by its eBay name and the amount as money, not eBay's code and raw number.
            $lines[] = esc_html(trim($sale->orderId . ' · ' . Plugin::serviceName($sale->service) . ' · ' . ($sale->total === null ? '' : ListPage::money((float) $sale->total, $sale->currency))
                . ($sale->refunded === null ? '' : ' (' . sprintf(
                    /* translators: %s: amount with currency */
                    __('%s refunded', 'taxebay'),
                    ListPage::money((float) $sale->refunded, $sale->currency)
                ) . ')'), ' ·'));
        }

        $tools = '';
        // D-1690: the field shows the instructions the sales module found for this parcel; a typed address replaces them.
        $preset = InsertGuides::preset(array_intersect_key($this->guides, array_flip($ids)));

        if ($early) {
            $tools .= '<form method="get" action="' . esc_url(admin_url('admin-post.php')) . '" target="_blank" data-taxebay-insert class="taxmod-space-below">'
                . '<input type="hidden" name="action" value="' . esc_attr(self::INSERT) . '"><input type="hidden" name="orders" value="' . esc_attr($orders) . '">'
                . wp_nonce_field(self::INSERT, '_wpnonce', false, false)
                . ListPage::field(InputKind::Line, 'github', $preset, ['inputMode' => 'url', 'size' => 30, 'placeholder' => __('Instructions address (empty: found from the project)', 'taxebay')]) . ' '
                . ListPage::button(__('Print insert with this address', 'taxebay'), '', false, 'print', __('Print insert with this address', 'taxebay')) . '</form>';
        }

        if ($early && $labelled) {
            $tools .= '<p class="taxmod-flush taxmod-space-below"><label for="' . esc_attr($key . '-label') . '">' . esc_html__('DHL label link', 'taxebay') . '</label><br>'
                . '<input type="url" id="' . esc_attr($key . '-label') . '" list="taxebay-dhl-labels" value="' . esc_attr($labelLink) . '" class="taxmod-input-22em" placeholder="' . esc_attr__('from DHL\'s mail', 'taxebay') . '">'
                . ($labelLink === '' ? ' <small>' . esc_html__('no label matched yet — pick one or paste the link', 'taxebay') . '</small>' : ' <small>' . esc_html__('found in DHL\'s mail (recipient matches)', 'taxebay') . '</small>') . '</p>';
        }

        // Stefan 28.12.2026: a parcel handed over without a number eBay heard of keeps «Mark shipped» under «Unterwegs».
        $unreported = $stage === Stages::SHIPPED && array_filter($parcel, static fn (OpenShipment $sale): bool => $sale->tracking !== '') === [];

        if (($early || $unreported) && ! $labelled) {
            $tools .= '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"' . ListPage::confirm(
                /* translators: %s: eBay order numbers */
                sprintf(__('Report %s as shipped to eBay? The buyer is notified.', 'taxebay'), implode(', ', $ids))
            ) . '>'
                . '<input type="hidden" name="action" value="' . esc_attr(self::SHIP) . '"><input type="hidden" name="orders" value="' . esc_attr($orders) . '">'
                . wp_nonce_field(self::SHIP, '_wpnonce', true, false)
                . SelectMarkup::of('carrier', ShippingClient::CARRIERS, null, false, attributes: ['aria-label' => __('Carrier', 'taxebay')]) . ' '
                . ListPage::field(InputKind::Line, 'tracking', '', ['required' => true, 'size' => 20, 'placeholder' => __('Tracking number', 'taxebay')]) . ' '
                . ListPage::button(__('Mark shipped', 'taxebay'), '', true, 'submit', __('Mark shipped', 'taxebay'), attributes: $paid ? [] : ['disabled' => '']) . '</form>';
        }

        $tools .= $this->resendTools($parcel, $ids, $orders, $key, $stage);

        $links = Link::to(self::ebayOrderUrl($first->orderId), __('Open at eBay', 'taxebay'))
            . ($stage === Stages::RECEIVED ? ' · ' . Link::to('https://www.ebay.de/fdbk/leave_feedback', __('Leave feedback', 'taxebay')) : '');

        return '<div class="taxmod-parcel-columns">'
            . '<address class="taxmod-parcel-address">' . implode('<br>', array_map('esc_html', $first->address)) . '</address>'
            . '<div class="taxmod-parcel-facts">' . implode('<br>', $lines) . '<p>' . $links . '</p></div>'
            . '<div class="taxmod-parcel-tools">' . $tools . '</div></div>';
    }

    /**
     * The tracking number: a click asks DHL anew and opens the parcel's history in the row (his wish, 2026-10-27). The
     * page itself shows only what DHL said last, so it loads fast.
     *
     * @param array<string, mixed>|null $carrier `mixed`: the DHL module's array; `events` came with its 0.0.8
     * @param list<string> $ids
     */
    private static function trackingHistory(string $tracking, ?array $carrier, array $ids, string $stage): string
    {
        $events = array_filter((array) ($carrier['events'] ?? []), 'is_array');
        $open = isset($_GET[self::OPEN_HISTORY]) && sanitize_text_field(wp_unslash($_GET[self::OPEN_HISTORY])) === $ids[0];
        $number = '<a href="' . esc_url(self::refreshUrl([self::parcelArgument($ids, $tracking)], $stage, $ids[0])) . '" title="'
            . esc_attr__('Ask the carrier now and show the history', 'taxebay') . '"><code>' . esc_html($tracking) . '</code></a>';

        if ($events === []) {
            return $number;
        }

        // The newest event is the summary, the older ones open below it — DHL's word once, not twice (his note, 2026-10-27).
        $lines = array_map(self::eventLine(...), array_values($events));
        $newest = array_shift($lines);
        $problem = ($carrier['stage'] ?? '') === 'problem' ? ' taxmod-alert' : '';

        if ($lines === []) {
            return $number . '<br><small class="' . trim($problem) . '">' . esc_html(self::carrierName($carrier ?? [])) . ': ' . $newest . '</small>';
        }

        return $number . '<details' . ($open ? ' open' : '') . '><summary class="taxmod-pointer' . $problem . '"><small>' . esc_html(self::carrierName($carrier ?? [])) . ': ' . $newest . '</small></summary>'
            . '<ol class="taxmod-history">' . implode('', array_map(static fn (string $line): string => '<li>' . $line . '</li>', $lines)) . '</ol></details>';
    }

    /** @return array<string, string> reason → its name */
    public static function reasonNames(): array
    {
        return [
            Resends::LOST     => __('lost in the post', 'taxebay'),
            Resends::DAMAGED  => __('arrived damaged', 'taxebay'),
            Resends::RETURNED => __('returned to sender', 'taxebay'),
            Resends::OTHER    => __('other', 'taxebay'),
        ];
    }

    /**
     * Under the tracking number: which parcel this is, and the number of the first one (D-1168).
     *
     * @param list<string> $ids
     */
    private function resendNote(array $ids): string
    {
        $latest = Resends::latest($this->resends, $ids);

        if ($latest === null) {
            return '';
        }

        $previous = (string) ($latest['previous_tracking'] ?? '');

        return '<br><small class="taxmod-late">' . esc_html(sprintf(
            /* translators: 1: how many times sent again, 2: reason */
            __('sent again (%1$d×): %2$s', 'taxebay'),
            Resends::count($this->resends, $ids),
            self::reasonNames()[(string) ($latest['reason'] ?? '')] ?? (string) ($latest['reason'] ?? '')
        )) . ($previous === '' ? '' : '<br>' . esc_html__('before:', 'taxebay') . ' <s>' . esc_html($previous) . '</s>') . '</small>';
    }

    /**
     * «Send again» on a parcel that left, the new parcel's number while it has none, and taking the resend back — each
     * through the modeller's dialog, buttons on the right (D-1168).
     *
     * @param non-empty-list<OpenShipment> $parcel
     * @param list<string> $ids
     */
    private function resendTools(array $parcel, array $ids, string $orders, string $key, string $stage): string
    {
        if (! method_exists(ListPage::class, 'dialogAction')) {
            return '';
        }

        $html = '';
        $latest = Resends::latest($this->resends, $ids);

        if (in_array($stage, Resends::FROM, true)) {
            $pieces = array_sum(array_map(static fn (OpenShipment $sale): int => array_sum(array_map(static fn (array $item): int => $item['quantity'], $sale->items)), $parcel));
            $body = '<p><label>' . esc_html__('Reason', 'taxebay') . '<br>' . SelectMarkup::of('reason', self::reasonNames(), null, false) . '</label></p>'
                . '<p><label>' . esc_html__('Tracking number of the new parcel (optional, can follow)', 'taxebay') . '<br>' . ListPage::field(InputKind::Line, 'tracking', '', ['size' => 24]) . '</label></p>';

            if ($this->stockLots) {
                $body .= '<p><label>' . esc_html__('Goods sent again, taken from', 'taxebay') . '<br>' . SelectMarkup::of('lot', ['0' => __('— no stock booking —', 'taxebay')], '0', false, attributes: ['class' => 'taxmod-max-28em', 'data-taxebay-lots' => '1']) . '</label></p>'
                    // D-1501: the quantity with its unit; the pieces of the sale, as before.
                    . '<p><label>' . esc_html__('Quantity', 'taxebay') . ' ' . ListPage::quantity('quantity', __('pcs', 'taxebay'), (string) max(1, $pieces)) . '</label></p>';
            }

            $body .= '<p><label>' . esc_html__('Note (optional)', 'taxebay') . '<br>' . ListPage::field(InputKind::Line, 'note', '', ['size' => 32]) . '</label></p>'
                . '<p class="description">' . esc_html__('The parcel goes back to «Open» for a new insert and label. The goods sent again leave stock as a loss (consumption naming the sale). The first tracking number stays on record. eBay is not told — add the new number there by hand.', 'taxebay') . '</p>';

            $html .= self::resendForm(self::RESEND, $orders, ListPage::dialogAction($key . '-resend', __('Send again', 'taxebay'), __('Send this parcel again', 'taxebay'), $body, 'go', '1', __('Send again', 'taxebay')));
        }

        if ($latest === null) {
            return $html === '' ? '' : '<p class="taxmod-flush taxmod-space-below taxmod-right">' . $html . '</p>';
        }

        if ((string) ($latest['tracking'] ?? '') === '') {
            $field = '<p><label>' . esc_html__('Tracking number of the new parcel', 'taxebay') . '<br>' . ListPage::field(InputKind::Line, 'tracking', '', ['required' => true, 'size' => 24]) . '</label></p>'
                . '<p class="description">' . esc_html__('Kept with the sale next to the first number and asked of the carrier from now on; eBay is not told.', 'taxebay') . '</p>';
            $html .= self::resendForm(self::RESEND_TRACKING, $orders, ListPage::dialogAction($key . '-resend-tracking', __('Add tracking number', 'taxebay'), __('Tracking number of the new parcel', 'taxebay'), $field, 'go', '1', __('Add', 'taxebay')));
        }

        $undo = '<p>' . esc_html(sprintf(
            /* translators: %s: date */
            __('Takes back the resend of %s:', 'taxebay'),
            ListPage::date((int) ($latest['at'] ?? 0), true)
        )) . '</p><ul class="taxmod-bullets">'
            . ((int) ($latest['deal'] ?? 0) > 0 ? '<li>' . esc_html__('the loss booking is cancelled (Storno), the goods are in stock again', 'taxebay') . '</li>' : '')
            . ((string) ($latest['tracking'] ?? '') !== '' ? '<li>' . esc_html__('the new tracking number is taken off the sale', 'taxebay') . '</li>' : '')
            . '<li>' . esc_html(sprintf(
                /* translators: %s: name of a tab */
                __('the parcel goes back to «%s»', 'taxebay'),
                self::stageName((string) ($latest['previous_stage'] ?? Stages::SHIPPED))
            )) . '</li></ul>';
        $html .= self::resendForm(self::RESEND_UNDO, $orders, ListPage::dialogAction($key . '-resend-undo', __('Take resend back', 'taxebay'), __('Take resend back', 'taxebay'), $undo, 'go', '1', __('Take back', 'taxebay')));

        return '<p class="taxmod-flush taxmod-space-below taxmod-right">' . $html . '</p>';
    }

    /**
     * His note under the order, with the day he wrote it.
     *
     * @param list<string> $ids
     */
    private function noteLine(array $ids): string
    {
        $note = Notes::of($this->notes, $ids);

        if ($note === null) {
            return '';
        }

        return '<br><small class="taxmod-pre-wrap">' . esc_html__('Note:', 'taxebay') . ' ' . esc_html($note['text'])
            . ' <span class="taxmod-quiet">(' . esc_html(ListPage::date($note['at'])) . ')</span></small>';
    }

    /**
     * Adds, changes or — emptied — takes off his note, in the modeller's dialog from the row's buttons.
     *
     * @param list<string> $ids
     */
    private function noteButton(array $ids, string $orders, string $key): string
    {
        if (! method_exists(ListPage::class, 'dialogAction')) {
            return '';
        }

        $note = Notes::of($this->notes, $ids);
        $label = $note === null ? __('Add note', 'taxebay') : __('Change note', 'taxebay');
        $body = '<p><label>' . esc_html__('Note', 'taxebay') . '<br>' . ListPage::field(InputKind::LongText, 'note', $note['text'] ?? '', ['rows' => 3, 'columns' => 40, 'placeholder' => __('e.g. asked the buyer on …', 'taxebay')]) . '</label></p>'
            . '<p class="description">' . esc_html__('Shown in the row under the order. Only here — eBay and the buyer see nothing of it. Empty the field to take the note off.', 'taxebay') . '</p>';

        return self::resendForm(self::NOTE, $orders, ListPage::dialogAction($key . '-note', $label, $label, $body, 'go', '1', __('Save', 'taxebay'), icon: 'edit', tooltip: $label));
    }

    private static function resendForm(string $action, string $orders, string $dialog): string
    {
        return '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="taxmod-inline">'
            . '<input type="hidden" name="action" value="' . esc_attr($action) . '"><input type="hidden" name="orders" value="' . esc_attr($orders) . '">'
            . wp_nonce_field($action, '_wpnonce', true, false) . $dialog . '</form> ';
    }

    /** The order number opens the sale at eBay in a new tab (his wish, 2026-10-28). */
    private static function orderLink(string $orderId): string
    {
        return Link::to(self::ebayOrderUrl($orderId), $orderId, '', __('Open at eBay', 'taxebay'));
    }

    private static function ebayOrderUrl(string $orderId): string
    {
        return 'https://www.ebay.de/sh/ord/details?orderid=' . rawurlencode($orderId);
    }

    /** @param array<string, mixed> $event one of the DHL module's events; `mixed`: its array */
    private static function eventLine(array $event): string
    {
        $when = (string) ($event['at'] ?? '');
        $time = strtotime($when);
        $text = trim((string) ($event['description'] ?? '')) ?: (string) ($event['status'] ?? '');
        $place = trim((string) ($event['place'] ?? ''));

        return '<small>' . esc_html($time === false ? $when : ListPage::date($time, true)) . '</small> ' . esc_html($text)
            . ($place === '' ? '' : ' <small>· ' . esc_html($place) . '</small>');
    }

    /** @param array<string, mixed> $carrier `mixed`: the carrier module's array */
    private static function carrierName(array $carrier): string
    {
        return (string) ($carrier['carrier'] ?? 'DHL');
    }

    /** @param array<string, mixed> $carrier `mixed`: the DHL module's array */
    private static function hasEvents(array $carrier): bool
    {
        return array_filter((array) ($carrier['events'] ?? []), 'is_array') !== [];
    }

    /** @param list<array{kind: string, id: string, status: string, respond_by: string}> $disputes */
    private static function disputeNotes(array $disputes): string
    {
        $notes = '';

        foreach ($disputes as $dispute) {
            $notes .= '<br><strong class="taxmod-alert">' . esc_html($dispute['kind'] === 'case' ? __('Case open', 'taxebay') : __('Buyer inquiry open', 'taxebay'))
                . '</strong><small class="taxmod-alert"> · ' . esc_html(strtolower(str_replace('_', ' ', $dispute['status'])))
                . ($dispute['respond_by'] === '' ? '' : ' · ' . esc_html(sprintf(
                    /* translators: %s: date */
                    __('answer by %s', 'taxebay'),
                    $dispute['respond_by']
                ))) . '</small>';
        }

        return $notes;
    }

    /**
     * «Refresh DHL» for the parcels of the tab with a tracking number, the longest unchecked first; only where DHL can
     * move it on. DHL allows one call every five seconds, so one click asks for at most REFRESH_AT_ONCE.
     *
     * @param list<non-empty-list<OpenShipment>> $parcels
     * @param array<string, array<string, mixed>> $carrier `mixed`: the DHL module's array
     */
    private static function refreshAll(array $parcels, string $tab, array $carrier): string
    {
        usort($parcels, static fn (array $a, array $b): int => (int) ($carrier[$a[0]->orderId]['checked_at'] ?? 0) <=> (int) ($carrier[$b[0]->orderId]['checked_at'] ?? 0));

        if (! in_array($tab, [Stages::PACKED, Stages::SHIPPED], true)) {
            return '';
        }

        $arguments = [];

        foreach ($parcels as $parcel) {
            $tracking = trim(explode(',', $parcel[0]->tracking)[0]);

            if ($tracking !== '') {
                $arguments[] = self::parcelArgument(array_map(static fn (OpenShipment $sale): string => $sale->orderId, $parcel), $tracking);
            }
        }

        if ($arguments === []) {
            return '';
        }

        $arguments = array_slice($arguments, 0, self::REFRESH_AT_ONCE);

        return '<div class="alignleft actions">' . ListPage::iconButton('update', __('Refresh tracking and eBay', 'taxebay'), self::refreshUrl($arguments, $tab, '')) . '</div>';
    }

    /** @param list<string> $ids */
    private static function parcelArgument(array $ids, string $tracking): string
    {
        return implode(',', $ids) . ':' . $tracking;
    }

    /** @param list<string> $parcels «order,order:tracking» each */
    private static function refreshUrl(array $parcels, string $tab, string $open): string
    {
        return add_query_arg(array_filter([
            'action'          => self::DHL_REFRESH,
            'parcels'         => implode(';', $parcels),
            'tab'             => $tab,
            self::OPEN_HISTORY => $open,
            '_wpnonce'        => wp_create_nonce(self::DHL_REFRESH),
        ]), admin_url('admin-post.php'));
    }

    /**
     * The DHL module's word for the parcel; since its 0.0.7 a number DHL has not scanned yet comes as known=false with
     * empty status fields — eBay's «tracking number given».
     *
     * @param array<string, mixed> $carrier `mixed`: the module's array
     */
    private static function carrierWord(array $carrier): string
    {
        $status = trim((string) ($carrier['status'] ?? ''));

        if ($status !== '') {
            return $status;
        }

        return ($carrier['known'] ?? true) === false ? __('unknown to DHL', 'taxebay') : (string) ($carrier['stage'] ?? '');
    }

    private static function insertUrl(string $orders): string
    {
        return add_query_arg(['action' => self::INSERT, 'orders' => $orders, '_wpnonce' => wp_create_nonce(self::INSERT)], admin_url('admin-post.php'));
    }

    private function stageButton(string $orders, string $stage, string $label, bool $primary, string $title): string
    {
        return '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="taxmod-inline">'
            . '<input type="hidden" name="action" value="' . esc_attr(self::STAGE) . '"><input type="hidden" name="orders" value="' . esc_attr($orders) . '">'
            . '<input type="hidden" name="stage" value="' . esc_attr($stage) . '">'
            . wp_nonce_field(self::STAGE, '_wpnonce', true, false)
            . ListPage::button($label, '', $primary, 'submit', $label, attributes: $title === '' ? [] : ['title' => $title, 'aria-label' => $title]) . '</form> ';
    }

    /**
     * The note for the parcel: what is inside and where its instructions live — the web addresses eBay does not allow in the
     * listing itself (concept §1; Idealbild P2, D-1690: a QR code per item's instructions). Without instructions it points to
     * the site. Two sizes: A6 for the office printer, 62 mm endless tape for his Brother QL-810W.
     *
     * @param non-empty-list<OpenShipment> $parcel
     * @param list<array{item: string, address: string}> $guides from {@see InsertGuides::of()}
     */
    public function insert(array $parcel, string $format, string $seller, array $guides = []): string
    {
        $parts = $this->insertParts($parcel, $format, $seller, $guides);
        $items = implode('', array_map(static fn (string $item): string => '<li>' . esc_html($item) . '</li>', $parts['items']));
        $codes = '';

        foreach ($parts['codes'] as $at => $code) {
            $codes .= '<p class="' . ($at === 0 ? 'guide' : 'project') . '">' . ($at === 0 ? '' : '<img src="' . esc_attr($code['code']) . '" alt="">')
                . esc_html($code['text']) . '<br><strong>' . esc_html($code['address']) . '</strong></p>';
        }

        // Page margin 0 keeps the browser's header and footer off; the sheet keeps its own padding.
        $page = $format === Settings::INSERT_LABEL
            ? '@page{size:62mm 100mm;margin:0}.sheet{width:62mm;height:100mm;padding:4.5mm 3mm;font-size:8pt}img{width:18mm}'
            : '@page{size:A6;margin:0}.sheet{width:105mm;height:148mm;padding:8mm;font-size:11pt}img{width:30mm}';

        return '<!doctype html><html><head><meta charset="utf-8"><title>' . esc_html($parcel[0]->orderId) . '</title>'
            // His signature in handwriting (his wish, 2026-10-23); without the web font the browser's own cursive.
            . '<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Dancing+Script:wght@600&display=block">'
            . '<style>' . $page . 'html,body{margin:0}.sheet{box-sizing:border-box;overflow:hidden;font-family:sans-serif;line-height:1.3}'
            . 'h1{font-size:1.2em;margin:0 0 .4em}ul{padding-left:1.2em;margin:.4em 0}p{margin:.4em 0}img{float:right;margin:0 0 .3em .3em}.guide,.project{overflow-wrap:anywhere}.project{clear:both}'
            . '.sign{font-family:"Dancing Script",cursive;font-size:1.6em;line-height:1.1}</style>'
            // One sheet, always: the text shrinks until it fits (long item titles, several items in one parcel).
            . '<script>function fit(){var s=document.querySelector(".sheet"),size=parseFloat(getComputedStyle(s).fontSize);'
            . 'while(s.scrollHeight>s.clientHeight&&size>5){size-=.5;s.style.fontSize=size+"px";}print();}</script></head>'
            . '<body onload="document.fonts.ready.then(fit)"><div class="sheet"><img src="' . esc_attr($parts['codes'][0]['code']) . '" alt=""><h1>' . esc_html($parts['thanks']) . '</h1>'
            . '<ul>' . $items . '</ul>' . $codes
            . '<p><small>' . esc_html($parts['private']) . '<br>' . esc_html($parts['reference']) . '</small></p>'
            . '<p class="sign">' . esc_html($parts['enjoy']) . '<br>' . esc_html($parts['sign']) . '</p></div></body></html>';
    }

    /**
     * D-1595: the insert's parts for the browser, which draws them as one picture for the print service (assets/insert-picture.js);
     * the same parts make insert(), which stays the print where no workplace printer is set. D-1690: `codes` holds one QR code
     * per instructions address, the first drawn at the top; without any, the site.
     *
     * @param non-empty-list<OpenShipment> $parcel
     * @param list<array{item: string, address: string}> $guides
     * @return array{format: string, width: int, height: int, thanks: string, items: list<string>, codes: non-empty-list<array{text: string, address: string, code: string}>, private: string, reference: string, enjoy: string, sign: string, caption: string, title: string}
     */
    public function insertParts(array $parcel, string $format, string $seller, array $guides = []): array
    {
        $ids = array_map(static fn (OpenShipment $sale): string => $sale->orderId, $parcel);
        $words = InsertWords::for($parcel[0]->country);
        $items = [];

        foreach ($parcel as $sale) {
            foreach ($sale->items as $item) {
                $items[] = $item['quantity'] . ' × ' . $item['title'];
            }
        }

        $codes = [];

        foreach ($guides as $guide) {
            $codes[] = ['text' => $guide['item'] === '' ? $words['project'] : sprintf($words['guide'], $guide['item']), 'address' => $guide['address']];
        }

        $codes = $codes === [] ? [['text' => $words['docs'], 'address' => home_url('/')]] : $codes;
        $label = $format === Settings::INSERT_LABEL;

        return [
            'format'       => $label ? 'label' : 'a6',
            'width'        => $label ? 62 : 105,
            'height'       => $label ? 100 : 148,
            'thanks'       => $words['thanks'],
            'items'        => $items,
            'codes'        => array_map(static fn (array $code): array => $code + ['code' => (new QRCode(new QROptions(['outputType' => 'svg', 'outputBase64' => true])))->render($code['address'])], $codes),
            'private'      => $words['private'],
            'reference'    => self::reference($ids, $seller, $words),
            'enjoy'        => $words['enjoy'],
            'sign'         => 'SFA',
            'caption'      => implode(', ', $ids),
            /* translators: %s: eBay order numbers */
            'title'        => sprintf(__('Insert %s', 'taxebay'), implode(', ', $ids)),
        ];
    }

    /**
     * D-1690: what the sales module knows about these orders' instructions — one call for the whole list (CD-7); without the
     * sales module, nothing.
     *
     * @param list<string> $orderIds
     * @return array<string, list<array{item: string, addresses: list<string>}>>
     */
    public static function guidesOf(array $orderIds): array
    {
        $found = $orderIds === [] ? [] : apply_filters(self::INSTRUCTIONS, [], $orderIds);
        $out = [];

        foreach (is_array($found) ? $found : [] as $order => $items) {
            foreach (is_array($items) ? $items : [] as $entry) {
                $addresses = array_values(array_filter(array_map('strval', (array) ($entry['addresses'] ?? [])), static fn (string $address): bool => wp_http_validate_url($address) !== false));

                if ($addresses !== []) {
                    $out[(string) $order][] = ['item' => (string) ($entry['item'] ?? ''), 'addresses' => $addresses];
                }
            }
        }

        return $out;
    }

    /**
     * «Order … · Seller …» — under the label and on the insert, so parcel, label and eBay order can be matched.
     *
     * @param list<string> $ids
     * @param array{order: string, seller: string}|null $words the buyer's language on the insert; his own on the label
     */
    private static function reference(array $ids, string $seller, ?array $words = null): string
    {
        $order = $words['order'] ?? __('Order', 'taxebay');
        $by = $words['seller'] ?? __('Seller', 'taxebay');

        return $order . ' ' . implode(', ', $ids) . ($seller === '' ? '' : ' · ' . $by . ' ' . $seller);
    }
}
