<?php declare(strict_types=1);

namespace TaxmodSales\WordPress\Admin;

use Taxmod\WordPress\Admin\Bar;
use Taxmod\WordPress\Admin\Link;
use Taxmod\WordPress\Admin\Screen;
use Taxmod\WordPress\Admin\Table;
use Taxmod\Core\Description\InputKind;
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

    /** @var list<string> */
    public const ACTIONS = [self::ACTION, self::BULK_PREPARE, self::BULK_END, self::BULK_WITHDRAW, self::BULK_REMOVE];

    private const NONCE = 'taxmod_offers';
    private const FORM = 'taxmod-offers-bulk';
    private const ALL = 'all';
    /** D-1723: the materials «Bereit für den Shop» — ready stock, no offer yet. */
    private const READY = 'ready';

    /** Why a channel cannot list now, '' when it can; read once per channel and page. @var array<string, string> */
    private array $notReady = [];

    /** The dialogs «Bei … eingestellt» drawn so far: an offer may stand in the tasks and in the list, each needs its own id. */
    private int $enteredDialogs = 0;

    public function __construct(private readonly OfferService $service = new OfferService())
    {
    }

    public function render(): string
    {
        $screen  = __('Angebote', 'taxmod-sales');
        $hint    = __('Ein Angebot ist ein Material zu einem Preis auf einem Kanal (Feld «Kanal», leer = eBay). «Anlegen» füllt Titel, Anzahl aus dem Bestand, Porto und den Text aus den Angebotsbausteinen; den Text kannst du danach ändern. «Vorbereiten» legt es beim Kanal unveröffentlicht an, erst «Einstellen» stellt es online (D-977). Kanäle ohne Schnittstelle (z. B. AmiBay) geben den Text als BBCode und Aufgaben «einstellen»/«entfernen». Die Anzahl folgt Bestand und Kontingent (Reservierung je Angebot); ist nichts mehr da, endet das Angebot.', 'taxmod-sales');
        $page    = static fn (array $sections, array $tiles = [], string $tabs = ''): string => ListPage::page($screen, $tiles, $sections, Plugin::VERSION, hint: $hint, tabs: $tabs);
        $missing = $this->service->missing();

        if ($missing !== []) {
            return $page([['html' => '<div class="notice notice-warning inline"><p>' . esc_html__('Das Modell der Angebote ist noch nicht eingespielt. Es fehlen:', 'taxmod-sales')
                . ' <code>' . esc_html(implode(', ', $missing)) . '</code></p></div>']]);
        }

        try {
            $edit = absint($_GET['offer'] ?? 0);

            if ($edit > 0) {
                return $this->editor($this->service->offer($edit));
            }

            $this->service->reconcileSometimes();
            $offers = $this->service->offers();
            $tasks  = $this->service->tasks();
        } catch (SalesError $error) {
            return $page([['html' => '<div class="notice notice-error inline"><p>' . esc_html(self::reason($error)) . '</p></div>']]);
        }

        $tab    = $this->tab();
        $counts = Offers::counts($offers);
        $names  = self::stateNames();
        $steps  = array_map(static fn (string $state): array => [$state, $names[$state], $counts[$state]], Offer::STATES);
        $tabs   = StatusBar::process($steps, $tab, fn (string $slug): string => self::url(['tab' => $slug]), [], [self::ALL, __('Alle', 'taxmod-sales'), count($offers)]);
        // Nacht-Review 12.12., D12: no tile repeats a number of the process bar; «Bereit für den Shop» is no stage of it and stays.
        [$ready, $readyNames] = $this->service->readyForShop($offers);
        $tiles  = [new Tile(__('Bereit für den Shop', 'taxmod-sales'), self::url(['tab' => self::READY]), (string) count($ready), [], $ready === [] ? TileTone::Empty : TileTone::Normal)];
        $shown  = array_values(array_filter($offers, static fn (Offer $o): bool => $tab === self::ALL || $o->state() === $tab));

        return $page(array_values(array_filter([
            ['html' => self::message() . $this->channelNotice() . $this->blocksNotice() . $this->createForm()],
            $tasks === [] ? null : ['title' => sprintf(__('Aufgaben (%d)', 'taxmod-sales'), count($tasks)), 'html' => $this->taskList($tasks)],
            ['html' => $tab === self::READY ? $this->readyList($ready, $readyNames) : $this->list($shown, $tab)],
            ['title' => __('Vorgaben für neue Angebote', 'taxmod-sales'), 'html' => $this->defaultsForm()],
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
                ListPage::fail(__('Keine Berechtigung.', 'taxmod-sales'));
            }

            ListPage::nonce(self::NONCE);
            $ticked = array_values(array_filter(array_map('absint', (array) ($_POST['selected'] ?? []))));
            $here   = static fn (string $msg, int $offer = 0, int $n = 0, array $failed = []): string => self::url(array_filter(['tab' => $tab, 'offer' => $offer, 'msg' => $msg, 'n' => $n,
                'err' => $failed['err'] ?? 0, 'why' => $failed['why'] ?? '']));
            $each   = fn (array $ids, callable $work): array => Bulk::each($ids, $work, static fn (\Throwable $e): string => $e instanceof SalesError ? self::reason($e) : $e->getMessage());

            try {
                if ($action !== self::ACTION && $ticked === []) {
                    ListPage::fail(__('Kein Angebot ausgewählt.', 'taxmod-sales'));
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
                    'remove'   => $this->then(fn () => $this->service->remove($id), $here('removed')),
                    default    => ListPage::fail(__('Unbekannte Aktion.', 'taxmod-sales')),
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
                ListPage::fail(sprintf(__('«%s» braucht eine Zahl (0, wenn nichts gelten soll). Nichts gespeichert.', 'taxmod-sales'), $name));
            }

            return (float) $typed;
        };
        OfferService::saveDefaults($number('postage', __('Porto (€)', 'taxmod-sales')), $number('packing', __('Verpackung und Beileger je Stück (€)', 'taxmod-sales')),
            $number('markup', __('Aufschlag je Stück (€)', 'taxmod-sales')), $number('postage_step', __('je weiterer Artikel (€)', 'taxmod-sales')), $number('postage_cap', __('höchstens (€)', 'taxmod-sales')));
        Channels::saveManualNames(preg_split('~\s*[,;\n]\s*~', wp_unslash((string) ($_POST['manual_channels'] ?? ''))) ?: []);

        return $here('defaults');
    }

    private function reconciled(\Closure $here): string
    {
        $result = $this->service->reconcile();

        if ($result['failed'] !== []) {
            ListPage::fail(sprintf(__('Abgleich unvollständig: %s', 'taxmod-sales'), implode(' · ', $result['failed'])));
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
            . '<h3>' . esc_html__('Neues Angebot', 'taxmod-sales') . '</h3>' . $pick . ' '
            // Nacht-Review 12.12., D2 (D-1683): no blue button on page level.
            . ListPage::button(__('Anlegen und füllen', 'taxmod-sales'), '', false, '', '', '', [], ListPage::ICON_NEW) . '</form> '
            . $this->postButton(['do' => 'reconcile'], __('Mengen abgleichen', 'taxmod-sales'), __('Bei allen vorbereiteten und eingestellten Angeboten die Anzahl aus Bestand und Kontingent setzen? Was nichts mehr hat, wird beendet bzw. bekommt die Aufgabe «entfernen».', 'taxmod-sales'), 'update');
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
                . '<td class="taxmod-acts">' . $this->postButton(['do' => 'create', 'material' => $material], __('Angebot anlegen', 'taxmod-sales'), __('Für dieses Material ein Angebot anlegen und füllen?', 'taxmod-sales'), ListPage::ICON_NEW, true) . '</td></tr>';
        }

        if ($rows === '') {
            $rows = '<tr class="no-items"><td class="colspanchange" colspan="4">' . esc_html__('Nichts verkaufsbereit ohne Angebot. Verkaufsbereit wird Bestand in einer Verkaufsbox oder für ein Angebot reserviert.', 'taxmod-sales') . '</td></tr>';
        }

        return Table::list([
            [__('Material', 'taxmod-sales')],
            [__('Verkaufsbereit', 'taxmod-sales'), '12%'],
        ], $rows, '', false, '9em');
    }

    private function blocksNotice(): string
    {
        try {
            $count = count($this->service->blocks());
        } catch (SalesError) {
            return '';
        }

        // D-1666, Design-Crawl 09.12.: the blocks open on the logistics overview of their node (Gesamtbaum), never on the modeller's page.
        $where = (string) apply_filters('taxmod_node_home', '', $this->service->blockNode(), 'taxmod-lager-modul');
        $open  = $where === '' ? '' : \Taxmod\WordPress\Admin\Link::to($where, __('Angebotsbausteine bearbeiten', 'taxmod-sales'));
        $hint = '<p class="description">' . esc_html__('Platzhalter:', 'taxmod-sales') . ' <code>' . esc_html(implode(' ', array_map(static fn (string $p): string => '{' . $p . '}', OfferText::PLACEHOLDERS))) . '</code>. '
            . esc_html__('Eine Zeile, deren Platzhalter leer bleibt, fällt weg.', 'taxmod-sales') . '</p>';

        if ($count > 0) {
            return '<p>' . esc_html(sprintf(_n('%d Angebotsbaustein', '%d Angebotsbausteine', $count, 'taxmod-sales'), $count)) . ($open === '' ? '' : ' · ' . $open) . '</p>' . $hint;
        }

        return '<div class="notice notice-info inline"><p>' . esc_html__('Noch keine Angebotsbausteine. Die abgestimmten Standardtexte anlegen?', 'taxmod-sales') . ' '
            . $this->postButton(['do' => 'seed'], __('Standardtexte anlegen', 'taxmod-sales'), __('Die Standardtexte als Angebotsbausteine anlegen?', 'taxmod-sales'), ListPage::ICON_NEW)
            . ' ' . $open . '</p></div>' . $hint;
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
            . '<p><label>' . esc_html__('Porto (€)', 'taxmod-sales') . ' ' . ListPage::field(InputKind::Decimal, 'postage', self::amount($d['postage'])) . '</label> '
            . '<label>' . esc_html__('Verpackung und Beileger je Stück (€)', 'taxmod-sales') . ' ' . ListPage::field(InputKind::Decimal, 'packing', self::amount($d['packing'])) . '</label> '
            . '<label>' . esc_html__('Aufschlag je Stück (€)', 'taxmod-sales') . ' ' . ListPage::field(InputKind::Decimal, 'markup', self::amount($d['markup'])) . '</label></p>'
            . '<p>' . esc_html__('Versandstaffel: das Porto oben gilt für den ersten Artikel.', 'taxmod-sales') . ' '
            . '<label>' . esc_html__('je weiterer Artikel (€)', 'taxmod-sales') . ' ' . ListPage::field(InputKind::Decimal, 'postage_step', self::amount($d['postage_step'])) . '</label> '
            . '<label>' . esc_html__('höchstens (€)', 'taxmod-sales') . ' ' . ListPage::field(InputKind::Decimal, 'postage_cap', self::amount($d['postage_cap'])) . '</label></p>'
            . '<p><label>' . esc_html__('Kanäle ohne Schnittstelle (Komma getrennt; Name wie die Firma am Angebot)', 'taxmod-sales') . ' '
            . ListPage::field(InputKind::Line, 'manual_channels', implode(', ', Channels::manualNames())) . '</label> '
            . ListPage::button(__('Speichern', 'taxmod-sales'), icon: 'saved') . '</p></form>';
    }

    /** @param list<Offer> $shown */
    private function list(array $shown, string $tab): string
    {
        $count  = sprintf(_n('%d Angebot', '%d Angebote', count($shown), 'taxmod-sales'), count($shown));
        $bulk   = match ($tab) {
            // Nacht-Review 12.12., Nr. 19: the row acts that make sense for many stand in the bar too — «Aktualisieren» is the
            // row's «Bei … aktualisieren» (prepare once more), «Löschen» its «Angebot löschen» (drafts only).
            Offer::DRAFT  => [self::BULK_PREPARE => __('Vorbereiten', 'taxmod-sales'), self::BULK_REMOVE => self::bulkRemove()],
            Offer::LISTED => [self::BULK_PREPARE => __('Aktualisieren', 'taxmod-sales'), self::BULK_END => __('Beenden', 'taxmod-sales')],
            Offer::PREPARED => [self::BULK_PREPARE => __('Aktualisieren', 'taxmod-sales'), self::BULK_WITHDRAW => __('Zurück zu Entwurf', 'taxmod-sales')],
            default       => [self::BULK_PREPARE => __('Vorbereiten / Aktualisieren', 'taxmod-sales'), self::BULK_WITHDRAW => __('Zurück zu Entwurf', 'taxmod-sales'), self::BULK_END => __('Beenden', 'taxmod-sales'),
                self::BULK_REMOVE => self::bulkRemove()],
        };
        $html   = '<input type="hidden" name="tab" value="' . esc_attr($tab) . '" form="' . esc_attr(self::FORM) . '">'
            . Bar::bulk(self::FORM, self::NONCE, $bulk, $count, '', true);
        $labels = $this->service->materialLabels($shown);
        $names  = self::stateNames();
        $rows   = '';

        foreach ($shown as $offer) {
            $material = $offer->material === null ? '—' : Link::to(self::materialUrl($offer->material), $labels[$offer->material] ?? '#' . $offer->material);
            $channel  = $this->channel($offer);

            $rows .= ListPage::row(self::FORM, (string) $offer->id, [
                '<a href="' . esc_url(self::url(['offer' => $offer->id])) . '">' . esc_html($offer->title !== '' ? $offer->title : '#' . $offer->id) . '</a>',
                esc_html($channel?->label() ?? '?'),
                $material,
                esc_html(self::pieces($offer->count)),
                $offer->price === null ? '—' : esc_html(ListPage::money($offer->price)),
                $offer->postage === null ? '—' : esc_html(ListPage::money($offer->postage)),
                esc_html($names[$offer->state()]) . $this->listingLink($offer, $channel),
            ], $this->buttons($offer, $tab), '');
        }

        if ($rows === '') {
            $rows = '<tr class="no-items"><td class="colspanchange" colspan="9">' . esc_html__('Keine Angebote.', 'taxmod-sales') . '</td></tr>';
        }

        return $html . Table::list([
            [__('Titel', 'taxmod-sales')],
            [__('Kanal', 'taxmod-sales'), '9%'],
            [__('Material', 'taxmod-sales'), '18%'],
            [__('Anzahl', 'taxmod-sales'), '7%'],
            [__('Preis', 'taxmod-sales'), '9%'],
            [__('Porto', 'taxmod-sales'), '9%'],
            [__('Stand', 'taxmod-sales'), '14%'],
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
        $remove  = fn (): string => $this->postButton($f + ['do' => 'remove'], __('Angebot löschen', 'taxmod-sales'), sprintf(__('Angebot «%s» löschen?', 'taxmod-sales'), $offer->title), ListPage::ICON_DELETE);

        if ($channel === null) {
            // Nacht-Review 12.12., Nr. 13: a draft goes without its channel too; what stands at a channel needs that channel first.
            return ListPage::iconButton('warning', __('Kanal unbekannt', 'taxmod-sales'), disabled: __('Zu der Firma im Feld «Kanal» ist kein Kanal aktiv.', 'taxmod-sales'))
                . ($offer->state() === Offer::DRAFT ? $remove()
                    : ListPage::iconButton(ListPage::ICON_UNDO, __('Zurücknehmen', 'taxmod-sales'), disabled: __('Zurücknehmen geht erst, wenn der Kanal wieder aktiv ist: sein Plugin aktivieren oder ihn unter «Kanäle ohne Schnittstelle» eintragen.', 'taxmod-sales')));
        }

        $at = $channel->label();
        // Grey with the reason as tooltip while the channel cannot list (not connected, keys missing), UI 03.12.
        $no = $this->notReady[$channel->key()] ??= $channel->notReady();

        if (! $channel->automatic()) {
            return match ($offer->state()) {
                Offer::DRAFT => $this->postButton($f + ['do' => 'prepare'], sprintf(__('Für %s vorbereiten', 'taxmod-sales'), $at), sprintf(__('Text für %s erzeugen und Aufgabe «einstellen» anlegen?', 'taxmod-sales'), $at), 'cloud-upload', $main)
                    . $remove(),
                Offer::PREPARED => $this->enteredForm($offer, $f, $at, $main)
                    . $this->postButton($f + ['do' => 'withdraw'], __('Zurück zu Entwurf', 'taxmod-sales'), __('Die Aufgabe «einstellen» zurücknehmen? Das Angebot wird wieder Entwurf.', 'taxmod-sales'), ListPage::ICON_UNDO),
                Offer::LISTED => $this->postButton($f + ['do' => 'end'], sprintf(__('Bei %s entfernt', 'taxmod-sales'), $at), sprintf(__('Hast du das Angebot bei %s entfernt? Es bleibt vorbereitet und kann wieder eingestellt werden.', 'taxmod-sales'), $at), ListPage::ICON_UNDO, $main && $offer->count < 1),
                default => '',
            };
        }

        return match ($offer->state()) {
            Offer::DRAFT => $this->postButton($f + ['do' => 'prepare'], sprintf(__('Bei %s vorbereiten', 'taxmod-sales'), $at), sprintf(__('«%1$s» bei %2$s unveröffentlicht anlegen?', 'taxmod-sales'), $offer->title, $at), 'cloud-upload', $main, disabled: $no)
                . $remove(),
            Offer::PREPARED => $this->postButton($f + ['do' => 'publish'], sprintf(__('Bei %s einstellen', 'taxmod-sales'), $at), $this->publishQuestion($offer, $at), 'megaphone', $main, disabled: $no)
                . $this->postButton($f + ['do' => 'prepare'], sprintf(__('Bei %s aktualisieren', 'taxmod-sales'), $at), sprintf(__('Angebot bei %s mit dem aktuellen Stand überschreiben?', 'taxmod-sales'), $at), 'update', disabled: $no)
                . $this->postButton($f + ['do' => 'withdraw'], sprintf(__('Bei %s zurücknehmen', 'taxmod-sales'), $at), sprintf(__('Das vorbereitete Angebot bei %s löschen? Hier bleibt es als Entwurf.', 'taxmod-sales'), $at), ListPage::ICON_UNDO, disabled: $no),
            Offer::LISTED => $this->postButton($f + ['do' => 'prepare'], sprintf(__('Bei %s aktualisieren', 'taxmod-sales'), $at), sprintf(__('Das laufende Angebot bei %s mit Text, Preis und Anzahl von hier überschreiben?', 'taxmod-sales'), $at), 'update', $main, disabled: $no)
                . $this->postButton($f + ['do' => 'end'], __('Angebot beenden', 'taxmod-sales'), sprintf(__('Das Angebot bei %s beenden? Es bleibt vorbereitet und kann wieder eingestellt werden.', 'taxmod-sales'), $at), ListPage::ICON_UNDO, disabled: $no),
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
        $label = sprintf(__('Bei %s eingestellt', 'taxmod-sales'), $at);
        /* translators: %s: channel */
        $body  = '<label class="taxmod-block">' . esc_html(sprintf(__('Adresse oder Nummer bei %s', 'taxmod-sales'), $at)) . '<br>'
            . ListPage::field(InputKind::Line, 'entered', '', ['required' => true, 'size' => '40', 'form' => $form]) . '</label>';

        return '<form method="post" id="' . esc_attr($form) . '" class="taxmod-acts" action="' . esc_url(admin_url('admin-post.php')) . '">'
            . wp_nonce_field(self::NONCE, '_wpnonce', true, false) . self::hidden(['action' => self::ACTION, 'do' => 'publish'] + $fields)
            . ListPage::dialogAction($form . '-dialog', $label, $label, $body, 'go', '1', __('Eingestellt', 'taxmod-sales'), $form, 'yes', primary: $main)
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
                $out .= '<div class="taxmod-offer-task"><p><strong>' . esc_html(sprintf(__('Bei %s einstellen', 'taxmod-sales'), $channel->label())) . ':</strong> ' . $title
                    . ' · ' . esc_html(sprintf(__('%1$s Stück zu %2$s, Versand %3$s', 'taxmod-sales'), ListPage::number($offer->count, 0), ListPage::money((float) $offer->price), $offer->postage === null ? '—' : ListPage::money($offer->postage))) . '</p>'
                    . self::copyBox($channel->text($offer->text)) . '<p>' . $this->buttons($offer, '') . '</p></div>';
            } else {
                $out .= '<div class="taxmod-offer-task"><p><strong>' . esc_html(sprintf(__('Bei %s entfernen', 'taxmod-sales'), $channel->label())) . ':</strong> ' . $title
                    . $this->listingLink($offer, $channel) . ' · ' . esc_html__('nichts mehr frei (verkauft oder anderswo reserviert)', 'taxmod-sales') . '</p>'
                    . '<p>' . $this->buttons($offer, '') . '</p></div>';
            }
        }

        return $out;
    }

    /** The finished text to copy into a forum or a classified ad. */
    private static function copyBox(string $text): string
    {
        return ListPage::field(InputKind::Code, 'taxmod_offer_bbcode', $text, ['rows' => '8', 'label' => __('Text zum Kopieren', 'taxmod-sales')]);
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
        return sprintf(__('«%1$s» jetzt bei %2$s einstellen? %3$s Stück zu %4$s, Versand %5$s.', 'taxmod-sales'), $offer->title, $at, ListPage::number($offer->count, 0),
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
        $details   = self::message()
            . '<p>' . esc_html(sprintf(__('Kanal: %s', 'taxmod-sales'), $at))
            /* translators: %s: channel */
            . ($address === '' ? '' : ' · ' . Link::to($address, sprintf(__('bei %s ansehen', 'taxmod-sales'), $at))) . '</p>'
            . ($offending === [] ? '' : '<div class="notice notice-error inline"><p>' . esc_html(sprintf(__('%s erlaubt keine Adressen im Angebot (D-1690):', 'taxmod-sales'), $at)) . ' <code>' . esc_html(implode(', ', $offending)) . '</code></p></div>')
            . ($missing === [] ? '' : '<div class="notice notice-warning inline"><p>' . esc_html(sprintf(__('Für %1$s fehlt noch: %2$s', 'taxmod-sales'), $at, implode(', ', array_map(self::missingName(...), $missing)))) . '</p>' . $this->priceButton($offer) . '</div>')
            . '<form method="post" id="' . esc_attr($form) . '" class="taxmod-offer-form" action="' . esc_url(admin_url('admin-post.php')) . '">'
            . wp_nonce_field(self::NONCE, '_wpnonce', true, false) . self::hidden(['action' => self::ACTION, 'do' => 'save', 'offer' => $offer->id, 'editing' => 1])
            . ListPage::form($this->service->controls($offer->id, $form)) . '</form>'
            . '<h3>' . esc_html__('Vorschau', 'taxmod-sales') . '</h3><div class="taxmod-offer-preview">' . self::preview($offer->text) . '</div>'
            . ($channel === null || $channel->automatic() ? '' : '<h3>' . esc_html(sprintf(__('Text für %s (BBCode)', 'taxmod-sales'), $at)) . '</h3>' . self::copyBox($channel->text($offer->text)));

        return Screen::record(__('Angebote', 'taxmod-sales'), [
            'kind'      => __('Angebot', 'taxmod-sales'),
            'name'      => $offer->title !== '' ? $offer->title : '#' . $offer->id,
            'back'      => self::url([]),
            'backLabel' => __('Angebote', 'taxmod-sales'),
            'status'    => StatusBar::status(array_map(static fn (string $state): array => [$state, $names[$state]], Offer::STATES), $offer->state()),
            'bar'       => Bar::buttons([
                // The diskette first (D-1308); it sends the form below. Not blue: the bar is page level (D-1683).
                ListPage::button(__('Speichern', 'taxmod-sales'), '', false, '', '', $form, [], 'saved'),
                $this->postButton(['do' => 'refill', 'offer' => $offer->id, 'editing' => 1], __('Text neu aus Bausteinen füllen', 'taxmod-sales'),
                    __('Den Text aus den Angebotsbausteinen neu füllen? Deine Änderungen am Text gehen dabei verloren.', 'taxmod-sales'), 'update')
                    . ' ' . $this->buttons($offer, '', true),
            ]),
            'details'   => $details,
        ], Plugin::VERSION);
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
        $label = $price === null ? __('Preis aus EK übernehmen', 'taxmod-sales') : sprintf(__('Preis aus EK übernehmen (%s)', 'taxmod-sales'), ListPage::money($price));

        /* translators: %s: the price with its currency */
        return '<p>' . $this->postButton(['do' => 'price', 'offer' => $offer->id, 'editing' => 1], $label, sprintf(__('Preis %s (EK + Verpackung + Aufschlag, auf ,90) übernehmen?', 'taxmod-sales'), $price === null ? '?' : ListPage::money($price)),
            'money-alt', false, $price === null ? __('Für das Material ist kein Einkaufspreis bekannt (Posten ohne Wert, Bestellposition ohne Preis).', 'taxmod-sales') : '') . '</p>';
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

        return '<form method="post" class="taxmod-acts" action="' . esc_url(admin_url('admin-post.php')) . '" ' . ListPage::confirm($question) . '>'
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
            'nothing_chosen'   => __('Kein Material gewählt.', 'taxmod-sales'),
            'offer_incomplete' => sprintf(__('Für den Kanal fehlt noch: %s', 'taxmod-sales'), implode(', ', array_map(self::missingName(...), explode(', ', $error->detail)))),
            'offer_state'      => sprintf(__('Im Stand «%s» nicht möglich.', 'taxmod-sales'), self::stateNames()[$error->detail] ?? $error->detail),
            'no_offer_model'   => __('Das Modell der Angebote ist noch nicht eingespielt.', 'taxmod-sales'),
            'no_channel'       => __('Das eBay-Modul kann noch keine Angebote einstellen (wp_tax_api_ebay aktualisieren).', 'taxmod-sales'),
            'unknown_channel'  => sprintf(__('Für «%s» ist kein Kanal aktiv: Plugin des Kanals aktivieren oder unter «Kanäle ohne Schnittstelle» eintragen.', 'taxmod-sales'), $error->detail),
            /* translators: %s: the offer's record number */
            'no_such_offer'    => sprintf(__('Das Angebot %s gibt es nicht.', 'taxmod-sales'), $error->detail),
            // Nacht-Review 12.12.: whatever else the module refuses, in the reader's words (the core speaks English).
            default            => SalesPage::reason($error),
        };
    }

    private static function missingName(string $key): string
    {
        return match ($key) {
            'title'    => __('Titel', 'taxmod-sales'),
            'material' => __('Material', 'taxmod-sales'),
            'count'    => __('Anzahl', 'taxmod-sales'),
            'price'    => __('Preis', 'taxmod-sales'),
            'text'     => __('Text', 'taxmod-sales'),
            default    => $key,
        };
    }

    public static function message(): string
    {
        $n    = absint($_GET['n'] ?? 0);
        $text = match (sanitize_key((string) ($_GET['msg'] ?? ''))) {
            'created'   => __('Angebot angelegt und gefüllt. Preis = Einstand + Verpackung + Aufschlag, auf ,90 gerundet – bitte prüfen.', 'taxmod-sales'),
            'seeded'    => sprintf(_n('%d Angebotsbaustein angelegt.', '%d Angebotsbausteine angelegt.', $n, 'taxmod-sales'), $n),
            'defaults'  => __('Vorgaben gespeichert.', 'taxmod-sales'),
            'saved'     => __('Angebot gespeichert.', 'taxmod-sales'),
            'refilled'  => __('Text neu gefüllt.', 'taxmod-sales'),
            /* translators: %s: the price with its currency */
            'priced'    => sprintf(__('Preis aus EK übernommen: %s – bitte prüfen, «Text neu füllen» nennt ihn im Text.', 'taxmod-sales'), ListPage::money($n / 100)),
            'prepared'  => sprintf(_n('%d Angebot vorbereitet.', '%d Angebote vorbereitet.', $n, 'taxmod-sales'), $n),
            'published' => __('Angebot eingestellt.', 'taxmod-sales'),
            'reconciled' => sprintf(_n('Abgleich: %d Angebot angepasst.', 'Abgleich: %d Angebote angepasst.', $n, 'taxmod-sales'), $n),
            'ended'     => sprintf(_n('%d Angebot beendet.', '%d Angebote beendet.', $n, 'taxmod-sales'), $n),
            'withdrawn' => $n === 0 ? __('Angebot zurückgenommen.', 'taxmod-sales') : sprintf(_n('%d Angebot zurück zu Entwurf.', '%d Angebote zurück zu Entwurf.', $n, 'taxmod-sales'), $n),
            /* translators: %d: number of offers */
            'removed'   => $n < 2 ? __('Angebot gelöscht.', 'taxmod-sales') : sprintf(__('%d Angebote gelöscht.', 'taxmod-sales'), $n),
            default     => '',
        };

        return Bulk::notice() . ($text === '' || Bulk::nothingDone() ? '' : '<div class="notice notice-success inline"><p>' . esc_html($text) . '</p></div>');
    }

    /** @return array<string, string> */
    private static function stateNames(): array
    {
        return [
            Offer::DRAFT    => __('Entwurf', 'taxmod-sales'),
            Offer::PREPARED => __('Vorbereitet', 'taxmod-sales'),
            Offer::LISTED   => __('Eingestellt', 'taxmod-sales'),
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
        return sprintf(__('%s Stück', 'taxmod-sales'), ListPage::number($count, 0));
    }

    /**
     * The bulk action «Löschen» with its right and what happens (D-1693 (3)).
     *
     * @return array{0: string, 1: string, 2: string}
     */
    private static function bulkRemove(): array
    {
        return [__('Löschen', 'taxmod-sales'), SalesRights::SELL, __('Nur Entwürfe werden gelöscht; was vorbereitet oder eingestellt ist, bleibt und wird als nicht ausgeführt gemeldet.', 'taxmod-sales')];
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
