<?php declare(strict_types=1);

namespace TaxmodSales\WordPress\Admin;

use Taxmod\WordPress\Admin\Bar;
use Taxmod\WordPress\Admin\Link;
use Taxmod\WordPress\Admin\Screen;
use Taxmod\WordPress\Admin\Table;
use Taxmod\Core\Description\InputKind;
use Taxmod\Core\Renderer\Control;
use Taxmod\WordPress\Draw\ControlMarkup;
use Taxmod\Core\Tile\Tile;
use Taxmod\Core\Tile\TileTone;
use Taxmod\WordPress\Admin\ListPage;
use Taxmod\WordPress\Admin\StatusBar;
use TaxmodSales\Core\Channel\Channel;
use TaxmodSales\Core\Offer;
use TaxmodSales\Core\Offers;
use TaxmodSales\Core\OfferText;
use TaxmodSales\Core\SalesError;
use TaxmodSales\WordPress\Channel\Channels;
use TaxmodSales\WordPress\OfferService;
use TaxmodSales\WordPress\Plugin;
use TaxmodSales\WordPress\SalesRights;

/**
 * Logistik › Warenausgang › Angebote (INF-074, D-976, D-977): an offer is created for a material and filled from his standard
 * texts; then «Vorbereiten» puts it at its channel unpublished, «Einstellen» lists it after a question with price and quantity
 * (D-978), «Beenden» and «Zurücknehmen» take each step back (D-1611). Shop S2: the channel is the offer's field «Kanal»
 * (none = eBay); a channel without an interface gives the text as BBCode and the tasks «einstellen»/«entfernen»; «Mengen
 * abgleichen» sets every channel's quantity from stock and contingents. Drawn as the standard page (S6).
 */
final class OffersPage
{
    public const SLUG = 'taxmod-angebote';
    public const ACTION = 'taxmod_offers';
    public const BULK_PREPARE = 'taxmod_offers_bulk_prepare';
    public const BULK_END = 'taxmod_offers_bulk_end';
    /** D-1611: «Vorbereiten» taken back for many, as the row's «Zurück zu Entwurf». */
    public const BULK_WITHDRAW = 'taxmod_offers_bulk_withdraw';
    /** Nacht-Review 12.12., Nr. 19: the row's «Angebot löschen» for many drafts. */
    public const BULK_REMOVE = 'taxmod_offers_bulk_remove';
    /** 2.0 item 65: the row's «Einstellen» for many prepared offers; a channel that needs a typed address refuses each. */
    public const BULK_PUBLISH = 'taxmod_offers_bulk_publish';

    /** @var list<string> */
    public const ACTIONS = [self::ACTION, self::BULK_PREPARE, self::BULK_END, self::BULK_WITHDRAW, self::BULK_REMOVE, self::BULK_PUBLISH];

    private const NONCE = 'taxmod_offers';
    private const FORM = 'taxmod-offers-bulk';
    private const ALL = 'all';
    /** D-1723: the materials «Bereit für den Shop» — ready stock, no offer yet. */
    private const READY = 'ready';
    /** Stefan 22.12.: the list of the offer blocks, a view of this page («Angebotsbausteine bearbeiten» opened the whole tree). */
    public const BLOCKS = 'bausteine';

    /** Why a channel cannot list now, '' when it can; read once per channel and page. @var array<string, string> */
    private array $notReady = [];

    /** The dialogs «Bei … eingestellt» drawn so far: an offer may stand in the tasks and in the list, each needs its own id. */
    private int $enteredDialogs = 0;

    /** @var array<int, list<Offer>> head → the offer and its platform rows, as the list was read */
    private array $groups = [];

    public function __construct(private readonly OfferService $service = new OfferService())
    {
    }

    public function render(): string
    {
        $screen  = __('Offers', 'taxmod-sales');
        $hint    = __('An offer is a material at a price on a channel (field «Channel», empty = eBay). «Create» fills in title, quantity from stock, postage and the text from the offer blocks; you can change the text afterwards. «Prepare» creates it unpublished at the channel, only «List» puts it online (D-977). Channels without an interface (e.g. AmiBay) give the text as BBCode and tasks «list»/«remove». The quantity follows stock and quota (reservation per offer); once nothing is left, the offer ends.', 'taxmod-sales');
        // Stefan 21.12. (G23): the page kind «list», not the old parts.
        $page    = static fn (array $sections, array $tiles = [], string $tabs = ''): string => Screen::list($screen, $sections, $tabs, Plugin::VERSION, hint: $hint, tiles: $tiles);
        $missing = $this->service->missing();

        if ($missing !== []) {
            return $page([['html' => '<div class="notice notice-warning inline"><p>' . esc_html__('The offers model is not installed yet. Missing:', 'taxmod-sales')
                . ' <code>' . esc_html(implode(', ', $missing)) . '</code></p></div>']]);
        }

        if (sanitize_key((string) ($_GET['view'] ?? '')) === self::BLOCKS) {
            return $this->blocksPage();
        }

        try {
            $edit = absint($_GET['offer'] ?? 0);

            if ($edit > 0) {
                // Stefan 28.12. (Mehrfachangebot): a platform row is edited in its offer.
                return $this->editor($this->service->offer($this->service->offer($edit)->head()));
            }

            $this->service->reconcileSometimes();
            $offers = $this->service->offers();
            $tasks  = $this->service->tasks();
        } catch (SalesError $error) {
            return $page([['html' => '<div class="notice notice-error inline"><p>' . esc_html(self::reason($error)) . '</p></div>']]);
        }

        $tab    = $this->tab();
        // Stefan 28.12. (Mehrfachangebot): one line per offer; it stands in every step one of its platforms stands in.
        $groups = Offers::groups($offers);
        $heads  = array_map(static fn (array $members): Offer => $members[0], $groups);
        $counts = array_fill_keys(Offer::STATES, 0);

        foreach ($groups as $members) {
            foreach (array_unique(array_map(static fn (Offer $o): string => $o->state(), $members)) as $state) {
                $counts[$state]++;
            }
        }

        $names  = self::stateNames();
        $steps  = array_map(static fn (string $state): array => [$state, $names[$state], $counts[$state]], Offer::STATES);
        $tabs   = StatusBar::process($steps, $tab, fn (string $slug): string => self::url(['tab' => $slug]), [], [self::ALL, __('All', 'taxmod-sales'), count($groups)]);
        // Nacht-Review 12.12., D12: no tile repeats a number of the process bar; «Bereit für den Shop» is no stage of it and stays.
        [$ready, $readyNames] = $this->service->readyForShop($offers);
        $tiles  = [new Tile(__('Ready for the shop', 'taxmod-sales'), self::url(['tab' => self::READY]), (string) count($ready), [], $ready === [] ? TileTone::Empty : TileTone::Normal)];
        $shown  = array_values(array_filter($heads, static fn (Offer $o): bool => $tab === self::ALL
            || array_filter($groups[$o->id], static fn (Offer $m): bool => $m->state() === $tab) !== []));
        $this->groups = $groups;

        return $page(array_values(array_filter([
            ['html' => self::message() . $this->channelNotice() . $this->blocksNotice() . $this->createForm()],
            $tasks === [] ? null : ['title' => sprintf(__('Tasks (%d)', 'taxmod-sales'), count($tasks)), 'html' => $this->taskList($tasks)],
            ['html' => $tab === self::READY ? $this->readyList($ready, $readyNames) : $this->list($shown, $tab)],
            ['title' => __('Defaults for new offers', 'taxmod-sales'), 'html' => $this->defaultsForm()],
        ])), $tiles, $tabs);
    }

    /** admin-post: capability → nonce → validate → act → back (CD-5, D-1254). */
    public function handle(string $action): void
    {
        $tab  = sanitize_key((string) ($_POST['tab'] ?? ''));
        $id   = absint($_POST['offer'] ?? 0);
        // Nacht-Review 12.12., Nr. 8 (D-1377): an act in the editor comes back to the editor, with its message.
        $edit = (string) ($_POST['editing'] ?? '') === '1' ? $id : 0;
        $back = self::url(array_filter(['tab' => $tab, 'offer' => $edit]));

        ListPage::act(function () use ($action, $tab, $id, $edit): string {
            if (! current_user_can(SalesRights::SELL)) {
                ListPage::fail(__('No permission.', 'taxmod-sales'));
            }

            ListPage::nonce(self::NONCE);
            $ticked = array_values(array_filter(array_map('absint', (array) ($_POST['selected'] ?? []))));
            $here   = static fn (string $msg, int $offer = 0, int $n = 0, array $failed = []): string => self::url(array_filter(['tab' => $tab, 'offer' => $offer, 'msg' => $msg, 'n' => $n,
                'err' => $failed['err'] ?? 0, 'why' => $failed['why'] ?? '']));
            $each   = fn (array $ids, callable $work): array => Bulk::each($ids, $work, static fn (\Throwable $e): string => $e instanceof SalesError ? self::reason($e) : $e->getMessage());

            try {
                if ($action !== self::ACTION && $ticked === []) {
                    ListPage::fail(__('No offer selected.', 'taxmod-sales'));
                }

                if ($action === self::BULK_PREPARE) {
                    $done = $each($ticked, fn (int $o) => $this->service->prepare($o));

                    return $here('prepared', 0, $done['ok'], $done);
                }

                if ($action === self::BULK_WITHDRAW) {
                    // From «Alle» the ticked rows may mix states: only prepared offers go back to draft — the service refuses the
                    // others with their state, and each is named as not done (Nacht-Review 12.12., A12: they were left out in
                    // silence and the page said «Angebot zurückgenommen.»).
                    $done = $each($ticked, fn (int $o) => $this->service->withdraw($o));

                    return $here('withdrawn', 0, $done['ok'], $done);
                }

                if ($action === self::BULK_END) {
                    // Likewise: only what runs at its channel ends, the others are named as not done (A12).
                    $done = $each($ticked, fn (int $o) => $this->service->end($o));

                    return $here('ended', 0, $done['ok'], $done);
                }

                if ($action === self::BULK_PUBLISH) {
                    // Only prepared offers go live (the service refuses the others with their state); each one not done is named.
                    $done = $each($ticked, fn (int $o) => $this->service->publish($o) !== '' ?: throw SalesError::fromChannel(__('The channel answered without a listing.', 'taxmod-sales')));

                    return $here('listed', 0, $done['ok'], $done);
                }

                if ($action === self::BULK_REMOVE) {
                    // Only a draft goes (the service refuses the others with their state).
                    $done = $each($ticked, fn (int $o) => $this->service->remove($o));

                    return $here('removed', 0, $done['ok'], $done);
                }

                return match (sanitize_key((string) ($_POST['do'] ?? ''))) {
                    'create'   => $here('created', $this->service->create((int) ($this->chosenMaterial()))),
                    'seed'     => $here('seeded', 0, $this->service->seedBlocks()),
                    'defaults' => $this->saveDefaults($here),
                    'save'     => $this->then(fn () => $this->service->save($id, is_array($_POST['offer_fields'] ?? null) ? wp_unslash($_POST['offer_fields']) : []), $here('saved', $id)),
                    'refill'   => $this->then(fn () => $this->service->refill($id), $here('refilled', $id)),
                    'price'    => $here('priced', $id, (int) round($this->service->fillPrice($id) * 100)),
                    'prepare'  => $this->then(fn () => $this->service->prepare($id), $here('prepared', $edit, 1)),
                    'publish'  => $here('published', $edit, (int) ($this->service->publish($id, sanitize_text_field(wp_unslash((string) ($_POST['entered'] ?? '')))) !== '')),
                    'reconcile' => $this->reconciled($here),
                    'end'      => $this->then(fn () => $this->service->end($id), $here('ended', $edit, 1)),
                    'withdraw' => $this->then(fn () => $this->service->withdraw($id), $here('withdrawn', $edit)),
                    // A platform row deleted in its offer comes back to the offer.
                    'remove'   => (function () use ($id, $edit, $here): string {
                        $head = $this->service->offer($id)->head();
                        $this->service->remove($id);

                        return $here('removed', $edit > 0 && $head !== $id ? $head : 0);
                    })(),
                    // Stefan 28.12. (Mehrfachangebot): a further platform, a row's own price and highest quantity, a quantity set by hand.
                    'platform_add'  => $here('platform_added', $this->service->addPlatform($id, is_array($_POST['platform_new'] ?? null) ? wp_unslash($_POST['platform_new']) : [])),
                    'platform_save' => $this->then(fn () => $this->service->savePlatform($id, is_array($_POST['platform_fields'] ?? null) ? wp_unslash($_POST['platform_fields']) : []), $here('saved', $edit)),
                    'quantity_set'  => $this->then(fn () => $this->service->quantitySet($id), $here('quantity_set', $edit)),
                    default    => ListPage::fail(__('Unknown action.', 'taxmod-sales')),
                };
            } catch (SalesError $error) {
                ListPage::fail(self::reason($error));
            }
        }, $back);
    }

    private function then(callable $work, string $back): string
    {
        $work();

        return $back;
    }

    private function saveDefaults(\Closure $here): string
    {
        // TRIM (02.12.): numbers trimmed, protected spaces too — DecimalText::typed does it. Nacht-Review 12.12., Nr. 28: an empty
        // field or one that is no number is refused with its name, never saved as a guessed 0.
        $number = static function (string $key, string $name): float {
            $typed = \Taxmod\Core\Renderer\DecimalText::typed(sanitize_text_field(wp_unslash((string) ($_POST[$key] ?? ''))));

            if ($typed === null) {
                /* translators: %s: the name of the field */
                ListPage::fail(sprintf(__('«%s» needs a number (0 if nothing should apply). Nothing saved.', 'taxmod-sales'), $name));
            }

            return (float) $typed;
        };
        OfferService::saveDefaults($number('postage', __('Postage (€)', 'taxmod-sales')), $number('packing', __('Packaging and inserts per piece (€)', 'taxmod-sales')),
            $number('markup', __('Markup per piece (€)', 'taxmod-sales')), $number('postage_step', __('per additional item (€)', 'taxmod-sales')), $number('postage_cap', __('at most (€)', 'taxmod-sales')));
        Channels::saveManualNames(preg_split('~\s*[,;\n]\s*~', wp_unslash((string) ($_POST['manual_channels'] ?? ''))) ?: []);

        return $here('defaults');
    }

    private function reconciled(\Closure $here): string
    {
        $result = $this->service->reconcile();

        if ($result['failed'] !== []) {
            ListPage::fail(sprintf(__('Sync incomplete: %s', 'taxmod-sales'), implode(' · ', $result['failed'])));
        }

        return $here('reconciled', 0, $result['changed'] + $result['ended']);
    }

    private function chosenMaterial(): int
    {
        // D-1723: «Angebot anlegen» in the list «Bereit für den Shop» names its material directly.
        if (absint($_POST['material'] ?? 0) > 0) {
            return absint($_POST['material']);
        }

        $field = $this->service->roles()->field('offer_material');

        try {
            $typed = \Taxmod\WordPress\ModelDoor::shared()->typed($this->service->roles()->node('offer'), is_array($_POST['offer_new'] ?? null) ? wp_unslash($_POST['offer_new']) : []);
        } catch (\Taxmod\Core\Exception\ModelDoorRefused $refused) {
            throw SalesError::fromModel($refused->getMessage());
        }

        return (int) ($typed[$field] ?? 0);
    }

    private function createForm(): string
    {
        $form = 'taxmod-offers-new';
        $s    = $this->service->roles();
        $pick = implode('', array_map('strval', \Taxmod\WordPress\ModelDoor::shared()->controls($s->node('offer'), [$s->field('offer_material')], 'offer_new', $form, 0)));

        return '<form method="post" id="' . esc_attr($form) . '" class="taxmod-offers-new" action="' . esc_url(admin_url('admin-post.php')) . '">'
            . wp_nonce_field(self::NONCE, '_wpnonce', true, false) . self::hidden(['action' => self::ACTION, 'do' => 'create'])
            . '<h3>' . esc_html__('New offer', 'taxmod-sales') . '</h3>' . $pick . ' '
            // Nacht-Review 12.12., D2 (D-1683): no blue button on page level.
            . ListPage::button(__('Create and fill', 'taxmod-sales'), '', false, '', '', '', [], ListPage::ICON_NEW) . '</form> '
            . $this->postButton(['do' => 'reconcile'], __('Sync quantities', 'taxmod-sales'), __('Set the quantity from stock and quota on all prepared and listed offers? Whatever has nothing left is ended or gets the task «remove».', 'taxmod-sales'), 'update');
    }

    /**
     * D-1723: the materials with stock «verkaufsbereit» (sales box or reserved for an offer) without an offer — each with
     * «Angebot anlegen». Freigabe and its way back are the stock's: move into or out of a sales box, reserve or Storno.
     *
     * @param array<int, float>  $ready material → pieces
     * @param array<int, string> $names material → label
     */
    private function readyList(array $ready, array $names): string
    {
        $rows = '';

        foreach ($ready as $material => $pieces) {
            // Review 12.12.2026: Table::list always draws the tick column in the head; without a cell for it the name stood in the
            // 40 px of the ticks and every value one column too far left.
            // Nacht-Review 12.12., Nr. 7 (D-1680): the material is another area — Link::to decides the tab and sets ↗.
            $rows .= '<tr><th scope="row" class="check-column"></th><td>' . Link::to(self::materialUrl($material), $names[$material] ?? '#' . $material) . '</td>'
                . '<td>' . esc_html(self::pieces($pieces)) . '</td>'
                . '<td class="taxmod-acts">' . $this->postButton(['do' => 'create', 'material' => $material], __('Create offer', 'taxmod-sales'), __('Create and fill an offer for this material?', 'taxmod-sales'), ListPage::ICON_NEW, true) . '</td></tr>';
        }

        if ($rows === '') {
            $rows = '<tr class="no-items"><td class="colspanchange" colspan="4">' . esc_html__('Nothing ready for sale without an offer. Stock becomes ready for sale in a sales box or when reserved for an offer.', 'taxmod-sales') . '</td></tr>';
        }

        // G17 (Stefan 21.12.): every list stands under the one bar.
        return Bar::list('') . Table::list([
            [__('Material', 'taxmod-sales')],
            [__('Ready for sale', 'taxmod-sales'), '12%'],
        ], $rows, '', false, '9em');
    }

    private function blocksNotice(): string
    {
        try {
            $count = count($this->service->blocks());
        } catch (SalesError) {
            return '';
        }

        // Stefan 22.12.: the blocks open on their own list in this module, not on the node in the whole tree (D-1666 kept: never the modeller).
        $open = Link::to(self::url(['view' => self::BLOCKS]), __('Edit offer blocks', 'taxmod-sales'));
        $hint = self::placeholderHint();

        if ($count > 0) {
            return '<p>' . esc_html(sprintf(_n('%d offer block', '%d offer blocks', $count, 'taxmod-sales'), $count)) . ($open === '' ? '' : ' · ' . $open) . '</p>' . $hint;
        }

        return '<div class="notice notice-info inline"><p>' . esc_html__('No offer blocks yet. Create the agreed standard texts?', 'taxmod-sales') . ' '
            . $this->postButton(['do' => 'seed'], __('Create standard texts', 'taxmod-sales'), __('Create the standard texts as offer blocks?', 'taxmod-sales'), ListPage::ICON_NEW)
            . ' ' . $open . '</p></div>' . $hint;
    }

    private static function placeholderHint(): string
    {
        return '<p class="description">' . esc_html__('Placeholders:', 'taxmod-sales') . ' <code>' . esc_html(implode(' ', array_map(static fn (string $p): string => '{' . $p . '}', OfferText::PLACEHOLDERS))) . '</code>. '
            . esc_html__('A line whose placeholder stays empty is dropped.', 'taxmod-sales') . '</p>';
    }

    /**
     * Logistik › Angebote › Angebotsbausteine (Stefan 22.12.): every block in its order with name and text as the offer gets it
     * (line by line); the name and the pencil open the record page of the logistics, where «Bearbeiten» changes it (D-1666).
     */
    private function blocksPage(): string
    {
        $screen = __('Offer blocks', 'taxmod-sales');
        $back   = ListPage::button(__('Back to offers', 'taxmod-sales'), self::url([]), false, '', '', '', [], 'arrow-left-alt2');

        try {
            $node   = $this->service->blockNode();
            $blocks = $this->service->blockRows();
        } catch (SalesError $error) {
            return Screen::list($screen, [['html' => $back . '<div class="notice notice-error inline"><p>' . esc_html(self::reason($error)) . '</p></div>']], '', Plugin::VERSION);
        }

        $rows = '';

        foreach ($blocks as $block) {
            $home = (string) apply_filters('taxmod_record_home', null, $block['id'], $node, $node);
            $name = $block['name'] === '' ? '#' . $block['id'] : $block['name'];
            $rows .= '<tr><th scope="row" class="check-column"></th>'
                . '<td>' . esc_html($block['position']) . '</td>'
                . '<td>' . ($home === '' ? esc_html($name) : Link::to($home, $name)) . '</td>'
                . '<td>' . esc_html($block['usage'] === [] ? __('all', 'taxmod-sales') : implode(', ', $block['usage'])) . '</td>'
                . '<td>' . nl2br(esc_html($block['text']), false) . '</td>'
                . '<td class="taxmod-acts">' . ($home === '' ? '' : ListPage::button(__('Edit', 'taxmod-sales'), $home, false, '', '', '', [], ListPage::ICON_EDIT)) . '</td></tr>';
        }

        if ($rows === '') {
            $rows = '<tr class="no-items"><td class="colspanchange" colspan="6">' . esc_html__('No offer blocks yet. Create the agreed standard texts?', 'taxmod-sales') . ' '
                . $this->postButton(['do' => 'seed'], __('Create standard texts', 'taxmod-sales'), __('Create the standard texts as offer blocks?', 'taxmod-sales'), ListPage::ICON_NEW) . '</td></tr>';
        }

        return Screen::list($screen, [['html' => $back . self::placeholderHint() . Bar::list('') . Table::list([
            [__('Position', 'taxmod-sales'), ListPage::FIT],
            [__('Name', 'taxmod-sales'), ListPage::FIT],
            // Stage 2.0 items 66/68: where a block is used — «Angebot», «Angebot Bausatz», «Angebot bestückt»; empty: all.
            [__('Use', 'taxmod-sales'), ListPage::FIT],
            [__('Text', 'taxmod-sales')],
        ], $rows, '', false, '6em')]], '', Plugin::VERSION, hint: __('The standard texts a new offer is filled from, in their order. A line whose placeholder stays empty is dropped from the offer; each block needs its line breaks for that.', 'taxmod-sales'));
    }

    private function channelNotice(): string
    {
        $why = $this->service->channelNotReady();

        return $why === '' ? '' : '<div class="notice notice-warning inline"><p>' . esc_html($why) . '</p></div>';
    }

    /** D-1715: an amount of money in its input with two decimals — «2,90», not «2,9»; ListPage::field shows the site's decimal sign. */
    private static function amount(float|int|string $value): string
    {
        return number_format((float) $value, 2, '.', '');
    }

    private function defaultsForm(): string
    {
        $d = OfferService::defaults();

        return '<form method="post" class="taxmod-offers-defaults" action="' . esc_url(admin_url('admin-post.php')) . '">'
            . wp_nonce_field(self::NONCE, '_wpnonce', true, false) . self::hidden(['action' => self::ACTION, 'do' => 'defaults'])
            . '<p><label>' . esc_html__('Postage (€)', 'taxmod-sales') . ' ' . ListPage::field(InputKind::Decimal, 'postage', self::amount($d['postage'])) . '</label> '
            . '<label>' . esc_html__('Packaging and inserts per piece (€)', 'taxmod-sales') . ' ' . ListPage::field(InputKind::Decimal, 'packing', self::amount($d['packing'])) . '</label> '
            . '<label>' . esc_html__('Markup per piece (€)', 'taxmod-sales') . ' ' . ListPage::field(InputKind::Decimal, 'markup', self::amount($d['markup'])) . '</label></p>'
            . '<p>' . esc_html__('Shipping scale: the postage above applies to the first item.', 'taxmod-sales') . ' '
            . '<label>' . esc_html__('per additional item (€)', 'taxmod-sales') . ' ' . ListPage::field(InputKind::Decimal, 'postage_step', self::amount($d['postage_step'])) . '</label> '
            . '<label>' . esc_html__('at most (€)', 'taxmod-sales') . ' ' . ListPage::field(InputKind::Decimal, 'postage_cap', self::amount($d['postage_cap'])) . '</label></p>'
            . '<p><label>' . esc_html__('Channels without an interface (comma separated; name as the company on the offer)', 'taxmod-sales') . ' '
            . ListPage::field(InputKind::Line, 'manual_channels', implode(', ', Channels::manualNames())) . '</label> '
            // Stefan 22.12.: the one save button — the diskette, grey until something here changed (G28).
            . ControlMarkup::button(Control::saving('submit', '1', __('Save', 'taxmod-sales'), __('Save', 'taxmod-sales'))) . '</p></form>';
    }

    /** @param list<Offer> $shown */
    private function list(array $shown, string $tab): string
    {
        $count  = sprintf(_n('%d offer', '%d offers', count($shown), 'taxmod-sales'), count($shown));
        $bulk   = match ($tab) {
            // Nacht-Review 12.12., Nr. 19: the row acts that make sense for many stand in the bar too — «Aktualisieren» is the
            // row's «Bei … aktualisieren» (prepare once more), «Löschen» its «Angebot löschen» (drafts only).
            Offer::DRAFT  => [self::BULK_PREPARE => __('Prepare', 'taxmod-sales'), self::BULK_REMOVE => self::bulkRemove()],
            Offer::LISTED => [self::BULK_PREPARE => __('Update', 'taxmod-sales'), self::BULK_END => __('End', 'taxmod-sales')],
            Offer::PREPARED => [self::BULK_PUBLISH => self::bulkPublish(), self::BULK_PREPARE => __('Update', 'taxmod-sales'), self::BULK_WITHDRAW => __('Back to draft', 'taxmod-sales')],
            default       => [self::BULK_PREPARE => __('Prepare / update', 'taxmod-sales'), self::BULK_PUBLISH => self::bulkPublish(), self::BULK_WITHDRAW => __('Back to draft', 'taxmod-sales'), self::BULK_END => __('End', 'taxmod-sales'),
                self::BULK_REMOVE => self::bulkRemove()],
        };
        // D-1545: the offers come page by page through the one building block; the count names them all.
        $page   = ListPage::paged('sales-offers-' . $tab, $shown, static fn (array $query): string => self::url(['tab' => $tab] + $query));
        $shown  = $page['rows'];
        $html   = '<input type="hidden" name="tab" value="' . esc_attr($tab) . '" form="' . esc_attr(self::FORM) . '">'
            . Bar::bulk(self::FORM, self::NONCE, $bulk, $count, '', true, pages: $page['pages']);
        $labels = $this->service->materialLabels($shown);
        $names  = self::stateNames();
        $rows   = '';

        foreach ($shown as $offer) {
            $material = $offer->material === null ? '—' : Link::to(self::materialUrl($offer->material), $labels[$offer->material] ?? '#' . $offer->material);
            $channel  = $this->channel($offer);
            $members  = $this->groups[$offer->id] ?? [$offer];
            $others   = implode('', array_map(fn (Offer $m): string => '<br><span class="description">+ ' . esc_html($this->channel($m)?->label() ?? '?') . ': '
                . esc_html($names[$m->state()]) . '</span>', array_slice($members, 1)));

            $rows .= ListPage::row(self::FORM, (string) $offer->id, [
                '<a href="' . esc_url(self::url(['offer' => $offer->id])) . '">' . esc_html($offer->title !== '' ? $offer->title : '#' . $offer->id) . '</a>',
                esc_html($channel?->label() ?? '?'),
                $material,
                esc_html(self::pieces($offer->count)),
                $offer->price === null ? '—' : esc_html(ListPage::money($offer->price)),
                $offer->postage === null ? '—' : esc_html(ListPage::money($offer->postage)),
                esc_html($names[$offer->state()]) . $this->listingLink($offer, $channel) . $others,
            ], $this->buttons($offer, $tab), '');
        }

        if ($rows === '') {
            $rows = '<tr class="no-items"><td class="colspanchange" colspan="9">' . esc_html__('No offers.', 'taxmod-sales') . '</td></tr>';
        }

        return $html . Table::list([
            [__('Title', 'taxmod-sales')],
            [__('Platform', 'taxmod-sales'), '9%'],
            [__('Material', 'taxmod-sales'), '18%'],
            [__('Quantity', 'taxmod-sales'), '7%'],
            [__('Price', 'taxmod-sales'), '9%'],
            [__('Postage', 'taxmod-sales'), '9%'],
            [__('Status', 'taxmod-sales'), '18%'],
        ], $rows, '', false, '9em');
    }

    /**
     * The main step of a row is the blue button (UI 03.12.); its way back beside it (D-1611). `$editing`: drawn in the offer's
     * editor — the act comes back there (Nacht-Review 12.12., Nr. 8), and no button is blue, because the editor's bar is page
     * level, not a row (D-1683).
     */
    private function buttons(Offer $offer, string $tab, bool $editing = false): string
    {
        $f       = ['offer' => $offer->id, 'tab' => $tab] + ($editing ? ['editing' => 1] : []);
        $channel = $this->channel($offer);
        $main    = ! $editing;
        $remove  = fn (): string => $this->postButton($f + ['do' => 'remove'], __('Delete offer', 'taxmod-sales'), sprintf(__('Delete offer «%s»?', 'taxmod-sales'), $offer->title), ListPage::ICON_DELETE);

        if ($channel === null) {
            // Nacht-Review 12.12., Nr. 13: a draft goes without its channel too; what stands at a channel needs that channel first.
            return ListPage::iconButton('warning', __('Channel unknown', 'taxmod-sales'), disabled: __('No channel is active for the company in the field «Channel».', 'taxmod-sales'))
                . ($offer->state() === Offer::DRAFT ? $remove()
                    : ListPage::iconButton(ListPage::ICON_UNDO, __('Withdraw', 'taxmod-sales'), disabled: __('Withdrawing only works once the channel is active again: activate its plugin or enter it under «Channels without an interface».', 'taxmod-sales')));
        }

        $at = $channel->label();
        // Grey with the reason as tooltip while the channel cannot list (not connected, keys missing), UI 03.12.
        $no = $this->notReady[$channel->key()] ??= $channel->notReady();

        if (! $channel->automatic()) {
            return match ($offer->state()) {
                Offer::DRAFT => $this->postButton($f + ['do' => 'prepare'], sprintf(__('Prepare for %s', 'taxmod-sales'), $at), sprintf(__('Generate the text for %s and create the task «list»?', 'taxmod-sales'), $at), 'cloud-upload', $main)
                    . $remove(),
                Offer::PREPARED => $this->enteredForm($offer, $f, $at, $main)
                    . $this->postButton($f + ['do' => 'withdraw'], __('Back to draft', 'taxmod-sales'), __('Withdraw the task «list»? The offer becomes a draft again.', 'taxmod-sales'), ListPage::ICON_UNDO),
                Offer::LISTED => $this->postButton($f + ['do' => 'end'], sprintf(__('Removed at %s', 'taxmod-sales'), $at), sprintf(__('Did you remove the offer at %s? It stays prepared and can be listed again.', 'taxmod-sales'), $at), ListPage::ICON_UNDO, $main && $offer->count < 1),
                default => '',
            };
        }

        return match ($offer->state()) {
            Offer::DRAFT => $this->postButton($f + ['do' => 'prepare'], sprintf(__('Prepare at %s', 'taxmod-sales'), $at), sprintf(__('Create «%1$s» unpublished at %2$s?', 'taxmod-sales'), $offer->title, $at), 'cloud-upload', $main, disabled: $no)
                . $remove(),
            Offer::PREPARED => $this->postButton($f + ['do' => 'publish'], sprintf(__('List at %s', 'taxmod-sales'), $at), $this->publishQuestion($offer, $at), 'megaphone', $main, disabled: $no)
                . $this->postButton($f + ['do' => 'prepare'], sprintf(__('Update at %s', 'taxmod-sales'), $at), sprintf(__('Overwrite the offer at %s with the current state?', 'taxmod-sales'), $at), 'update', disabled: $no)
                . $this->postButton($f + ['do' => 'withdraw'], sprintf(__('Withdraw at %s', 'taxmod-sales'), $at), sprintf(__('Delete the prepared offer at %s? Here it stays as a draft.', 'taxmod-sales'), $at), ListPage::ICON_UNDO, disabled: $no),
            Offer::LISTED => $this->postButton($f + ['do' => 'prepare'], sprintf(__('Update at %s', 'taxmod-sales'), $at), sprintf(__('Overwrite the running offer at %s with text, price and quantity from here?', 'taxmod-sales'), $at), 'update', $main, disabled: $no)
                . $this->postButton($f + ['do' => 'end'], __('End offer', 'taxmod-sales'), sprintf(__('End the offer at %s? It stays prepared and can be listed again.', 'taxmod-sales'), $at), ListPage::ICON_UNDO, disabled: $no),
            default => '',
        };
    }

    /**
     * By hand: where he posted it (address or number), then «Eingestellt». Nacht-Review 12.12., Nr. 17 (K3): the field stands in
     * the shared dialog behind the row's button, not as a text field in the row.
     *
     * @param array<string, string|int> $fields the offer, its tab and whether the editor asked
     */
    private function enteredForm(Offer $offer, array $fields, string $at, bool $main): string
    {
        // An offer may stand in the tasks and in the list: every dialog and its form get an id of their own.
        $form  = 'taxmod-offer-entered-' . $offer->id . '-' . ++$this->enteredDialogs;
        /* translators: %s: channel */
        $label = sprintf(__('Listed at %s', 'taxmod-sales'), $at);
        /* translators: %s: channel */
        $body  = '<label class="taxmod-block">' . esc_html(sprintf(__('Address or number at %s', 'taxmod-sales'), $at)) . '<br>'
            . ListPage::field(InputKind::Line, 'entered', '', ['required' => true, 'size' => '40', 'form' => $form]) . '</label>';

        return '<form method="post" id="' . esc_attr($form) . '" class="taxmod-acts" action="' . esc_url(admin_url('admin-post.php')) . '"' . \TaxmodSales\WordPress\Plugin::leaves() . '>'
            . wp_nonce_field(self::NONCE, '_wpnonce', true, false) . self::hidden(['action' => self::ACTION, 'do' => 'publish'] + $fields)
            . ListPage::dialogAction($form . '-dialog', $label, $label, $body, 'go', '1', __('Listed', 'taxmod-sales'), $form, 'yes', primary: $main)
            . '</form>';
    }

    /**
     * The tasks of the channels without an interface (Shop S2): post the text, or take a sold-out offer down.
     *
     * @param list<array{offer: Offer, channel: Channel, task: string}> $tasks
     */
    private function taskList(array $tasks): string
    {
        $out = '';

        foreach ($tasks as ['offer' => $offer, 'channel' => $channel, 'task' => $task]) {
            $title = '<a href="' . esc_url(self::url(['offer' => $offer->id])) . '">' . esc_html($offer->title) . '</a>';

            if ($task === 'post') {
                $out .= '<div class="taxmod-offer-task"><p><strong>' . esc_html(sprintf(__('List at %s', 'taxmod-sales'), $channel->label())) . ':</strong> ' . $title
                    . ' · ' . esc_html(sprintf(__('%1$s pieces at %2$s, shipping %3$s', 'taxmod-sales'), ListPage::number($this->service->showing($offer), 0), ListPage::money((float) $offer->price), $offer->postage === null ? '—' : ListPage::money($offer->postage))) . '</p>'
                    . self::copyBox($this->service->channelText($offer)) . '<p>' . $this->buttons($offer, '') . '</p></div>';
            } elseif ($task === 'quantity') {
                /* translators: 1: platform, 2: pieces */
                $out .= '<div class="taxmod-offer-task"><p><strong>' . esc_html(sprintf(__('Set quantity at %1$s to %2$s', 'taxmod-sales'), $channel->label(), ListPage::number($this->service->showing($offer), 0))) . ':</strong> ' . $title
                    . $this->listingLink($offer, $channel) . ' · ' . esc_html__('sold elsewhere', 'taxmod-sales') . '</p>'
                    . '<p>' . $this->quantityButton($offer, []) . '</p></div>';
            } else {
                $out .= '<div class="taxmod-offer-task"><p><strong>' . esc_html(sprintf(__('Remove at %s', 'taxmod-sales'), $channel->label())) . ':</strong> ' . $title
                    . $this->listingLink($offer, $channel) . ' · ' . esc_html__('nothing free any more (sold or reserved elsewhere)', 'taxmod-sales') . '</p>'
                    . '<p>' . $this->buttons($offer, '') . '</p></div>';
            }
        }

        return $out;
    }

    /** The finished text to copy into a forum or a classified ad. */
    private static function copyBox(string $text): string
    {
        return ListPage::field(InputKind::Code, 'taxmod_offer_bbcode', $text, ['rows' => '8', 'label' => __('Text to copy', 'taxmod-sales')]);
    }

    private function channel(Offer $offer): ?Channel
    {
        try {
            return $this->service->channelOf($offer);
        } catch (SalesError) {
            return null;
        }
    }

    private function listingLink(Offer $offer, ?Channel $channel): string
    {
        if ($offer->listing === '') {
            return '';
        }

        $address = $channel?->listingAddress($offer->listing) ?? '';

        // Nacht-Review 12.12., Nr. 7/30: no target set by hand — Link::to opens a foreign site in a new tab and says so (↗).
        return $address === '' ? ' ' . esc_html($offer->listing) : ' ' . Link::to($address, $offer->listing);
    }

    /** D-978: the question before listing names price, postage and quantity. */
    private function publishQuestion(Offer $offer, string $at): string
    {
        // Stefan 07.12.: the shipping methods offered, each with today's postage; without any, the offer's postage.
        $methods = OfferText::methods($this->service->methodsOf($offer->methods));
        $postage = $methods !== '' ? $methods : ($offer->postage === null ? '—' : ListPage::money($offer->postage));

        /* translators: 1: title, 2: channel, 3: quantity, 4: price, 5: postage */
        return sprintf(__('List «%1$s» at %2$s now? %3$s pieces at %4$s, shipping %5$s.', 'taxmod-sales'), $offer->title, $at, ListPage::number($offer->count, 0),
            ListPage::money((float) $offer->price), $postage);
    }

    /**
     * One offer: its fields with the modeller's controls, the text as eBay will show it, and what eBay would refuse. Nacht-Review
     * 12.12., Nr. 18 (D-1665, D-1308): the page kind «Satz» — status, the bar with ← first, then 💾 and the offer's steps, the
     * form below; no «Speichern» under the form and no text link back.
     */
    private function editor(Offer $offer): string
    {
        $form      = 'taxmod-offer-' . $offer->id;
        $offending = $this->service->offending($offer);
        $missing   = $offer->missing();
        $names     = self::stateNames();
        $channel   = $this->channel($offer);
        $at        = $channel?->label() ?? '?';
        $address   = $offer->listing === '' ? '' : ($channel?->listingAddress($offer->listing) ?? '');
        $own       = $this->service->ownText($offer);
        $details   = self::message()
            . ($offending === [] ? '' : '<div class="notice notice-error inline"><p>' . esc_html(sprintf(__('%s allows no addresses in the offer (D-1690):', 'taxmod-sales'), $at)) . ' <code>' . esc_html(implode(', ', $offending)) . '</code></p></div>')
            . ($missing === [] ? '' : '<div class="notice notice-warning inline"><p>' . esc_html(sprintf(__('Still missing for %1$s: %2$s', 'taxmod-sales'), $at, implode(', ', array_map(self::missingName(...), $missing)))) . '</p>' . $this->priceButton($offer) . '</div>')
            . '<form method="post" id="' . esc_attr($form) . '" class="taxmod-offer-form" action="' . esc_url(admin_url('admin-post.php')) . '">'
            . wp_nonce_field(self::NONCE, '_wpnonce', true, false) . self::hidden(['action' => self::ACTION, 'do' => 'save', 'offer' => $offer->id, 'editing' => 1])
            . ListPage::form($this->rows($offer, $form, $own)) . '</form>'
            . $this->platforms($offer)
            . ($channel === null || $channel->automatic() ? '' : '<h3>' . esc_html(sprintf(__('Text for %s (BBCode)', 'taxmod-sales'), $at)) . '</h3>' . self::copyBox($this->service->channelText($offer)));

        return Screen::record(__('Offers', 'taxmod-sales'), [
            'kind'      => __('Offer', 'taxmod-sales'),
            'name'      => $offer->title !== '' ? $offer->title : '#' . $offer->id,
            'back'      => self::url([]),
            'backLabel' => __('Offers', 'taxmod-sales'),
            'status'    => StatusBar::status(array_map(static fn (string $state): array => [$state, $names[$state]], Offer::STATES), $offer->state()),
            // Stefan 2026-12-18: the head every record page has — channel, price, quantity; an offer has no pictures of its own, so
            // its material's stand in (his choice: the pictures of what it refers to).
            'head'      => [
                'record'   => $offer->id,
                'facts'    => [
                    /* translators: %s: channel */
                    // Stefan 22.12.: an empty «Kanal» means eBay (Shop S2) — the head says it is the default, so the empty field is no riddle.
                    [__('Channel', 'taxmod-sales'), esc_html($at) . ($offer->company === null && $channel !== null ? ' ' . esc_html__('(default, field «Channel» empty)', 'taxmod-sales') : '')
                        . ($address === '' ? '' : ' · ' . Link::to($address, sprintf(__('view at %s', 'taxmod-sales'), $at)))],
                    [__('Price', 'taxmod-sales'), $offer->price === null ? '—' : esc_html(ListPage::money($offer->price))],
                    [__('Quantity', 'taxmod-sales'), esc_html(ListPage::number($offer->count, 0))],
                ],
                'pictures' => $offer->material === null ? [] : [$offer->material],
            ],
            'bar'       => Bar::buttons([
                // The diskette first (D-1308); it sends the form below. Not blue: the bar is page level (D-1683). Stefan 22.12. (offer
                // 130083): the renderer's save button — the diskette alone, grey until the form changed — like the Wareneingang (G28).
                ControlMarkup::button(Control::saving('submit', '1', __('Save', 'taxmod-sales'), __('Save', 'taxmod-sales'), form: $form)),
                // Stefan 28.12.2026: the question only when the text was written by hand; an untouched text is just filled again.
                $this->postButton(['do' => 'refill', 'offer' => $offer->id, 'editing' => 1], __('Refill text from blocks', 'taxmod-sales'),
                    $own ? __('Refill the text from the offer blocks? Your changes to the text will be lost.', 'taxmod-sales') : '', 'update')
                    // Stefan 28.12. (Mehrfachangebot): the steps of each platform stand in its row of «Plattformen».
                    . ($this->service->canPlatforms() ? '' : ' ' . $this->buttons($offer, '', true)),
            ]),
            'details'   => $details,
        ], Plugin::VERSION);
    }

    /**
     * Stefan 28.12. (Mehrfachangebot, sketch «Kopf und Fuß»): the platforms of the offer, one row each — the offer's own platform
     * first, then the further ones. Price «wie oben» unless the row has its own; the pieces it shows (its share, never more than
     * there are, {@see \TaxmodSales\Core\Channel\Allocation::shares()}); status, number and the steps of that platform.
     */
    private function platforms(Offer $offer): string
    {
        if (! $this->service->canPlatforms()) {
            return '';
        }

        $names = self::stateNames();
        $rows  = '';

        foreach ($this->service->members($offer->id) as $member) {
            $channel = $this->channel($member);
            $price   = $member->main === null || ! $member->ownPrice
                ? '<span class="description">' . esc_html__('as above', 'taxmod-sales') . '</span>'
                : esc_html(ListPage::money((float) $member->price)) . ' <span class="description">(' . esc_html__('own', 'taxmod-sales') . ')</span>';
            $cap     = $member->cap === null ? '' : ' <span class="description">(' . esc_html(sprintf(__('at most %s', 'taxmod-sales'), ListPage::number($member->cap, 0))) . ')</span>';
            $rows   .= '<tr><td>' . esc_html($channel?->label() ?? '?') . ($channel !== null && ! $channel->automatic() ? ' <span class="description">(' . esc_html__('by hand', 'taxmod-sales') . ')</span>' : '') . '</td>'
                . '<td>' . $price . '</td>'
                . '<td>' . esc_html(ListPage::number($this->service->showing($member), 0)) . $cap . '</td>'
                . '<td>' . esc_html($names[$member->state()]) . '</td>'
                . '<td>' . ($member->listing !== '' ? trim($this->listingLink($member, $channel)) : ($member->ebayOffer !== '' && $member->ebayOffer !== 'manual' ? esc_html($member->ebayOffer) : '—')) . '</td>'
                . '<td class="taxmod-right">' . $this->platformEdit($member) . ' ' . $this->buttons($member, '', true) . '</td></tr>';
        }

        $add  = 'taxmod-offer-platform-' . $offer->id;
        $body = '<label class="taxmod-block">' . esc_html__('Platform', 'taxmod-sales') . '<br>' . $this->service->newPlatformControl($add) . '</label>'
            . '<p class="description">' . esc_html__('Material, quantity, price, text and pictures come from the offer. A platform without an interface shows at most 1 piece; the pieces shown never add up to more than are free.', 'taxmod-sales') . '</p>';
        $form = '<form method="post" id="' . esc_attr($add) . '" class="taxmod-acts" action="' . esc_url(admin_url('admin-post.php')) . '"' . \TaxmodSales\WordPress\Plugin::leaves() . '>'
            . wp_nonce_field(self::NONCE, '_wpnonce', true, false) . self::hidden(['action' => self::ACTION, 'do' => 'platform_add', 'offer' => $offer->id, 'editing' => 1])
            . ListPage::dialogAction($add . '-dialog', __('Add platform', 'taxmod-sales'), __('Add platform', 'taxmod-sales'), $body, 'go', '1', __('Add', 'taxmod-sales'), $add, 'plus-alt2')
            . '</form>';

        return '<h3>' . esc_html__('Platforms', 'taxmod-sales') . '</h3>'
            . Table::list([
                [__('Platform', 'taxmod-sales'), '14%'],
                [__('Price', 'taxmod-sales'), '14%'],
                [__('Pieces shown', 'taxmod-sales'), '12%'],
                [__('Status', 'taxmod-sales'), '12%'],
                [__('Offer number', 'taxmod-sales')],
            ], $rows, '', false, '14em', false)
            . '<p>' . $form . '</p>';
    }

    /** A platform row's own price (further platforms only) and highest quantity, in a dialog with the modeller's controls. */
    private function platformEdit(Offer $member): string
    {
        $form     = 'taxmod-offer-platform-edit-' . $member->id;
        $controls = $this->service->platformControls($member, $form);

        if ($controls === []) {
            return '';
        }

        $body = '';

        foreach ($controls as $control) {
            $body .= '<p>' . $control . '</p>';
        }

        $body .= '<p class="description">' . esc_html__('Empty price: the price of the offer. Empty highest quantity: all that is free.', 'taxmod-sales') . '</p>';
        $edit  = __('Price and highest quantity', 'taxmod-sales');

        return '<form method="post" id="' . esc_attr($form) . '" class="taxmod-acts" action="' . esc_url(admin_url('admin-post.php')) . '"' . \TaxmodSales\WordPress\Plugin::leaves() . '>'
            . wp_nonce_field(self::NONCE, '_wpnonce', true, false) . self::hidden(['action' => self::ACTION, 'do' => 'platform_save', 'offer' => $member->id, 'editing' => 1])
            . ListPage::dialogAction($form . '-dialog', $edit, $edit, $body, 'go', '1', __('Save', 'taxmod-sales'), $form, ListPage::ICON_EDIT)
            . '</form>';
    }

    /** By hand (task «Menge anpassen»): he set the quantity at the platform. */
    private function quantityButton(Offer $offer, array $fields): string
    {
        $at = $this->channel($offer)?->label() ?? '?';

        /* translators: 1: platform, 2: pieces */
        return $this->postButton($fields + ['do' => 'quantity_set', 'offer' => $offer->id], sprintf(__('Quantity set at %s', 'taxmod-sales'), $at),
            sprintf(__('Did you set the quantity at %1$s to %2$s?', 'taxmod-sales'), $at, ListPage::number($this->service->showing($offer), 0)), 'yes', true);
    }

    /** Stefan 07.12.: an offer without a price takes the proposed one from the purchase price (EK) — grey with the reason when none is known. */
    private function priceButton(Offer $offer): string
    {
        if ($offer->price !== null || $offer->state() !== Offer::DRAFT) {
            return '';
        }

        $price = $offer->material === null ? null : $this->service->suggestedPrice($offer->material);
        // Nacht-Review 12.12., Nr. 33: money through the one formatter (site language), never a sign built in by hand.
        /* translators: %s: the price with its currency */
        $label = $price === null ? __('Take price from purchase price', 'taxmod-sales') : sprintf(__('Take price from purchase price (%s)', 'taxmod-sales'), ListPage::money($price));

        /* translators: %s: the price with its currency */
        return '<p>' . $this->postButton(['do' => 'price', 'offer' => $offer->id, 'editing' => 1], $label, sprintf(__('Take price %s (purchase price + packaging + markup, to ,90)?', 'taxmod-sales'), $price === null ? '?' : ListPage::money($price)),
            'money-alt', false, $price === null ? __('No purchase price is known for the material (lot without value, order item without price).', 'taxmod-sales') : '') . '</p>';
    }

    /**
     * Stefan 28.12.2026 (offer 147582): most offers keep the text the blocks give, so the form shows the text as eBay will — the
     * row «Vorschau», in the field column — and the description field only after «Anpassen» (assets/offer-preview.js), or open
     * from the start when the text is already his own. While typed, the preview follows.
     *
     * @return list<array{label: string, control: string}>
     */
    private function rows(Offer $offer, string $form, bool $own): array
    {
        $script = 'assets/offer-preview.js';
        $base   = dirname(__DIR__, 3) . '/wp_tax_log_sales.php';
        wp_enqueue_script('taxmod-sales-offer-preview', plugins_url($script, $base), [], (string) (@filemtime(dirname(__DIR__, 3) . '/' . $script) ?: Plugin::VERSION), true);
        wp_enqueue_style('taxmod-sales-offers', plugins_url('assets/offers.css', $base), [], (string) (@filemtime(dirname(__DIR__, 3) . '/assets/offers.css') ?: Plugin::VERSION));

        $text = $this->service->textField();
        $rows = [];

        foreach ($this->service->controls($offer->id, $form) as $row) {
            if ((string) ($row['field'] ?? '') === $text) {  // «Porto ab» is a shown row without a field
                $row['control'] = '<div class="taxmod-offer-text"' . ($own ? '' : ' hidden') . '>' . $row['control'] . '</div>';
            }
            $rows[] = ['label' => $row['label'], 'control' => $row['control']];
        }

        $rows[] = ['label' => __('Preview', 'taxmod-sales'), 'control' => '<div class="taxmod-offer-preview" data-taxmod-preview-of="' . esc_attr($text) . '">'
            . self::preview($offer->text) . '</div>'
            . ($own ? '' : ListPage::iconButton(ListPage::ICON_EDIT, __('Adapt text', 'taxmod-sales'), action: 'taxmod-offer-adapt'))];

        return $rows;
    }

    /** The text as eBay will show it: paragraphs, **bold**, «- » lists — the same rules as the eBay module. */
    private static function preview(string $text): string
    {
        $out = '';

        foreach (preg_split('~\R{2,}~', trim($text)) ?: [] as $block) {
            $lines = array_values(array_filter(array_map('trim', explode("\n", $block)), static fn (string $l): bool => $l !== ''));
            $bold  = static fn (string $l): string => (string) preg_replace('~\*\*(.+?)\*\*~u', '<strong>$1</strong>', esc_html($l));

            if ($lines !== [] && array_filter($lines, static fn (string $l): bool => ! str_starts_with($l, '- ')) === []) {
                $out .= '<ul>' . implode('', array_map(static fn (string $l): string => '<li>' . $bold(substr($l, 2)) . '</li>', $lines)) . '</ul>';
            } elseif ($lines !== []) {
                $out .= '<p>' . implode('<br>', array_map($bold, $lines)) . '</p>';
            }
        }

        return $out;
    }

    /**
     * A one-button form that asks first in the shared dialog (K3).
     *
     * @param array<string, string|int> $fields
     */
    private function postButton(array $fields, string $label, string $question, string $icon, bool $primary = false, string $disabled = ''): string
    {
        if ($disabled !== '') {
            return ListPage::iconButton($icon, $label, disabled: $disabled, primary: $primary);
        }

        // F62 (Stefan 28.12.2026): a step of the offer asks first while its edited text, price or fields are unsaved.
        return '<form method="post" class="taxmod-acts" action="' . esc_url(admin_url('admin-post.php')) . '"' . \TaxmodSales\WordPress\Plugin::leaves() . ($question === '' ? '' : ' ' . ListPage::confirm($question)) . '>'
            . wp_nonce_field(self::NONCE, '_wpnonce', true, false) . self::hidden(['action' => self::ACTION] + $fields)
            . ListPage::iconButton($icon, $label, primary: $primary) . '</form>';
    }

    /** @param array<string, string|int> $fields */
    private static function hidden(array $fields): string
    {
        $out = '';

        foreach ($fields as $name => $value) {
            $out .= '<input type="hidden" name="' . esc_attr($name) . '" value="' . esc_attr((string) $value) . '">';
        }

        return $out;
    }

    private static function reason(SalesError $error): string
    {
        return match ($error->reason) {
            'nothing_chosen'   => __('No material chosen.', 'taxmod-sales'),
            'offer_incomplete' => sprintf(__('Still missing for the channel: %s', 'taxmod-sales'), implode(', ', array_map(self::missingName(...), explode(', ', $error->detail)))),
            /* translators: %s: the shipping methods without a price */
            'shipping_without_price' => sprintf(__('No price for the shipping method: %s. Enter the price (Settings › Shipping) or untick the method; otherwise it would go to the platform as 0,00 €.', 'taxmod-sales'), $error->detail),
            'offer_state'      => sprintf(__('Not possible in status «%s».', 'taxmod-sales'), self::stateNames()[$error->detail] ?? $error->detail),
            'no_offer_model'   => __('The offers model is not installed yet.', 'taxmod-sales'),
            'no_channel'       => __('The eBay module cannot list offers yet (update wp_tax_api_ebay).', 'taxmod-sales'),
            'unknown_channel'  => sprintf(__('No channel is active for «%s»: activate the channel\'s plugin or enter it under «Channels without an interface».', 'taxmod-sales'), $error->detail),
            /* translators: %s: the offer's record number */
            'no_such_offer'    => sprintf(__('Offer %s does not exist.', 'taxmod-sales'), $error->detail),
            'has_platforms'    => __('The offer still has further platforms. Delete them first (in the table «Platforms»).', 'taxmod-sales'),
            'platform_twice'   => __('The offer already runs on this platform.', 'taxmod-sales'),
            // Nacht-Review 12.12.: whatever else the module refuses, in the reader's words (the core speaks English).
            default            => SalesPage::reason($error),
        };
    }

    private static function missingName(string $key): string
    {
        return match ($key) {
            'title'    => __('Title', 'taxmod-sales'),
            'material' => __('Material', 'taxmod-sales'),
            'count'    => __('Quantity', 'taxmod-sales'),
            'price'    => __('Price', 'taxmod-sales'),
            'text'     => __('Text', 'taxmod-sales'),
            default    => $key,
        };
    }

    public static function message(): string
    {
        $n    = absint($_GET['n'] ?? 0);
        $text = match (sanitize_key((string) ($_GET['msg'] ?? ''))) {
            'created'   => __('Offer created and filled. Price = cost + packaging + markup, rounded to ,90 – please check.', 'taxmod-sales'),
            'seeded'    => sprintf(_n('%d offer block created.', '%d offer blocks created.', $n, 'taxmod-sales'), $n),
            'defaults'  => __('Defaults saved.', 'taxmod-sales'),
            'saved'     => __('Offer saved.', 'taxmod-sales'),
            'refilled'  => __('Text refilled.', 'taxmod-sales'),
            /* translators: %s: the price with its currency */
            'priced'    => sprintf(__('Price taken from purchase price: %s – please check; «Refill text» puts it in the text.', 'taxmod-sales'), ListPage::money($n / 100)),
            'prepared'  => sprintf(_n('%d offer prepared.', '%d offers prepared.', $n, 'taxmod-sales'), $n),
            'published' => __('Offer listed.', 'taxmod-sales'),
            'listed'    => sprintf(_n('%d offer listed.', '%d offers listed.', $n, 'taxmod-sales'), $n),
            'reconciled' => sprintf(_n('Sync: %d offer adjusted.', 'Sync: %d offers adjusted.', $n, 'taxmod-sales'), $n),
            'ended'     => sprintf(_n('%d offer ended.', '%d offers ended.', $n, 'taxmod-sales'), $n),
            'withdrawn' => $n === 0 ? __('Offer withdrawn.', 'taxmod-sales') : sprintf(_n('%d offer back to draft.', '%d offers back to draft.', $n, 'taxmod-sales'), $n),
            /* translators: %d: number of offers */
            'removed'   => $n < 2 ? __('Offer deleted.', 'taxmod-sales') : sprintf(__('%d offers deleted.', 'taxmod-sales'), $n),
            'platform_added' => __('Platform added. Prepare it in its row.', 'taxmod-sales'),
            'quantity_set'   => __('Quantity at the platform noted.', 'taxmod-sales'),
            default     => '',
        };

        return Bulk::notice() . ($text === '' || Bulk::nothingDone() ? '' : '<div class="notice notice-success"><p>' . esc_html($text) . '</p></div>');
    }

    /** @return array<string, string> */
    private static function stateNames(): array
    {
        return [
            Offer::DRAFT    => __('Draft', 'taxmod-sales'),
            Offer::PREPARED => __('Prepared', 'taxmod-sales'),
            Offer::LISTED   => __('Listed', 'taxmod-sales'),
        ];
    }

    private function tab(): string
    {
        $tab = sanitize_key((string) ($_GET['tab'] ?? ''));

        return in_array($tab, [...Offer::STATES, self::ALL, self::READY], true) ? $tab : self::ALL;
    }

    /** D-1667 (Nacht-Review 12.12., Nr. 23): an offer counts pieces (its field holds «Stück»), so the number says so. */
    private static function pieces(float $count): string
    {
        /* translators: %s: a number of pieces */
        return sprintf(__('%s pcs', 'taxmod-sales'), ListPage::number($count, 0));
    }

    /**
     * The bulk action «Löschen» with its right and what happens (D-1693 (3)).
     *
     * @return array{0: string, 1: string, 2: string}
     */
    private static function bulkRemove(): array
    {
        return [__('Delete', 'taxmod-sales'), SalesRights::SELL, __('Only drafts are deleted; whatever is prepared or listed stays and is reported as not done.', 'taxmod-sales')];
    }

    /**
     * The bulk action «Einstellen» (2.0 item 65): it puts the offers live at their channel, so it says so before.
     *
     * @return array{0: string, 1: string, 2: string}
     */
    private static function bulkPublish(): array
    {
        return [__('List', 'taxmod-sales'), SalesRights::SELL, __('The ticked prepared offers go live at their channel now. Drafts, listed offers and channels that need a typed address are reported as not done.', 'taxmod-sales')];
    }

    /** A material opens in the logistics' material view (links rule 29.11./01.12.). */
    public static function materialUrl(int $material): string
    {
        return add_query_arg(['page' => 'taxmod-stock', 'tab' => 'material', 'thing' => $material, 'view' => 'bestand'], admin_url('admin.php'));
    }

    /** @param array<string, string|int> $args */
    public static function url(array $args): string
    {
        return add_query_arg(array_filter(['page' => 'taxmod-lager-modul', 'module' => self::SLUG] + $args, static fn ($v): bool => $v !== '' && $v !== 0), admin_url('admin.php'));
    }
}
