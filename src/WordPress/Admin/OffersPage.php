<?php declare(strict_types=1);

namespace TaxmodSales\WordPress\Admin;

use Taxmod\Core\Description\InputKind;
use Taxmod\Core\Tile\Tile;
use Taxmod\Core\Tile\TileTone;
use Taxmod\WordPress\Admin\ListPage;
use TaxmodSales\Core\Offer;
use TaxmodSales\Core\Offers;
use TaxmodSales\Core\OfferText;
use TaxmodSales\Core\SalesError;
use TaxmodSales\WordPress\OfferService;
use TaxmodSales\WordPress\Plugin;
use TaxmodSales\WordPress\SalesRights;

/**
 * Logistik › Warenausgang › Angebote (INF-074, D-976, D-977): an offer is created for a material and filled from his standard
 * texts; then «Vorbereiten» puts it at eBay unpublished, «Einstellen» lists it after a question with price and quantity (D-978),
 * «Beenden» and «Zurücknehmen» take each step back (D-1611). Drawn as the standard page (S6).
 */
final class OffersPage
{
    public const SLUG = 'taxmod-angebote';
    public const ACTION = 'taxmod_offers';
    public const BULK_PREPARE = 'taxmod_offers_bulk_prepare';
    public const BULK_END = 'taxmod_offers_bulk_end';

    /** @var list<string> */
    public const ACTIONS = [self::ACTION, self::BULK_PREPARE, self::BULK_END];

    private const NONCE = 'taxmod_offers';
    private const FORM = 'taxmod-offers-bulk';
    private const ALL = 'all';

    /** Why eBay cannot list now, '' when it can; read once per page. */
    private ?string $notReady = null;

    public function __construct(private readonly OfferService $service = new OfferService())
    {
    }

    public function render(): string
    {
        $screen  = __('Angebote', 'taxmod-sales');
        $hint    = __('Ein Angebot ist ein Material zu einem Preis bei eBay. «Anlegen» füllt Titel, Anzahl aus dem Bestand, Porto und den Text aus den Angebotsbausteinen; den Text kannst du danach ändern. «Vorbereiten» legt es bei eBay unveröffentlicht an, erst «Einstellen» stellt es online (D-977).', 'taxmod-sales');
        $page    = static fn (array $sections, array $tiles = [], string $tabs = ''): string => ListPage::page($screen, $tiles, $sections, Plugin::VERSION, hint: $hint, tabs: $tabs);
        $missing = $this->service->missing();

        if ($missing !== []) {
            return $page([['html' => '<div class="notice notice-warning inline"><p>' . esc_html__('Das Modell der Angebote ist noch nicht eingespielt. Es fehlen:', 'taxmod-sales')
                . ' <code>' . esc_html(implode(', ', $missing)) . '</code></p></div>']]);
        }

        try {
            $edit = absint($_GET['offer'] ?? 0);

            if ($edit > 0) {
                return $page([['html' => self::message() . $this->editor($this->service->offer($edit))]]);
            }

            $offers = $this->service->offers();
        } catch (SalesError $error) {
            return $page([['html' => '<div class="notice notice-error inline"><p>' . esc_html($error->getMessage()) . '</p></div>']]);
        }

        $tab    = $this->tab();
        $counts = Offers::counts($offers);
        $names  = self::stateNames();
        $steps  = array_map(static fn (string $state): array => [$state, $names[$state], $counts[$state]], Offer::STATES);
        $tabs   = ListPage::steps($steps, $tab, fn (string $slug): string => self::url(['tab' => $slug]), [], [self::ALL, __('Alle', 'taxmod-sales'), count($offers)]);
        $tiles  = array_map(fn (string $state): Tile => new Tile($names[$state], self::url(['tab' => $state]), (string) $counts[$state], [],
            $counts[$state] === 0 ? TileTone::Empty : TileTone::Normal), Offer::STATES);
        $shown  = array_values(array_filter($offers, static fn (Offer $o): bool => $tab === self::ALL || $o->state() === $tab));

        return $page([
            ['html' => self::message() . $this->channelNotice() . $this->blocksNotice() . $this->createForm()],
            ['html' => $this->list($shown, $tab)],
            ['title' => __('Vorgaben für neue Angebote', 'taxmod-sales'), 'html' => $this->defaultsForm()],
        ], $tiles, $tabs);
    }

    /** admin-post: capability → nonce → validate → act → back (CD-5, D-1254). */
    public function handle(string $action): void
    {
        $tab  = sanitize_key((string) ($_POST['tab'] ?? ''));
        $id   = absint($_POST['offer'] ?? 0);
        $back = self::url(array_filter(['tab' => $tab, 'offer' => (string) ($_POST['editing'] ?? '') === '1' ? $id : 0]));

        ListPage::act(function () use ($action, $tab, $id): string {
            if (! current_user_can(SalesRights::SELL)) {
                ListPage::fail(__('Keine Berechtigung.', 'taxmod-sales'));
            }

            ListPage::nonce(self::NONCE);
            $ticked = array_values(array_filter(array_map('absint', (array) ($_POST['selected'] ?? []))));
            $here   = static fn (string $msg, int $offer = 0, int $n = 0): string => self::url(array_filter(['tab' => $tab, 'offer' => $offer, 'msg' => $msg, 'n' => $n]));

            try {
                if ($action === self::BULK_PREPARE) {
                    array_walk($ticked, fn (int $o) => $this->service->prepare($o));

                    return $here('prepared', 0, count($ticked));
                }

                if ($action === self::BULK_END) {
                    // From «Alle» the ticked rows may mix states: only what runs at eBay ends.
                    $listed = array_values(array_filter($ticked, fn (int $o): bool => $this->service->offer($o)->state() === Offer::LISTED));
                    array_walk($listed, fn (int $o) => $this->service->end($o));

                    return $here('ended', 0, count($listed));
                }

                return match (sanitize_key((string) ($_POST['do'] ?? ''))) {
                    'create'   => $here('created', $this->service->create((int) ($this->chosenMaterial()))),
                    'seed'     => $here('seeded', 0, $this->service->seedBlocks()),
                    'defaults' => $this->saveDefaults($here),
                    'save'     => $this->then(fn () => $this->service->save($id, is_array($_POST['offer_fields'] ?? null) ? wp_unslash($_POST['offer_fields']) : []), $here('saved', $id)),
                    'refill'   => $this->then(fn () => $this->service->refill($id), $here('refilled', $id)),
                    'prepare'  => $this->then(fn () => $this->service->prepare($id), $here('prepared', 0, 1)),
                    'publish'  => $here('published', 0, (int) ($this->service->publish($id) !== '')),
                    'end'      => $this->then(fn () => $this->service->end($id), $here('ended', 0, 1)),
                    'withdraw' => $this->then(fn () => $this->service->withdraw($id), $here('withdrawn')),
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
        $number = static fn (string $key): float => (float) (\Taxmod\Core\Renderer\DecimalText::typed((string) ($_POST[$key] ?? '')) ?? 0);
        OfferService::saveDefaults($number('postage'), $number('packing'), $number('markup'));

        return $here('defaults');
    }

    private function chosenMaterial(): int
    {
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
            . ListPage::button(__('Anlegen und füllen', 'taxmod-sales'), '', true, '', '', '', [], ListPage::ICON_NEW) . '</form>';
    }

    private function blocksNotice(): string
    {
        try {
            $count = count($this->service->blocks());
        } catch (SalesError) {
            return '';
        }

        $open = '<a href="' . esc_url(add_query_arg(['page' => 'taxmod', 'taxmod_node' => $this->service->blockNode()], admin_url('admin.php'))) . '" target="_blank" rel="noopener">'
            . esc_html__('Angebotsbausteine bearbeiten', 'taxmod-sales') . '</a>';
        $hint = '<p class="description">' . esc_html__('Platzhalter:', 'taxmod-sales') . ' <code>' . esc_html(implode(' ', array_map(static fn (string $p): string => '{' . $p . '}', OfferText::PLACEHOLDERS))) . '</code>. '
            . esc_html__('Eine Zeile, deren Platzhalter leer bleibt, fällt weg.', 'taxmod-sales') . '</p>';

        if ($count > 0) {
            return '<p>' . esc_html(sprintf(_n('%d Angebotsbaustein', '%d Angebotsbausteine', $count, 'taxmod-sales'), $count)) . ' · ' . $open . '</p>' . $hint;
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
            . '<label>' . esc_html__('Aufschlag je Stück (€)', 'taxmod-sales') . ' ' . ListPage::field(InputKind::Decimal, 'markup', self::amount($d['markup'])) . '</label> '
            . ListPage::button(__('Speichern', 'taxmod-sales')) . '</p></form>';
    }

    /** @param list<Offer> $shown */
    private function list(array $shown, string $tab): string
    {
        $count  = sprintf(_n('%d Angebot', '%d Angebote', count($shown), 'taxmod-sales'), count($shown));
        $bulk   = match ($tab) {
            Offer::DRAFT  => [self::BULK_PREPARE => __('Vorbereiten', 'taxmod-sales')],
            Offer::LISTED => [self::BULK_END => __('Beenden', 'taxmod-sales')],
            Offer::PREPARED => [],
            default       => [self::BULK_PREPARE => __('Vorbereiten', 'taxmod-sales'), self::BULK_END => __('Beenden', 'taxmod-sales')],
        };
        $html   = '<input type="hidden" name="tab" value="' . esc_attr($tab) . '" form="' . esc_attr(self::FORM) . '">'
            . ListPage::bulkBar(self::FORM, self::NONCE, $bulk, $count, '', true);
        $labels = $this->service->materialLabels($shown);
        $names  = self::stateNames();
        $rows   = '';

        foreach ($shown as $offer) {
            $material = $offer->material === null ? '—' : '<a href="' . esc_url(self::materialUrl($offer->material)) . '">' . esc_html($labels[$offer->material] ?? '#' . $offer->material) . '</a>';
            $ebay     = $offer->listing === '' ? '' : ' <a href="' . esc_url($offer->listingAddress()) . '" target="_blank" rel="noopener">' . esc_html($offer->listing) . '</a>';

            $rows .= ListPage::row(self::FORM, (string) $offer->id, [
                '<a href="' . esc_url(self::url(['offer' => $offer->id])) . '">' . esc_html($offer->title !== '' ? $offer->title : '#' . $offer->id) . '</a>',
                $material,
                esc_html(ListPage::number($offer->count, 0)),
                $offer->price === null ? '—' : esc_html(ListPage::money($offer->price)),
                $offer->postage === null ? '—' : esc_html(ListPage::money($offer->postage)),
                esc_html($names[$offer->state()]) . $ebay,
            ], $this->buttons($offer, $tab), '');
        }

        if ($rows === '') {
            $rows = '<tr class="no-items"><td class="colspanchange" colspan="8">' . esc_html__('Keine Angebote.', 'taxmod-sales') . '</td></tr>';
        }

        return $html . ListPage::table([
            [__('Titel', 'taxmod-sales')],
            [__('Material', 'taxmod-sales'), '18%'],
            [__('Anzahl', 'taxmod-sales'), '7%'],
            [__('Preis', 'taxmod-sales'), '9%'],
            [__('Porto', 'taxmod-sales'), '9%'],
            [__('Stand', 'taxmod-sales'), '14%'],
        ], $rows, '', false, '9em');
    }

    /** The main step of a row is the blue button (UI 03.12.); its way back beside it (D-1611). */
    private function buttons(Offer $offer, string $tab): string
    {
        $f = ['offer' => $offer->id, 'tab' => $tab];
        // Grey with the reason as tooltip while eBay cannot list (not connected, keys missing), UI 03.12.
        $no = $this->notReady ??= $this->service->channelNotReady();

        return match ($offer->state()) {
            Offer::DRAFT => $this->postButton($f + ['do' => 'prepare'], __('Bei eBay vorbereiten', 'taxmod-sales'), sprintf(__('«%s» bei eBay unveröffentlicht anlegen?', 'taxmod-sales'), $offer->title), 'cloud-upload', true, disabled: $no)
                . $this->postButton($f + ['do' => 'remove'], __('Angebot löschen', 'taxmod-sales'), sprintf(__('Angebot «%s» löschen?', 'taxmod-sales'), $offer->title), ListPage::ICON_DELETE),
            Offer::PREPARED => $this->postButton($f + ['do' => 'publish'], __('Bei eBay einstellen', 'taxmod-sales'), self::publishQuestion($offer), 'megaphone', true, disabled: $no)
                . $this->postButton($f + ['do' => 'prepare'], __('Bei eBay aktualisieren', 'taxmod-sales'), __('Angebot bei eBay mit dem aktuellen Stand überschreiben?', 'taxmod-sales'), 'update', disabled: $no)
                . $this->postButton($f + ['do' => 'withdraw'], __('Bei eBay zurücknehmen', 'taxmod-sales'), __('Das vorbereitete Angebot bei eBay löschen? Hier bleibt es als Entwurf.', 'taxmod-sales'), ListPage::ICON_UNDO, disabled: $no),
            Offer::LISTED => $this->postButton($f + ['do' => 'prepare'], __('Bei eBay aktualisieren', 'taxmod-sales'), __('Das laufende Angebot bei eBay mit Text, Preis und Anzahl von hier überschreiben?', 'taxmod-sales'), 'update', true, disabled: $no)
                . $this->postButton($f + ['do' => 'end'], __('Angebot beenden', 'taxmod-sales'), __('Das Angebot bei eBay beenden? Es bleibt vorbereitet und kann wieder eingestellt werden.', 'taxmod-sales'), ListPage::ICON_UNDO, disabled: $no),
            default => '',
        };
    }

    /** D-978: the question before listing names price, postage and quantity. */
    private static function publishQuestion(Offer $offer): string
    {
        /* translators: 1: title, 2: quantity, 3: price, 4: postage */
        return sprintf(__('«%1$s» jetzt bei eBay einstellen? %2$s Stück zu %3$s, Versand %4$s.', 'taxmod-sales'), $offer->title, ListPage::number($offer->count, 0),
            ListPage::money((float) $offer->price), $offer->postage === null ? '—' : ListPage::money($offer->postage));
    }

    /** One offer: its fields with the modeller's controls, the text as eBay will show it, and what eBay would refuse. */
    private function editor(Offer $offer): string
    {
        $form      = 'taxmod-offer-' . $offer->id;
        $offending = $this->service->offending($offer);
        $missing   = $offer->missing();
        $names     = self::stateNames();

        return '<p><a href="' . esc_url(self::url([])) . '">' . esc_html__('Zurück zu den Angeboten', 'taxmod-sales') . '</a> · '
            . esc_html(sprintf(__('Stand: %s', 'taxmod-sales'), $names[$offer->state()]))
            . ($offer->listing === '' ? '' : ' · <a href="' . esc_url($offer->listingAddress()) . '" target="_blank" rel="noopener">' . esc_html__('bei eBay ansehen', 'taxmod-sales') . '</a>') . '</p>'
            . ($offending === [] ? '' : '<div class="notice notice-error inline"><p>' . esc_html__('eBay erlaubt keine Adressen im Angebot (D-1690):', 'taxmod-sales') . ' <code>' . esc_html(implode(', ', $offending)) . '</code></p></div>')
            . ($missing === [] ? '' : '<div class="notice notice-warning inline"><p>' . esc_html(sprintf(__('Für eBay fehlt noch: %s', 'taxmod-sales'), implode(', ', array_map(self::missingName(...), $missing)))) . '</p></div>')
            . '<form method="post" id="' . esc_attr($form) . '" class="taxmod-offer-form" action="' . esc_url(admin_url('admin-post.php')) . '">'
            . wp_nonce_field(self::NONCE, '_wpnonce', true, false) . self::hidden(['action' => self::ACTION, 'do' => 'save', 'offer' => $offer->id, 'editing' => 1])
            . ListPage::form($this->service->controls($offer->id, $form))
            . '<p>' . ListPage::button(__('Speichern', 'taxmod-sales'), '', true) . '</p></form>'
            . '<p>' . $this->postButton(['do' => 'refill', 'offer' => $offer->id, 'editing' => 1], __('Text neu aus Bausteinen füllen', 'taxmod-sales'),
                __('Den Text aus den Angebotsbausteinen neu füllen? Deine Änderungen am Text gehen dabei verloren.', 'taxmod-sales'), 'update')
            . ' ' . $this->buttons($offer, '') . '</p>'
            . '<h3>' . esc_html__('Vorschau', 'taxmod-sales') . '</h3><div class="taxmod-offer-preview">' . self::preview($offer->text) . '</div>';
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
            'offer_incomplete' => sprintf(__('Für eBay fehlt noch: %s', 'taxmod-sales'), implode(', ', array_map(self::missingName(...), explode(', ', $error->detail)))),
            'offer_state'      => sprintf(__('Im Stand «%s» nicht möglich.', 'taxmod-sales'), self::stateNames()[$error->detail] ?? $error->detail),
            'no_offer_model'   => __('Das Modell der Angebote ist noch nicht eingespielt.', 'taxmod-sales'),
            'no_channel'       => __('Das eBay-Modul kann noch keine Angebote einstellen (wp_tax_api_ebay aktualisieren).', 'taxmod-sales'),
            default            => $error->getMessage(),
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
            'prepared'  => sprintf(_n('%d Angebot bei eBay vorbereitet.', '%d Angebote bei eBay vorbereitet.', $n, 'taxmod-sales'), $n),
            'published' => __('Angebot bei eBay eingestellt.', 'taxmod-sales'),
            'ended'     => sprintf(_n('%d Angebot beendet.', '%d Angebote beendet.', $n, 'taxmod-sales'), $n),
            'withdrawn' => __('Angebot bei eBay zurückgenommen.', 'taxmod-sales'),
            'removed'   => __('Angebot gelöscht.', 'taxmod-sales'),
            default     => '',
        };

        return $text === '' ? '' : '<div class="notice notice-success inline"><p>' . esc_html($text) . '</p></div>';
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

        return in_array($tab, [...Offer::STATES, self::ALL], true) ? $tab : self::ALL;
    }

    /** A material opens in the logistics' material view (links rule 29.11./01.12.). */
    private static function materialUrl(int $material): string
    {
        return add_query_arg(['page' => 'taxmod-stock', 'tab' => 'material', 'thing' => $material, 'view' => 'bestand'], admin_url('admin.php'));
    }

    /** @param array<string, string|int> $args */
    public static function url(array $args): string
    {
        return add_query_arg(array_filter(['page' => 'taxmod-lager-modul', 'module' => self::SLUG] + $args, static fn ($v): bool => $v !== '' && $v !== 0), admin_url('admin.php'));
    }
}
