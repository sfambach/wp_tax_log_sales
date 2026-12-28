<?php declare(strict_types=1);

namespace TaxmodSales\WordPress\Admin;

use Taxmod\Core\Renderer\Control;
use Taxmod\WordPress\Admin\Bar;
use Taxmod\WordPress\Admin\Table;
use Taxmod\WordPress\Admin\Link;
use Taxmod\WordPress\Admin\ListPage;
use Taxmod\WordPress\Admin\Screen;
use Taxmod\WordPress\Admin\StatusBar;
use Taxmod\WordPress\Admin\RecordPick;
use Taxmod\WordPress\Draw\ControlMarkup;
use TaxmodSales\Core\Packing;
use TaxmodSales\Core\PackingLine;
use TaxmodSales\Core\Sale;
use TaxmodSales\Core\SalesError;
use TaxmodSales\Core\SoldItem;
use TaxmodSales\Core\Stage;
use TaxmodSales\WordPress\Plugin;
use TaxmodSales\WordPress\SalesService;

/**
 * Logistik › Warenausgang › one stage (D-1528): the sales standing in it, the process bar over all stages, and the step on or
 * back. Every stage is a screen of its own; bar and menu read the same counts ({@see Stage::counts()}, D-1258). The view
 * «Alle» closes the bar (Nacht-Review 12.12., D-1611): every sale with its stage, each stepped on or back from where it stands.
 *
 * @see /mnt/project-files/taxmod-warenausgang/konzept-vorschlag.md §2, §6
 */
final class StagePage
{
    public const ACTION = 'taxmod_sales_stage';
    public const BULK_NEXT = 'taxmod_sales_stage_next';
    public const BULK_BACK = 'taxmod_sales_stage_back';
    public const CARRY_OVER = 'taxmod_sales_stage_carry';
    /** D-1618: add, take over or remove the packaging of a sale at «Packen». */
    public const PACKING = 'taxmod_sales_stage_packing';

    /** @var list<string> the admin-post actions this page answers */
    public const ACTIONS = [self::ACTION, self::BULK_NEXT, self::BULK_BACK, self::CARRY_OVER, self::PACKING];

    /** The overview over every stage (D-1611): no stage of the process, a view of this page — never stored at a sale. */
    public const ALL = 'all';

    /** The filter of «Alle» that shows only the sales of the cockpit tile «Outbound overdue». */
    public const OVERDUE = 'overdue';

    public const NONCE = 'taxmod_sales_stage';

    /**
     * Stefan 28.12.2026 (eBay-Versand goes into the steps): `apply_filters('taxmod_sales_stage_actions', '', $context)` — a channel
     * module adds its own row buttons (insert, label, note …) for one sale. `$context`: ['sale' => id, 'number' => platform's
     * order number, 'platform' => name, 'stage' => the step it stands in]. The answer is markup of ListPage buttons.
     */
    public const ROW_ACTIONS = 'taxmod_sales_stage_actions';

    /** The same for the row's details: `apply_filters('taxmod_sales_stage_details', '', $context)` (address, tools, links). */
    public const ROW_DETAILS = 'taxmod_sales_stage_details';

    /** A channel module's messages above a step: `apply_filters('taxmod_sales_stage_notices', '', $step)` → notice markup. */
    public const ROW_NOTICES = 'taxmod_sales_stage_notices';

    /** @return array{sale: int, number: string, platform: string, stage: string} what a channel module learns about the row */
    public static function context(Sale $sale): array
    {
        return ['sale' => $sale->id, 'number' => $sale->number, 'platform' => $sale->platform, 'stage' => Stage::step($sale->stage)];
    }
    private const FORM = 'taxmod-sales-stage-bulk';
    private const STEP_FORM = 'taxmod-sales-stage-step';

    /** The page address of a stage, owned here so the boot names it without compiling the page (D-1187). */
    public static function slug(string $stage): string
    {
        return $stage === self::ALL ? 'taxmod-wa-alle' : 'taxmod-wa-' . str_replace('_', '-', substr($stage, strlen('stage_')));
    }

    /** @var array<int, string>|null */
    private ?array $outbound = null;

    public function __construct(private readonly string $stage, private readonly SalesService $service = new SalesService())
    {
    }

    public function render(): string
    {
        $late    = $this->stage === self::ALL && sanitize_key((string) ($_GET['filter'] ?? '')) === self::OVERDUE;
        $name    = $late ? __('Outbound overdue', 'taxmod-sales') : ($this->stage === self::ALL ? __('All stages', 'taxmod-sales') : self::names()[$this->stage]);
        // Stefan 21.12. (G23): the page kind «list», not the old parts.
        $page    = fn (string $html, string $bar = '', ?int $count = null): string => Screen::list(
            /* translators: 1: stage, 2: number of sales in it */
            $count === null ? $name : sprintf(__('%1$s (%2$s)', 'taxmod-sales'), $name, ListPage::number($count, 0)),
            [['html' => $html]], $bar, Plugin::VERSION, hint: self::hint($this->stage));
        $missing = $this->service->missingRoles();

        if ($missing !== []) {
            return $page('<div class="notice notice-warning inline"><p>' . esc_html__('The sales model is not installed yet. Missing:', 'taxmod-sales')
                . ' <code>' . esc_html(implode(', ', $missing)) . '</code></p></div>');
        }

        try {
            $sales = $this->service->sales();
        } catch (SalesError $error) {
            return $page('<div class="notice notice-error inline"><p>' . esc_html(SalesPage::reason($error)) . '</p></div>');
        }

        $counts = Stage::counts($sales);
        $bar    = self::bar($counts, $this->stage);
        $shown  = array_values(array_filter($sales, fn (Sale $sale): bool => $this->stage === self::ALL || Stage::step($sale->stage) === $this->stage));

        if ($late) {
            [$handover, $delivery] = SettingsTab::overdueDays();
            $ids   = Stage::lateIds(Stage::open($sales), current_time('Y-m-d'), $handover, $delivery);
            $shown = array_values(array_filter($shown, static fn (Sale $sale): bool => in_array($sale->id, $ids, true)));
        }

        // Stefan 20.11. 19:52 «das zugestellt könnte in den seiten kopf noch integriert werden»: the stage and its count are the page's
        // own heading, no second head above the list.
        return $page($this->notices() . $this->list($shown), $bar, count($shown));
    }

    /**
     * The process bar of the Warenausgang (D-1258, D-1523): `StatusBar::process` with the counts, each arrow its stage's screen.
     *
     * @param array<string, int>|null $counts null: not counted yet, the arrows without numbers
     */
    public static function bar(?array $counts, string $active = ''): string
    {
        $names = self::names();

        // Nacht-Review 12.12. (D-1611): «Alle» closes the bar — the overview in which every step can be taken back too.
        return StatusBar::process(array_map(static fn (string $stage): array => $counts === null ? [$stage, $names[$stage]] : [$stage, $names[$stage], (int) ($counts[$stage] ?? 0)], Stage::STEPS),
            $active, static fn (string $stage): string => self::url($stage), [],
            $counts === null ? [self::ALL, __('All', 'taxmod-sales')] : [self::ALL, __('All', 'taxmod-sales'), (int) array_sum($counts)]);
    }

    /**
     * admin-post: capability → nonce → validate → sanitize → act → back to the stage it came from (CD-5, D-1254).
     */
    public function handle(string $action): void
    {
        $stage = self::stageOf((string) ($_POST['stage'] ?? ''));
        $back  = self::url($stage ?? Stage::SOLD);

        ListPage::act(function () use ($action, $stage): string {
            if (! current_user_can(\TaxmodSales\WordPress\SalesRights::SELL)) {
                ListPage::fail(__('No permission.', 'taxmod-sales'));
            }

            ListPage::nonce(self::NONCE);

            if ($action === self::CARRY_OVER) {
                try {
                    $carried = $this->service->carryOver();
                } catch (SalesError $error) {
                    ListPage::fail(SalesPage::reason($error));
                }

                return add_query_arg(['msg' => 'carried', 'n' => $carried], self::url($stage ?? Stage::SOLD));
            }

            if ($action === self::PACKING) {
                $this->packing();

                return add_query_arg(['msg' => 'packed'], self::url(Stage::PACK));
            }

            if ($stage === null) {
                ListPage::fail(__('Unknown stage.', 'taxmod-sales'));
            }

            // A row button says way and sale in one value («next:<id>»): all rows share one form outside the table.
            [$way, $sale] = array_pad(explode(':', sanitize_text_field(wp_unslash((string) ($_POST['do'] ?? ''))), 2), 2, '');
            $forward      = $action === self::BULK_NEXT || ($action === self::ACTION && $way === 'next');
            $ids          = $action === self::ACTION ? [absint($sale)] : array_values(array_filter(array_map('absint', (array) ($_POST['selected'] ?? []))));
            $ids          = array_values(array_filter($ids));
            $steps        = [];

            try {
                // Nacht-Review 12.12. (D-1611): the overview «Alle» steps each sale from the stage it stands in; a stage page its own.
                foreach ($ids === [] ? [] : ($stage === self::ALL ? Stage::grouped($this->service->sales(), $ids) : [$stage => $ids]) as $from => $some) {
                    $to = $forward ? Stage::next($from) : Stage::previous($from);

                    if ($to !== null) {
                        $steps[$from] = [$to, $some];
                    }
                }

                if ($steps === []) {
                    ListPage::fail(__('No further step here.', 'taxmod-sales'));
                }

                // The outbound place is settled before anything moves, so a refusal leaves every sale where it was.
                $box   = isset($steps[Stage::PROVIDE]) && $forward && $this->service->canProvide() ? $this->box() : 0;
                $moved = 0;

                foreach ($steps as $from => [$to, $some]) {
                    // D-1528 Etappe 2: on from «Bereitstellen» picks into the outbound place, back from «Packen» takes it back.
                    $moved += match (true) {
                        $from === Stage::PROVIDE && $forward && $this->service->canProvide() => $this->service->provide($some, $box),
                        $from === Stage::PACK && ! $forward && $this->service->canProvide()  => $this->service->unprovide($some),
                        default                                                              => $this->service->moveStage($some, $from, $to),
                    };
                }
            } catch (SalesError $error) {
                ListPage::fail(SalesPage::reason($error));
            }

            // A chosen sale that did not move (first or last stage, moved meanwhile) is named as not done, never passed over (A12).
            $left = count($ids) - $moved;
            $rest = $left < 1 ? [] : ['err' => $left, 'why' => rawurlencode(__('is at the start or end of the stages or no longer in this stage.', 'taxmod-sales'))];

            return add_query_arg(($stage === self::ALL ? ['msg' => 'stepped', 'n' => $moved, 'way' => $forward ? 'next' : 'back'] : ['msg' => 'moved', 'n' => $moved, 'to' => $to]) + $rest, self::url($stage));
        }, $back);
    }

    /**
     * D-1618: the dialog's buttons say what and for which sale («add:<sale>», «take:<sale>», «drop:<sale>:<line>»); each is one
     * act with one undo (D-1611). The goods issue takes the packaging along; its Storno gives it back.
     */
    private function packing(): void
    {
        $parts = explode(':', sanitize_text_field(wp_unslash((string) ($_POST['packing_do'] ?? ''))));
        $sale  = absint($parts[1] ?? 0);

        try {
            match ($parts[0]) {
                'add'   => $this->service->addPacking($sale, is_array($_POST['packing'] ?? null) ? wp_unslash($_POST['packing']) : []),
                'take'  => $this->service->takeSuggestion($sale, Packing::suggest($this->service->sales(), $this->service->sale($sale))),
                'drop'  => $this->service->dropPacking($sale, absint($parts[2] ?? 0)),
                // Shop S2: the size class chosen in the dialog, or 0 to empty it again.
                'size'   => $this->service->setSize($sale, absint($_POST['size_class'] ?? 0)),
                'unsize' => $this->service->setSize($sale, 0),
                // 2.0 G4: the shipping method chosen in the dialog, or 0 to empty it again.
                'method'   => $this->service->setMethod($sale, absint($_POST['shipping_method'] ?? 0)),
                'unmethod' => $this->service->setMethod($sale, 0),
                default => ListPage::fail(__('Unknown action.', 'taxmod-sales')),
            };
        } catch (SalesError $error) {
            ListPage::fail(SalesPage::reason($error));
        }
    }

    /**
     * D-1618: what a sale is packed in, and the dialog to change it — the lines, the last packaging used for its material as a
     * proposal, and a new line chosen with the modeller's controls (only the branch «Verpackung»).
     *
     * @param list<Sale>          $sales  all sales, for the proposal
     * @param array<int, string>  $labels material → label
     */
    private function packingCell(Sale $sale, array $sales, array $labels, ?array $size = null, ?array $method = null): string
    {
        $form  = 'taxmod-sales-pack-' . $sale->id;
        // Nacht-Review 12.12., Nr. 6 (D-1680): the packaging material is a link to that material.
        $line  = static fn (PackingLine $l): string => esc_html(ListPage::number($l->count, 2) . ' × ') . Link::to(OffersPage::materialUrl($l->material), $labels[$l->material] ?? '#' . $l->material);
        $shown = implode('<br>', array_map($line, $sale->packing));
        $rows  = implode('', array_map(fn (PackingLine $l): string => '<p>' . $line($l) . ' '
            . ListPage::iconButton(ListPage::ICON_DELETE, __('Remove row', 'taxmod-sales'), '', 'packing_do', 'drop:' . $sale->id . ':' . $l->id, $form) . '</p>', $sale->packing));
        $offer = $sale->packing === [] ? Packing::suggest($sales, $sale) : [];
        $body  = '<form method="post" id="' . esc_attr($form) . '" hidden action="' . esc_url(admin_url('admin-post.php')) . '">' . wp_nonce_field(self::NONCE, '_wpnonce', true, false)
            . '<input type="hidden" name="action" value="' . esc_attr(self::PACKING) . '"><input type="hidden" name="stage" value="' . esc_attr($this->stage) . '"></form>'
            . ($rows === '' ? '<p class="description">' . esc_html__('No packaging yet.', 'taxmod-sales') . '</p>' : $rows)
            . ($offer === [] ? '' : '<p>' . esc_html__('Last used:', 'taxmod-sales') . ' ' . implode(', ', array_map($line, $offer)) . ' '
                . ListPage::button(__('Apply', 'taxmod-sales'), '', false, 'packing_do', 'take:' . $sale->id, $form) . '</p>')
            // Ablauf-Test VK06 (23.12., Blocker): the modeller's chooser holds block elements (its tree is <div>s); inside a <p> the
            // browser closes the <p> at the first <div> and with it the dialog's spans, so «Add» fell out of the panel under the
            // chooser's shade and could not be clicked. A <div> holds them.
            . '<div class="taxmod-sales-pack-controls">' . $this->service->packingControls($form) . '</div>'
            . $this->sizeRows($sale, $size, $form)
            . $this->methodRows($sale, $method, $form);
        $shown .= $size === null || $size['chosen'] === 0 ? '' : ($shown === '' ? '' : '<br>') . esc_html(sprintf(__('Size class: %s', 'taxmod-sales'), $this->sizeName($sale, $size['chosen'])));
        $shown .= $this->methodText($method) === '' ? '' : ($shown === '' ? '' : '<br>') . $this->methodText($method);

        return ($shown === '' ? '' : $shown . '<br>') . ListPage::dialogAction('taxmod-sales-pack-dialog-' . $sale->id, __('Pack …', 'taxmod-sales'),
            /* translators: %s: the sale's number */
            sprintf(__('Packaging for sale %s', 'taxmod-sales'), $sale->number), $body, 'packing_do', 'add:' . $sale->id, __('Add', 'taxmod-sales'), $form,
            ListPage::ICON_STORE, false, '', __('Choose packaging; it is booked out with the sale.', 'taxmod-sales'));
    }

    /**
     * Shop S2: the size class in the packing dialog — the proposal from the Versand module preselected, his choice saved with
     * it; «Leeren» takes it back.
     *
     * @param array{chosen: int, suggested: int}|null $size
     */
    private function sizeRows(Sale $sale, ?array $size, string $form): string
    {
        if ($size === null) {
            return '';
        }

        $choice  = $this->service->sizeChoice($sale);
        $classes = $choice['classes'];

        if ($classes === []) {
            return '';
        }

        $taken = $size['chosen'] > 0 ? $size['chosen'] : $choice['suggested'];
        $hint  = $choice['suggested'] > 0
            ? sprintf(__('Suggestion: %s', 'taxmod-sales'), $classes[$choice['suggested']] ?? '#' . $choice['suggested'])
            : __('No suggestion (a material has no size class).', 'taxmod-sales');

        return '<h4>' . esc_html__('Size class', 'taxmod-sales') . '</h4><p class="description">' . esc_html($hint) . '</p>'
            . '<p>' . ListPage::field(\Taxmod\Core\Description\InputKind::Choice, 'size_class', (string) $taken, ['choices' => $classes, 'form' => $form, 'label' => __('Size class', 'taxmod-sales')]) . ' '
            . ListPage::button(__('Confirm size class', 'taxmod-sales'), '', false, 'packing_do', 'size:' . $sale->id, $form)
            . ($size['chosen'] > 0 ? ' ' . ListPage::iconButton(ListPage::ICON_UNDO, __('Clear size class', 'taxmod-sales'), '', 'packing_do', 'unsize:' . $sale->id, $form) : '') . '</p>';
    }

    /**
     * 2.0 G4 (Stefan 27.12.): the shipping method in the packing dialog — what the buyer took at eBay preselected, his choice
     * saved at the sale; «Leeren» takes it back. The Versand module reads it for «Porto kaufen».
     *
     * @param array{chosen: int, ebay: int}|null $method
     */
    private function methodRows(Sale $sale, ?array $method, string $form): string
    {
        $names = $method === null ? [] : $this->service->methodNames();

        if ($names === []) {
            return '';
        }

        $taken = $method['chosen'] > 0 ? $method['chosen'] : $method['ebay'];
        $hint  = $method['ebay'] > 0
            ? sprintf(__('From the eBay order: %s', 'taxmod-sales'), $names[$method['ebay']] ?? '#' . $method['ebay'])
            : __('What the buyer chose; for a sale without eBay choose it here.', 'taxmod-sales');
        $tree  = [['depth' => 0, 'name' => __('Shipping methods', 'taxmod-sales'), 'records' => $names, 'node' => 0]];

        return '<h4>' . esc_html__('Shipping method', 'taxmod-sales') . '</h4><p class="description">' . esc_html($hint) . '</p>'
            . '<div class="taxmod-sales-pack-controls">' . RecordPick::field('shipping_method', $tree, $taken > 0 ? $taken : null, $form, true, __('Shipping method', 'taxmod-sales')) . '</div>'
            // Design-Nachtcheck 28.12. (G28): saving is the disk, through the renderer.
            . '<p>' . ControlMarkup::button(Control::saving('packing_do', 'method:' . $sale->id, __('Save shipping method', 'taxmod-sales'), __('Save shipping method', 'taxmod-sales'), form: $form))
            . ($method['chosen'] > 0 ? ' ' . ListPage::iconButton(ListPage::ICON_UNDO, __('Clear shipping method', 'taxmod-sales'), '', 'packing_do', 'unmethod:' . $sale->id, $form) : '') . '</p>';
    }

    /** @param array{chosen: int, ebay: int}|null $method «Versandart: …» for the row, '' without one. */
    private function methodText(?array $method): string
    {
        $id = $method === null ? 0 : ($method['chosen'] > 0 ? $method['chosen'] : $method['ebay']);

        if ($id === 0) {
            return '';
        }

        $name = $this->service->methodNames()[$id] ?? '#' . $id;

        return esc_html(sprintf(__('Shipping method: %s', 'taxmod-sales'), $name))
            . ($method['chosen'] > 0 ? '' : ' <span class="description">(' . esc_html__('from eBay', 'taxmod-sales') . ')</span>');
    }

    /** @var array<int, array<int, string>> sale → its classes, read once */
    private array $sizeNames = [];

    private function sizeName(Sale $sale, int $class): string
    {
        $this->sizeNames[$sale->id] ??= $this->service->sizeChoice($sale)['classes'];

        return $this->sizeNames[$sale->id][$class] ?? '#' . $class;
    }

    /** The outbound place a step names, or the only one there is; several and none chosen is refused. */
    private function box(): int
    {
        $box    = absint($_POST['box'] ?? 0);
        $places = (new self(Stage::PROVIDE, $this->service))->outbound();

        if ($box === 0 && count($places) > 1) {
            ListPage::fail(__('Several goods-out places: make ready in the stage «Make ready» with the arrow in the row; the place is shown above the list there.', 'taxmod-sales'));
        }

        // The overview «Alle» has no field for the place: the only one there is is taken.
        return $box === 0 && count($places) === 1 ? (int) array_key_first($places) : $box;
    }

    /** @param list<Sale> $shown */
    private function list(array $shown): string
    {
        $canStage = $this->service->canStage();
        $all      = $this->stage === self::ALL;
        $next     = $all ? null : Stage::next($this->stage);
        $previous = $all ? null : Stage::previous($this->stage);
        $names    = self::names();
        $bulk     = ! $canStage ? [] : array_filter($all ? [
            // «Alle» (D-1611): each chosen sale goes one stage on or back from where it stands.
            self::BULK_NEXT => __('One stage forward', 'taxmod-sales'),
            self::BULK_BACK => __('One stage back', 'taxmod-sales'),
        ] : [
            /* translators: %s: the next stage */
            self::BULK_NEXT => $next === null ? '' : self::onLabel($this->stage, $next),
            /* translators: %s: the previous stage */
            self::BULK_BACK => $previous === null ? '' : sprintf(__('Back: %s', 'taxmod-sales'), $names[$previous]),
        ]);
        // VK11 (Ablauf-Test 23.12.): «Verkauft» has no stage before it — its way back is the sale's own, in the bar too.
        $sales    = new SalesPage($this->service);
        $bulk    += $all || $this->stage === Stage::SOLD ? $sales->wayBackBulk() : [];
        // Nacht-Review 12.12. (D3): without the field «Stufe» the steps are grey with the reason, not missing.
        $locked   = $canStage ? '' : __('the field «Stage» is not in the model yet.', 'taxmod-sales');
        // The hidden fields stand before the bar: list-head.js finds the bar only right above the table (one row).
        $html     = '<input type="hidden" name="stage" value="' . esc_attr($this->stage) . '" form="' . esc_attr(self::FORM) . '">' . $this->boxField(self::FORM)
            . ($canStage ? $this->stepForm() : '')
            . Bar::bulk(self::FORM, self::NONCE, $bulk, '', '', true);
        $rows     = '';
        [$free, $labels] = $this->whereFree($shown);
        $packing  = $this->stage === Stage::PACK && $this->service->canPack();
        [$every, $packLabels] = $packing ? $this->packingLabels($shown) : [[], []];
        $sizes    = $packing ? $this->service->sizesOf($shown) : [];
        // 2.0 G4: the shipping method at «Packen», chosen in the packing dialog.
        $methods  = $packing ? $this->service->methodsOf($shown) : [];

        // D-1653: what the boards of a material are delivered without, from their build orders — a hint for the packer and the listing.
        $without  = $this->service->notSuppliedOf($shown);

        foreach ($shown as $sale) {
            $items = implode('<br>', array_map(fn (SoldItem $item): string => esc_html(ListPage::number($item->count, 2) . ' × ') . SalesPage::itemName($item)
                . ($free === null ? '' : $this->lies($item, $free, $labels))
                . ($item->material === null || ! isset($without[$item->material]) ? '' : '<br><span class="description"><strong>' . esc_html(implode(' · ', $without[$item->material])) . '</strong></span>'), $sale->items));
            $rows .= ListPage::row(self::FORM, (string) $sale->id, [
                SalesPage::saleCell($sale),
                ListPage::dateCell($sale->day()),
                esc_html($sale->buyer),
                $items,
                ...($packing ? [$this->packingCell($sale, $every, $packLabels, $this->service->canSize() ? ($sizes[$sale->id] ?? ['chosen' => 0, 'suggested' => 0]) : null,
                    $this->service->canMethod() ? ($methods[$sale->id] ?? ['chosen' => 0, 'ebay' => 0]) : null)] : []),
                ...($all ? [Link::to(self::url(Stage::step($sale->stage)), $names[Stage::step($sale->stage)])] : []),
            ], $this->stepButtons($sale, $all ? Stage::previous($sale->stage) : $previous, $all ? Stage::next($sale->stage) : $next, $locked)
                . ($sale->stage === Stage::SOLD ? ' ' . $sales->wayBack($sale, $this->stage) : ''),
                ListPage::lazyDetails(SalesPage::DETAILS, ['sale' => (string) $sale->id, 'tab' => 'all', 'stage' => $this->stage]));
        }

        // Nacht-Review 12.12., Nr. 35: the object first, then its date — as the Wareneingang («Bestellung», «Bestellt am»).
        $columns = [
            [__('Sale', 'taxmod-sales'), '12em'],
            [__('Sold on', 'taxmod-sales'), '8em'],
            [__('Buyer', 'taxmod-sales'), '10em'],
            [__('Item', 'taxmod-sales')],
            ...($packing ? [[__('Packaging', 'taxmod-sales'), '16em']] : []),
            ...($all ? [[__('Stage', 'taxmod-sales'), '9em']] : []),
        ];

        if ($rows === '') {
            // Nr. 37: the empty line spans every column, the ticks and the actions too.
            $rows = '<tr class="no-items"><td class="colspanchange" colspan="' . esc_attr((string) (count($columns) + 2)) . '">'
                . ($all ? esc_html__('No sales.', 'taxmod-sales') : esc_html__('No sales in this stage.', 'taxmod-sales')) . '</td></tr>';
        }

        return $html . Table::list($columns, $rows);
    }

    /**
     * D-1618: every sale (for the proposals) and the labels of the packaging shown and proposed, one read (CD-7).
     *
     * @param list<Sale> $shown
     * @return array{0: list<Sale>, 1: array<int, string>}
     */
    private function packingLabels(array $shown): array
    {
        $all       = $this->service->sales();
        $materials = [];

        foreach ($shown as $sale) {
            foreach ([...$sale->packing, ...($sale->packing === [] ? Packing::suggest($all, $sale) : [])] as $line) {
                $materials[] = $line->material;
            }
        }

        return [$all, $this->service->labelsOf(array_values(array_unique($materials)))];
    }

    /**
     * On «Bereitstellen» only: where the items lie free and the place names, one ask for the whole list (CD-7).
     *
     * @param list<Sale> $shown
     * @return array{0: array<int, array<int, float>>|null, 1: array<int, string>}
     */
    private function whereFree(array $shown): array
    {
        if ($this->stage !== Stage::PROVIDE || ! $this->service->canProvide() || $shown === []) {
            return [null, []];
        }

        try {
            $free   = $this->service->freeOf($shown);
            $places = array_merge(...array_map(static fn (array $at): array => array_keys($at), array_values($free ?: [[]])));

            return [$free, $this->service->labelsOf(array_values(array_unique($places)))];
        } catch (SalesError) {
            return [null, []];
        }
    }

    /**
     * @param array<int, array<int, float>> $free
     * @param array<int, string> $labels
     */
    private function lies(SoldItem $item, array $free, array $labels): string
    {
        if ($item->isBooked()) {
            return ' <span class="description">' . esc_html__('(already booked out)', 'taxmod-sales') . '</span>';
        }

        if ($item->material === null) {
            return ' <span class="description">' . esc_html__('(no material)', 'taxmod-sales') . '</span>';
        }

        $at = $free[$item->material] ?? [];
        arsort($at);

        // Nacht-Review 12.12., Nr. 6 (D-1680): each place is a link to that place.
        return ' <span class="description">' . ($at === [] ? esc_html__('(no free stock)', 'taxmod-sales')
            : sprintf(
                /* translators: %s: places with free pieces */
                esc_html__('(lies at: %s)', 'taxmod-sales'),
                implode(', ', array_map(static fn (int $place, float $pieces): string => self::placeLink($place, $labels[$place] ?? '#' . $place) . ' ' . esc_html(ListPage::number($pieces, 2)), array_keys($at), $at))
            )) . '</span>';
    }

    /** The page of a place is the stock's: the address its scan opens (filter `taxmod_scan_links`, pure — nothing is read). */
    private static function placeLink(int $place, string $label): string
    {
        $links = (array) apply_filters('taxmod_scan_links', [], 'O', $place);
        $url   = reset($links);

        return is_string($url) && $url !== '' ? Link::to($url, $label) : esc_html($label);
    }

    /** The one form every row's step buttons submit; it stands outside the table so the buttons sit in the Actions cell (Prüftor 20.11.). */
    private function stepForm(): string
    {
        // F62 (Stefan 28.12.2026): a step asks first while a shipping method or other packing choice is unsaved.
        return '<form method="post" id="' . esc_attr(self::STEP_FORM) . '" hidden action="' . esc_url(admin_url('admin-post.php')) . '"' . \TaxmodSales\WordPress\Plugin::leaves() . '>'
            . wp_nonce_field(self::NONCE, '_wpnonce', true, false) . '<input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '">'
            . '<input type="hidden" name="stage" value="' . esc_attr($this->stage) . '">' . $this->boxField(self::STEP_FORM) . '</form>';
    }

    /**
     * On and back as icons in the row's Actions cell (D-1500); the button pressed says which way and which sale. Nacht-Review
     * 12.12. (Nr. 12, D3): the step on first and blue — the row's main function (D-1683) —, its way back after it, as in
     * Wareneingang and Angebote; `$locked` says why neither can act now (grey with the reason, never missing).
     */
    private function stepButtons(Sale $sale, ?string $previous, ?string $next, string $locked = ''): string
    {
        $names = self::names();
        $id    = (string) $sale->id;
        $on    = $next === null ? '' : self::onLabel($sale->stage, $next);
        /* translators: %s: the previous stage */
        $back  = $previous === null ? '' : sprintf(__('Back: %s', 'taxmod-sales'), $names[$previous]);
        $why   = static fn (string $label): string => $locked === '' ? '' : $label . ' – ' . $locked;

        return ($next === null ? '' : ListPage::iconButton('arrow-right-alt', $on, '', 'do', 'next:' . $id, self::STEP_FORM, $why($on), primary: true))
            . ($previous === null ? '' : ' ' . ListPage::iconButton(ListPage::ICON_UNDO, $back, '', 'do', 'back:' . $id, self::STEP_FORM, $why($back)))
            . (Stage::step($sale->stage) === Stage::PACK ? self::shippingLink($sale->id) : '')
            . self::channelActions($sale);
    }

    /** A channel module's own buttons for the row (ROW_ACTIONS); anything but a string is ignored. */
    private static function channelActions(Sale $sale): string
    {
        $html = apply_filters(self::ROW_ACTIONS, '', self::context($sale));

        return is_string($html) && $html !== '' ? ' ' . $html : '';
    }

    /**
     * The step on, named: «Übergeben» from «Packen» (Stefan 28.12.2026: the parcel goes to the carrier, the stock leaves, the
     * platform hears of it), otherwise «Next: <stage>».
     */
    private static function onLabel(string $from, string $next): string
    {
        /* translators: %s: the next stage */
        return Stage::handsOver($from, $next) ? __('Hand over: goods issue, parcel in transit', 'taxmod-sales') : sprintf(__('Next: %s', 'taxmod-sales'), self::names()[$next]);
    }

    /**
     * Nacht-Review 12.12., Nr. 5: «Etikett» says «Porto kaufen und Etikett drucken (Versand)» — the row leads there, where the
     * Versand module (wp_tax_shipping) is active. 2.0 item 64 (provisional): the way names the sale, so the shipment bought
     * there names it in «Verkauf» (Sendungen 149000110531, field 149000110532).
     */
    private static function shippingLink(int $sale): string
    {
        if (! class_exists(\TaxmodShipping\WordPress\Plugin::class)) {
            return '';
        }

        return ' ' . ListPage::iconButton('cart', __('To shipping: buy postage and print label', 'taxmod-sales'),
            add_query_arg(['page' => 'taxmod-lager-modul', 'module' => \TaxmodShipping\WordPress\Plugin::SLUG, 'sale' => $sale], admin_url('admin.php')));
    }

    /**
     * The outbound place «Bereitstellen» puts the goods on when there is only one; with several, the row buttons take the one
     * chosen above the list (RecordPick, D-1488) and the bulk step refuses.
     */
    private function boxField(string $form): string
    {
        $places = $this->outbound();

        return count($places) === 1 ? '<input type="hidden" name="box" value="' . esc_attr((string) array_key_first($places)) . '" form="' . esc_attr($form) . '">' : '';
    }

    /** @return array<int, string> outbound place → label; empty outside «Bereitstellen» */
    private function outbound(): array
    {
        if ($this->outbound === null) {
            try {
                $this->outbound = $this->stage === Stage::PROVIDE && $this->service->canProvide() ? $this->service->outboundPlaces() : [];
            } catch (SalesError) {
                $this->outbound = [];
            }
        }

        return $this->outbound;
    }

    private function notices(): string
    {
        // Stefan 28.12.2026: what a channel module reports after its own act in a step (ROW_NOTICES), e.g. eBay's «reported shipped».
        $channel = apply_filters(self::ROW_NOTICES, '', $this->stage);
        $html    = is_string($channel) ? $channel : '';

        // Stefan 28.12.2026 (Warenausgang-Vorschlag): postage for a parcel that is no sale — the Versand page without a sale.
        if ($this->stage === Stage::PACK && class_exists(\TaxmodShipping\WordPress\Plugin::class)) {
            $html .= '<p class="taxmod-acts">' . ListPage::button(__('Postage without a sale', 'taxmod-sales'),
                add_query_arg(['page' => 'taxmod-lager-modul', 'module' => \TaxmodShipping\WordPress\Plugin::SLUG], admin_url('admin.php')), icon: 'cart') . '</p>';
        }

        if ($this->stage === Stage::PROVIDE && $this->service->canProvide()) {
            $places = $this->outbound();

            if ($places === []) {
                $html .= '<div class="notice notice-warning inline"><p>' . esc_html__('No goods-out place: give a storage place the place function «Goods out».', 'taxmod-sales') . '</p></div>';
            } elseif (count($places) === 1) {
                /* translators: %s: the outbound place */
                $html .= '<p class="description">' . esc_html(sprintf(__('Next books the goods to the goods-out place %s.', 'taxmod-sales'), reset($places))) . '</p>';
            } else {
                $html .= '<p>' . esc_html__('Goods-out place', 'taxmod-sales') . ' '
                    . RecordPick::field('box', [['depth' => 0, 'name' => __('Goods-out places', 'taxmod-sales'), 'records' => $places]], (int) array_key_first($places), self::STEP_FORM, false) . '</p>';
            }
        }
        $n    = absint($_GET['n'] ?? 0);

        if (! $this->service->canStage()) {
            $html .= '<div class="notice notice-warning inline"><p>' . esc_html__('The field «Stage» is not in the model yet: the stages are only shown (from the eBay shipping page), not set.', 'taxmod-sales') . '</p></div>';
        } elseif (! $this->service->carriedOver()) {
            // Prüftor 20.11.: the carry-over writes, so it is an act of its own (CD-5), never a side effect of drawing the page.
            $html .= '<div class="notice notice-info inline"><form method="post" class="taxmod-acts" action="' . esc_url(admin_url('admin-post.php')) . '">'
                . wp_nonce_field(self::NONCE, '_wpnonce', true, false) . '<input type="hidden" name="action" value="' . esc_attr(self::CARRY_OVER) . '">'
                . '<input type="hidden" name="stage" value="' . esc_attr($this->stage) . '"><p>'
                . esc_html__('The stages of the eBay shipping page are not on the sale yet; until then they are read from there.', 'taxmod-sales') . '</p> '
                . ListPage::button(__('Take stages from eBay', 'taxmod-sales'), '', false, 'submit', __('Take stages from eBay', 'taxmod-sales')) . '</form></div>';
        }

        if (sanitize_key((string) ($_GET['msg'] ?? '')) === 'carried') {
            /* translators: %d: number of sales */
            $html .= '<div class="notice notice-success"><p>' . esc_html(sprintf(_n('The stage of %d sale was taken from the eBay shipping page.', 'The stage of %d sales was taken from the eBay shipping page.', $n, 'taxmod-sales'), $n)) . '</p></div>';
        }

        if (sanitize_key((string) ($_GET['msg'] ?? '')) === 'packed') {
            $html .= '<div class="notice notice-success"><p>' . esc_html__('Packaging saved.', 'taxmod-sales') . '</p></div>';
        }

        if (sanitize_key((string) ($_GET['msg'] ?? '')) === 'stepped' && ! Bulk::nothingDone()) {
            $html .= '<div class="notice notice-success"><p>' . esc_html(sanitize_key((string) ($_GET['way'] ?? '')) === 'back'
                /* translators: %d: number of sales */
                ? sprintf(_n('%d sale one stage back.', '%d sales one stage back.', $n, 'taxmod-sales'), $n)
                /* translators: %d: number of sales */
                : sprintf(_n('%d sale one stage forward.', '%d sales one stage forward.', $n, 'taxmod-sales'), $n)) . '</p></div>';
        }

        $to = self::stageOf((string) ($_GET['to'] ?? ''));

        if (sanitize_key((string) ($_GET['msg'] ?? '')) === 'moved' && $to !== null && $to !== self::ALL && ! Bulk::nothingDone()) {
            /* translators: 1: number of sales, 2: stage */
            $html .= '<div class="notice notice-success"><p>' . esc_html(sprintf(_n('%1$d sale to «%2$s».', '%1$d sales to «%2$s».', $n, 'taxmod-sales'), $n, self::names()[$to])) . '</p></div>';
        }

        // An act in a sale's details (assign, unassign) comes back here with the sales page's own notice.
        return $html . SalesPage::message();
    }

    private static function stageOf(string $raw): ?string
    {
        $raw = sanitize_key($raw);

        // An old address names «Etikett» or «Übergeben»; both stand in «Packen» now (Stefan 28.12.2026).
        return in_array($raw, [...Stage::ALL, self::ALL], true) ? ($raw === self::ALL ? $raw : Stage::step($raw)) : null;
    }

    /** @return array<string, string> stage → its name on screen and in the navigation */
    public static function names(): array
    {
        return [
            Stage::SOLD      => __('Sold', 'taxmod-sales'),
            Stage::PROVIDE   => __('Staging', 'taxmod-sales'),
            Stage::PACK      => __('Pack', 'taxmod-sales'),
            Stage::TRANSIT   => __('In transit', 'taxmod-sales'),
            Stage::DELIVERED => __('Delivered', 'taxmod-sales'),
        ];
    }

    /** The page's explanation behind the «?» (D-1526). */
    private static function hint(string $stage): string
    {
        return match ($stage) {
            self::ALL        => __('All sales with their stage. Every step can be moved forward and back here, singly or for several.', 'taxmod-sales'),
            Stage::SOLD      => __('New sales of all channels. Next as soon as the goods are to be staged.', 'taxmod-sales'),
            Stage::PROVIDE   => __('Pick the goods and put them on the goods-out place.', 'taxmod-sales'),
            Stage::PACK      => __('Pack the staged goods, add inserts, buy postage and print the label. «Hand over» only once the parcel is in the mailbox or shop: the stock leaves and the platform hears of it.', 'taxmod-sales'),
            Stage::TRANSIT   => __('Handed over, in transit with the carrier. Back to «Pack» cancels the goods issue.', 'taxmod-sales'),
            default          => __('Arrived at the buyer.', 'taxmod-sales'),
        };
    }

    /** @param array<string, string> $args more of the address, e.g. ['filter' => self::OVERDUE] on «Alle» */
    public static function url(string $stage, array $args = []): string
    {
        return add_query_arg(['page' => 'taxmod-lager-modul', 'module' => self::slug($stage)] + $args, admin_url('admin.php'));
    }
}
