# Taxmod Sales («Verkauf»)

Sales for the [Taxonomy Modeller](https://github.com/sfambach/wp-taxonomy-modeler), shown inside the logistics navigation of
[Taxmod Stock](https://github.com/sfambach/wp_tax_stock) under **Warenausgang › Verkäufe**.

- Every sale of every channel (today eBay, from the modeller's import) with its items and where it stands:
  **Zuzuordnen** (an item has no material) → **Zu buchen** → **Gebucht**.
- **Material zuordnen**: the modeller's own record choice for the item's material; items of the same article without a
  material can take it along in the same step.
- **Material zuordnen …** as a bulk action: tick several sales, choose one material in the same choice, and every item
  without a material in them gets it (one write). A ticked sale with two different articles without a material is refused.
- **Buchen**: each item leaves the oldest lot of its material that still holds it. Where no lot does — sales from before the
  stock was kept — a lot is recorded first («Nacherfassung», on the day of the sale) and the item leaves that one (D-1260).
  The bookings go through Taxmod Stock (filters `taxmod_stock_lots_of`, `taxmod_stock_book_backfill`,
  `taxmod_stock_book_sale`, Taxmod Stock 0.64.27); the lot is written to the item.
- Every step can be taken back (D-1010): «Zuordnung lösen» empties an item's material, «Buchung zurücknehmen» cancels the
  goods issue at the stock (`taxmod_stock_cancel_sale` with the sale, a Storno) and empties the items' lots; a recorded lot
  stays, as the proof where the piece came from (D-1262).

- **Warenausgang (D-1528)**: one process for every channel, each stage a screen of its own in the navigation with its open
  sales: **Verkauft → Bereitstellen → Packen → Etikett → Übergeben → Unterwegs → Zugestellt**. The stage is the field «Stufe»
  of the sale; menu and process bar read the same count. Until the field is in the model the stages are only shown, read from
  the eBay shipping page (`taxmod_ebay_stages`); once it is there, the button «Stufen aus eBay übernehmen» writes them into the field once (an act of its own, CD-5) and that option is no longer read.
  On from **Bereitstellen** picks every item not yet booked into the place with the function «Warenausgang» (`taxmod_stock_book_pick`, the
  sale as Bezug, the fullest place first) and moves the sale to «Packen» in one act; back from «Packen» takes the pick back
  (`taxmod_stock_cancel_pick`). An item booked before (D-1260) has left the stock and is not picked. No eBay message yet.

- **Anleitungen (D-1690)**: the filter `taxmod_sales_instructions` answers, for sale numbers, each item's instruction addresses —
  the published posts («Beiträge») of the revision its material was built from, else of the board, else of the project (an old
  sale without a material: the project it names). A fixed number of reads; only published posts of this site. The eBay insert
  prints a QR code for each. Roles (optional): `assembled_revision`, `bare_board_revision`, `board_revisions`, `project_boards`
  (set by the manufacturing), `item_project`, `posts`, `post_address`, `offer_channel` (bundled in `roles-live.json`).

- **Angebote (INF-074, D-976, D-977)**: Warenausgang › Angebote. «Anlegen und füllen» makes an offer for a material: its name as
  title, what lies in stock as quantity, the default postage, and the text from the standard texts («Angebotsbausteine», one
  record per block, placeholders `{titel} {beschreibung} {projekt} {github} {anzahl} {preis} {porto} {material} {verpackung}
  {gewinn}`; a line whose placeholder stays empty falls away). «Standardtexte anlegen» writes his approved texts of 2026-12-04
  as the first blocks. The text stays editable at the offer; «Text neu füllen» composes it again. The costs: the mean landed
  price of the purchases its lots came from, the packing from the page's defaults, the profit what is left of the price.
  The description comes from the first published post of the material's revision, board or project (the D-1690 chain).
  Then, through the eBay module's filters (`taxmod_ebay_listing_*`, wp_tax_api_ebay): **Vorbereiten** (unpublished at eBay),
  **Einstellen** (after a question with price, postage and quantity; administrators only, a day's limit — D-978),
  **Aktualisieren**, **Beenden** (back to prepared) and **Zurücknehmen** (back to draft) — every step goes back (D-1611).
  Roles (optional until the model change is in): nodes `offer`, `offer_block`; fields `offer_material`, `offer_count`,
  `offer_price`, `offer_postage`, `offer_text`, `offer_ebay_offer`, `offer_listing`, `block_text`; optional `offer_category`,
  `block_position`, `project_repository`.

- **Größenklasse beim Packen (Shop S2)**: in the packing dialog the Versand module's proposal (`taxmod_shipping_size_class_suggest`,
  from the items' materials) is preselected; «Größenklasse bestätigen» writes the class chosen and the proposal of now to the
  sale (roles `sale_size_class`, `sale_size_suggested`, optional) — the deviations are there to be evaluated; «leeren» takes it back.
- **Versandart (2.0 G4, Stefan 27.12.)**: in the packing dialog the sale's shipping method is chosen from the Versand module's
  «Versandarten» (`taxmod_shipping_methods`) and kept at the sale (role `sale_shipping_method`, optional); a sale from eBay is
  preset with the method of the service the buyer took (`taxmod_ebay_order_service` → `taxmod_shipping_method_of_service`).
  «Etikett» shows it; the Versand module reads it through `taxmod_sales_shipping_method` for «Porto kaufen». «Leeren» takes it back.
- **Kanäle (Shop S2)**: an offer's channel is a strategy (`TaxmodSales\Core\Channel\Channel`). The offer names it in its
  field «Kanal» (role `offer_channel`, a company like at the sale, D-1487; none = eBay); the company's name picks the channel.
  - Channel plugins register in `taxmod_sales_channels`: a `Channel` object, or an array `['label' => 'eBay', 'prefix' =>
    'taxmod_ebay_listing_', 'address' => 'https://www.ebay.de/itm/%s']` — then the plugin answers the filters
    `<prefix>ready|check|prepare|publish|quantity|end|delete` and needs no class of this module. Until the eBay module
    registers itself, its listing filters are taken as the channel «ebay».
  - Channels without an interface (default AmiBay, Kleinanzeigen; named in the offers' defaults): «Vorbereiten» gives the text
    as BBCode and the task «einstellen»; he posts it, enters where, «Eingestellt»; when nothing is left the task «entfernen»
    shows, «Entfernt» ends it here. The tasks stand above the list.
  - **Mengenabgleich**: every prepared or listed offer shows what its contingent (its open reservation at the stock, subject =
    the offer, `taxmod_stock_reservations_of`) or the free stock allows; offers without a contingent share what is free and
    reserved for nobody (Mehrfachangebot). Free = stock (`taxmod_stock_reserved_of`, else the lots) less sales not yet booked.
    An offer with nothing left ends at a channel with an interface and gets the task «entfernen» by hand. Runs with the button
    «Mengen abgleichen» and at most every 15 minutes while the offers' page is drawn.
  - **Platforms of one offer (Stefan 28.12.2026)**: an offer holds material, quantity, price, postage, text and pictures once;
    each further platform is a row (a record of «Angebote» whose field «Hauptangebot», role `offer_main`, names the offer) with
    its own channel, state and number, and optionally its own price and highest quantity (`offer_cap`). One quantity and one
    reservation (the offer's) for all; the pieces shown never add up to more than are free (`Allocation::shares`): platforms
    without an interface keep their pieces first (default at most 1), platforms with an interface show the rest and follow each
    sale. Sold by hand there: the row goes back to «Vorbereitet» (task «einstellen» while something is free). Sold elsewhere
    while the platform shows more than its share: task «Menge anpassen» (`offer_shown` = what he set there). Blocks whose
    «Verwendung» names a platform go into that platform's text only; the line with {meine_angebote} stays on eBay.
  - **Versandstaffel**: the offers' postage is the first article; each further article and the cap are kept with the defaults
    (2,90 € / +0,30 € / max. 5,90 €). Other modules read it through `taxmod_sales_postage_scale` (the eBay module sets it as its
    combined shipping).

Concept and decisions: [`docs/pakete/verkauf/konzept.md`](https://github.com/sfambach/wp-taxonomy-modeler/blob/main/docs/pakete/verkauf/konzept.md),
D-1260 in the modeller's decision log.

## Requirements

- Taxonomy Modeller 0.2.180 or newer (`ModelDoor`, the shared list page, the one role table D-1394, `ListPage::listHead` D-1526).
- Taxmod Stock for the navigation; for booking, the stock's sale bookings; for «Bereitstellen» Taxmod Stock 0.64.187 (field
  «Platzfunktion» on the place, `taxmod_stock_places_with_function`, `taxmod_stock_cancel_pick`).
- Two fields on «Verkaufte Artikel»: «Material» (record reference to the material node, 0..1) and «Bestandsposten»
  (aggregation to the lots, 0..1). Their ids are roles in the modeller's role table (D-1394); until every role is set, the
  page lists the missing ones.
- For the stages: the field «Stufe» on «Verkäufe» pointing at the constants «Warenausgangsstufen» (roles `sale_stage`,
  `stage_sold` … `stage_delivered`, optional).

## Layout

- `src/Core`: domain, no WordPress (CD-1): the roles it reads, sales and items, the booking plan, the provision lines.
- `src/WordPress`: the boundary: the model gateway, the service and the admin page.
- `tests/Core`: PHPUnit, no WordPress.

## Not yet built

- The shipment record, the eBay shipping page moving here, stock leaving at «Übergeben» (D-1528 stages 2–4); returns, payment.
- A sale entered by hand.

## Authors

- **Stefan Fambach** (SteFam) – idea and concept, review and testing – https://www.fambach.net
- **Claude** (Anthropic AI) – implementation, via Claude Code

## AI disclosure

This project is built with AI assistance. Stefan Fambach had the idea, wrote the concept and reviews and tests every change; the implementation (code and documentation) is written largely by Claude (Anthropic) via Claude Code.

- **Shop S3 (catalogue for the shop window)**: the filter `taxmod_shop_catalog` answers the public shop window
  ([wp_tax_shop](https://github.com/sfambach/wp_tax_shop)) with what runs at a channel: product = the revision the material was
  built from (else the material), variant = the material, buy links = its listed offers with the channel's address, costs =
  the material's landed price and the consumables (packing never on its own). Title «Project Revision», post and excerpt from
  the D-1690 chain, picture from the material. Kept ten minutes (transient), forgotten on every write of an offer.
