# FisHotel ShipTracker - Project Overview & Instruction Manual

**Version:** 1.10.2
**Author:** FisHotel
**Type:** WordPress / WooCommerce Plugin (Proprietary)
**Repository:** Dierks27/fishotel-shiptracker

---

## What This Plugin Does

FisHotel ShipTracker is a self-hosted shipment tracking plugin for WooCommerce. It connects to UPS and USPS via their OAuth 2.0 APIs, automatically polls for tracking updates, and keeps your customers informed with branded email notifications. USPS can optionally be routed through EasyPost (a tracking aggregator) so packages printed under any Mailer ID can be tracked despite the April 2026 USPS Access Control restriction.

Key capabilities:
- Automatic tracking of UPS and USPS shipments
- Optional EasyPost routing for USPS (webhook-driven, MID-independent)
- Branded HTML email notifications on every status change
- Customer-facing tracking on the My Account page
- Admin analytics dashboard with date range filtering
- WordPress admin dashboard widget for at-a-glance status
- Ship Date column on WooCommerce Orders page
- Records what each box actually cost to ship (label cost, box size, weight, where the label was bought) and reports it against the shipping customers paid
- Supplies (boxes, bags, heat packs, ice packs, foam, paper): a purchase log, stock on hand with recounts and a reorder notice, and the materials each box used — so "cost" is label + materials
- Local pickups and orders that went in another order's box, recorded on the order without inventing a shipment
- A shipping cost known before its tracking number (a box a supplier ships), kept on the order until a box takes it
- Migration tool for importing from AST/TrackShip plugins
- Updates from the WordPress Plugins page, read from the GitHub `main` branch (no releases)
- **USPS Letter tracking**: stamped First-Class letters with an Intelligent Mail barcode (IMb), tracked through USPS IV-MTR scans

---

## Requirements

- WordPress 5.8+
- PHP 7.4+
- WooCommerce 7.0+ (tested up to 9.6)
- UPS and/or USPS OAuth API credentials

---

## Installation

1. Download the zip of the `main` branch from GitHub (Code > Download ZIP). There are no GitHub releases.
2. WordPress Admin > Plugins > Add New > Upload Plugin > select ZIP > Install Now.
3. Activate the plugin.
4. Navigate to **ShipTracker > Settings** to configure.

GitHub's Download ZIP unpacks to `fishotel-shiptracker-main`: it is for a FIRST install only. Uploaded over an installed ShipTracker it becomes a second copy (WordPress offers "Activate Plugin", not "Replace current with uploaded"; activating it fails with "Cannot redeclare"). "Replace current with uploaded" needs a zip whose folder inside is `fishotel-shiptracker` (`git archive --prefix=fishotel-shiptracker/ HEAD`, which also applies `.gitattributes`).

For updates: the plugin reads the version on the `main` branch every six hours. When it is higher than the installed one, the Plugins page offers the update like any other plugin's ("update now"). See "Auto-Update Mechanism".

---

## Admin Menu Structure

After activation, the plugin adds a **ShipTracker** menu (airplane icon) with:

| Menu Item | Slug | Description |
|-----------|------|-------------|
| Shipments | `fst-dashboard` | Main shipment list with filters and sorting |
| Analytics | `fst-analytics` | Charts, KPIs, and date range reporting |
| Settings | `fst-settings` | All configuration (tabs described below) |

The **Migration** tool is located under Settings > Migration tab.

---

## Settings Tabs

### General
- **Default Carrier** - Pre-selected carrier when adding shipments (UPS or USPS)
- **Auto-Detect Carrier** - Automatically identifies carrier from tracking number format
- **Auto-Complete Orders** - Marks WooCommerce orders as "Completed" when shipment is delivered

### Carriers
- **UPS** - Client ID, Client Secret, Test Connection button
- **USPS** - Client ID, Client Secret, Test Connection button
- **EasyPost (USPS Aggregator)** - Production/Test API keys, Webhook Secret (with Generate button), Test Mode, USPS Routing (Auto/Always/Never), Test Connection button, the read-only Webhook URL to paste into the EasyPost dashboard, and "USPS packages not yet with EasyPost" (the one-time registration, see below)

Credentials are OAuth 2.0 client credentials obtained from:
- UPS: https://developer.ups.com
- USPS: https://developer.usps.com
- EasyPost: https://www.easypost.com (API key + webhook secret)

**The one-time EasyPost registration** ("backfill"): `FST_EasyPost::backfill_active_shipments()` sends one `POST /trackers` for every USPS shipment that is not delivered and has no EasyPost tracker, and EasyPost charges for each. It runs from `FST_Tracker::maybe_run_easypost_backfill()` (`fst_poll_shipments`, priority 20) only while a request is waiting and a key is saved. The request is the option `fst_easypost_backfill_request` (an array `source`, `time`, `version`; `FST_Backfill_Request`), written from exactly two places: the button in this section (`fst_easypost_backfill` AJAX action, `manage_woocommerce` + nonce `fst_nonce`: says how many USPS records — `FST_Backfill_Request::summary()`, old Unknown / Label Created records included, with the oldest date — confirms, can be cancelled until the next tracking run) and the database step / activation of a site whose STORED `fst_db_version` is below 1.1.0 (from before EasyPost support). Never by an update, never by activating a site at 1.1.0 or later, never on a first install. The option 1.10.0 and earlier used, `fst_easypost_backfill_pending` (set on every activation), is never acted on and is deleted on every page load (`FisHotel_ShipTracker::init()`, before the tracker exists), at the start of every tracking run, in `maybe_update()` and in `activate()`.

**EasyPost routing modes:** `auto` uses EasyPost when configured (recommended), `always` prefers EasyPost for every USPS shipment, `never` forces direct USPS polling. When configured, new USPS shipments are registered with EasyPost (which pushes updates to the webhook), USPS direct polls that hit a 403 are auto-promoted to EasyPost, and EasyPost-tracked shipments are skipped in the cron poll loop.

### Status Actions
Configure what happens when a shipment reaches each status:
- Send customer email (yes/no)
- Send admin email (yes/no)
- Change WooCommerce order status (No Change / Completed / Processing / On Hold)

Configurable for each status: Label Created, Pre-Transit, In Transit, Out for Delivery, Delivered, Exception, Available for Pickup, Return to Sender, Delivery Failed.

### Email Designer
Customize the subject and body of emails sent for each shipment status.

**Available shortcodes:**
- `{customer_name}`, `{order_number}`, `{tracking_number}`, `{carrier}`
- `{status}`, `{status_detail}`, `{est_delivery}`, `{ship_date}`
- `{carrier_tracking_url}`

**Widget shortcodes (render HTML):**
- `{tracking_progress}` - Visual progress bar
- `{tracking_events}` - Recent tracking updates list
- `{order_summary}` - Order items and total
- `{track_button}` - "Track on carrier site" button

Leave fields blank to use built-in defaults. Use the **Send Test Email** button to preview.

### Tracking Page
Customize the customer-facing tracking display colors:
- Background Color, Accent Color, Text Color
- Custom CSS field for additional styling

### Letters
USPS letter tracking. The tab starts with a prerequisites checklist.
- **Barcode** - Mailer ID (6 or 9 digits), CRID, Service Type ID (STID; the help says "Type 310", and warns when it is not 310), Barcode ID (`00`), serial counter (read-only, with a safe reset), encoder self-test
- **Label** - Return address, label size (4×6 landscape-on-envelope default / 4×6 portrait / #10 envelope / custom), printer dpi
- **Timing** - "Count a letter as delivered N hours after its last scan at the customer's post office" (default 24); "With no scan there, count it as delivered N days after you click Mark mailed" (`delivered_no_scan_days`, default 10, whole days 3–60 — `FST_Letters::no_scan_delivered_days()`); no-scan flag (days, default 5) and resend offer (days, default 14), both notes for the owner only while USPS scans are on
- **Letter emails** - "An order with a package and a sticker letter" tick box (`quiet_completed_with_package`, off); "Replies go to" (`reply_to`; empty = the address of the theme's Contact page, else WooCommerce's "From" address, else the admin's — `FST_Letters::reply_address()`, sent as `Reply-To`); on/off and subject/body for the customer's two e-mails — 1. Mailed (on) and 2. At the local post office (on, the last e-mail) — and the extra "should be in your mailbox" (off); shortcodes `{letter_item_names}`, `{letter_items_short}`, `{letter_items}`, `{letter_contents}`, `{customer_name}`, `{order_number}`, `{ship_date}`, `{tracking_events}`, `{tracking_progress}`; admin flag emails
- **USPS scans (IV-MTR)** - On / Off, BCG username and password (encrypted; typing them switches scans On in the same save), Test IV-MTR connection (refuses with no Mailer ID / STID), scan code overrides. These are BCG credentials, separate from the developers.usps.com client ID/secret. A login that stops working after the test passed switches scans off (`FST_IVMTR::mark_broken()`, option `fst_ivmtr_broken`, admin notice) after ONE failed login per cron run — `FST_Letters::poll_due_letters()` stops at the first `fst_ivmtr_*` error.

### Advanced
- **Polling Interval** - How often to check carriers for updates (seconds, minimum 300)
- **Debug Logging** - Writes detailed logs to `wp-content/fst-debug.log`
- **Data Retention** - How long to keep shipment history in days (0 = forever, default 1095 / 3 years)

### Boxes & label costs
Three editable lists, all empty until the owner fills them in (nothing is seeded), saved through the normal settings form:
- **Standard Boxes** - name + length, width, height in inches. Offered as a dropdown wherever a label cost is entered; a box name is also accepted as `box_dims` and stored as its size. Since 1.9.18 each box also holds what it starts with: `foam_cost` and `paper_cost` (two separate flat amounts, "0.00" by default), `paper_feet` (feet of paper per box, optional) and `ice_packs` (how many when cooling is needed). Option `fst_standard_boxes`, read with `FST_Settings::get_standard_boxes()`.
- **Label Sources** - the partners labels are bought through (e.g. "Partner A", "Partner B"). Option `fst_label_sources`, read with `FST_Settings::get_label_sources()`. A shipment may still hold free text that is not on the list.
- **Supplies** - name, unit (`each` / `sheets` / `feet` / free text), `counted` ("count it down"), `reorder_level` (counted supplies only), and an optional `role` so the rest can find it: `heat_pack`, `ice_pack`, `fish_bag`, `foam`, `paper`, or `box` with `box_name` = one standard box. At most one supply per role, except `box` (one per standard box); a second one keeps its row and loses the role. A standard box renamed in a save takes its box supply along (`FST_Settings::renamed_boxes()`: rows are posted under the number they were shown with). The `foam` supply also keeps `sheet_length` / `sheet_width` in feet (8 and 4 by default) and `thickness` (0.5 in). Options `fst_supplies` and `fst_supply_last_id` (ids are stable and never reused); read with `FST_Supplies::get_supplies()` (adds `price_each`, `on_hand`, `recount_needed`, `low`) or `get_supplies_raw()` (no database).
- **Foam waste** - `fst_foam_waste_percent`, 15 by default; only used by the foam suggestion.

Beside each standard box's foam and paper cost a **suggestion** is shown with its working, and filled in only when it is clicked (`.fst-suggestion` in admin.js): foam = box surface 2(LW + LH + WH) in square feet × the price per square foot of the latest foam purchase (total paid ÷ sheets ÷ sheet area) × (1 + waste percent) — `FST_Supplies::foam_suggestion()`; paper = `paper_feet` × the price per foot of the latest paper purchase — `paper_suggestion()`. Nothing uses a suggestion until the owner saves it as the box's amount.

Below the settings form, **Purchases & stock** (forms of their own: `manage_woocommerce` + nonce `fst_supply_action`, handled by `FST_Settings::handle_supply_action()`):
- **Log / correct / remove a purchase** - supply, date, how many, total paid, note. Table `wp_fst_supply_purchases`. Price each = total paid ÷ how many of the LATEST purchase (by date, then id) — `FST_Supplies::latest_purchase()` / `price_each()`, four decimals.
- **Stock** (counted supplies) - on hand = bought − used ± recounts (`FST_Supplies::get_stock()`: three `SUM … GROUP BY supply_id` queries). **Recount** sets the real number and stores the difference with the date and who (`wp_fst_supply_counts`). Never negative on screen: below zero shows 0 with "recount needed".
- **Reorder notice** - counted supplies at or under their reorder level, with on hand: at the top of the Supplies list and on the dashboard widget (`FST_Settings::render_reorder_notice()`), and for other plugins `apply_filters( 'fst_low_supplies', array() )` → `FST_Supplies::get_low_supplies()` rows (`id`, `name`, `unit`, `on_hand`, `reorder_level`, `recount_needed`).

Below the lists, **Import label costs** (its own form: `manage_woocommerce` + nonce `fst_import_label_costs`): upload a CSV (2 MB limit, checked before the file is read) or paste the rows.
- The header row is required; columns are found by their header text: tracking / tracking number / tracking #, and cost / amount / total / charge / price. Optional: weight (pounds — a column headed oz / kg is ignored), dimensions / box (or separate Length, Width, Height columns), source.
- The cost column is never guessed: `detect_csv_columns()` returns every header that fits in `cost_candidates` and sets `cost` only when there is exactly one. With more (`Customer Paid Amount` + `Label Amount`) `read_import()` stops with an error naming them and nothing is written. Headers containing order / insur / tax / fee / surcharge / base … are not candidates, so `Base Charge, Fuel Surcharge, Total Charge` still reads `Total Charge`.
- **These labels were bought through** applies to the whole file when it has no source column.
- Only tracking numbers that already exist are touched, and only the four cost fields (not even `updated_at`). Without **Overwrite**, a box that already has a cost keeps it and only its empty fields are filled.
- The report lists: matched, already had a cost, not found, invalid (with row numbers and reasons). A tracking number a spreadsheet turned into scientific notation (`9.40011E+21`) is reported as invalid, never guessed; a tracking number listed twice with different costs is invalid on both rows.
- Handles a UTF-8 / UTF-16 BOM, CRLF, quoted fields and tab- or semicolon-separated text.
- `FST_Label_Cost::import()` lifts PHP's time limit (`set_time_limit( 0 )`) before it writes: every row has its own queries, and a full 2 MB file must not stop part-way without a report.

### Migration
Import tracking data from Advanced Shipment Tracking (AST) or TrackShip plugins:
1. Click **Scan for Tracking Data** to preview what's available
2. Review the summary (orders, shipments, carriers, statuses)
3. Click **Start Import** to create ShipTracker records
4. Safe to run multiple times - duplicates are automatically skipped

---

## Daily Workflow

### Adding Tracking to an Order
1. Go to WooCommerce > Orders > click an order
2. In the **Shipment Tracking** meta box (sidebar), enter the tracking number
3. Select carrier (or leave on auto-detect)
4. Click **Add Tracking**
5. The plugin will immediately poll the carrier API for the first status

Scripts (the Finiship label skill) do the same thing through `POST /fst/v1/shipment` with an application password — see REST API Endpoints below. Both paths call `FST_Order::add_tracking()`; `ajax_add_tracking()` is only a `$_POST` wrapper around it, so the AJAX field names (`order_id`, `tracking_number`, `carrier`, `line_item_ids[]`) and payloads are unchanged.

### Recording What a Box Cost to Ship
The price of a label is known when it is bought, so it is recorded with the tracking number. Four optional fields travel with `add_tracking()` (meta box, `fst_add_tracking`, `POST /fst/v1/shipment`):

| Field | Stored as | Accepted |
|-------|-----------|----------|
| `label_cost` | `DECIMAL(10,2)`, e.g. `18.40` | 0 or more; `$` and thousands separators tolerated (`$1,018.4`); rounded to cents. Negative / non-numeric / a currency sign with no amount (`$`) → `fst_invalid_label_cost` |
| `box_weight` | `DECIMAL(6,2)` pounds | above 0; a trailing `lb` / `lbs` tolerated → else (a unit with no number included) `fst_invalid_box_weight` |
| `box_dims` | `LxWxH` inches, e.g. `10x10x10` | `10x10x10`, `10 x 10 x 10`, `10*10*10`, `10X10X10 in`, a list of three numbers, or the **name** of a standard box (stored as its size) → else `fst_invalid_box_dims` |
| `label_source` | up to 40 characters | free text; a value matching a saved label source takes the saved spelling |

An empty value means "not recorded" and is stored as `NULL` — never `0`. A cost of `0` is a real, recorded cost.

**One box, one cost.** A tracking number is one physical box. When fan-out writes several rows for one tracking number, the four fields are stored on ONE row only (the first row that call created; if a row from an earlier call already holds them, that row keeps holding them) and every other row of the tracking number stays `NULL`. The box is always read by tracking number, never by row, so no sum can count a box twice. When the row holding the fields is removed while sibling rows remain, the fields move to the oldest surviving row (`FST_Shipment::delete()`).

Helpers on `FST_Shipment` (the theme should probe `method_exists( 'FST_Shipment', 'get_order_boxes' )`):
- `get_box_cost( $tracking_number )` → `tracking_number`, `label_cost`, `box_weight`, `box_dims`, `label_source` (decimal strings; `null` = not recorded), `shared_box`, `order_ids[]`, `shipment_ids[]`, `cost_shipment_id`; `null` when no shipment has that number.
- `set_box_cost( $tracking_number, array $fields, $preferred_id = 0 )` → only the keys present change; a `null` value clears that field. Leaves `updated_at` alone.
- `clear_box_cost( $tracking_number )`.
- `get_order_boxes( $order_ids )` → one entry per distinct tracking number of the order(s), oldest first: the `get_box_cost()` keys plus `shipment_id`, `carrier`, `status`, `ship_date`, and since 1.9.18 `materials`, `materials_total`, `total_cost` (see "Recording What Went Into a Box").

**Changing it later:** `FST_Order::set_label_cost( $shipment_id, array $args )`, behind the AJAX action `fst_set_label_cost` (nonce `fst_nonce` in `nonce`, `manage_woocommerce`; POST `shipment_id` + any of the four fields) and `POST /fst/v1/shipment/{id}/cost`. A field sent empty clears it; a field that is not sent is left alone. It acts on the box of that shipment, whichever row is named. AJAX success data / REST 200 body: `message`, `shipment_id`, `tracking_number`, the four fields, `shared_box`, `order_ids[]`, and since 1.9.18 `materials`, `materials_total`, `total_cost`; AJAX errors are a string message, as for `fst_add_tracking`. `materials` may be posted too (alone or with the four fields).

The plugin's own meta box (used when the theme's Shipments box is off) has the same optional fields on the add form — box as a dropdown of the standard boxes plus "Custom size", source as a dropdown when sources are saved — and shows / edits them on each existing shipment.

### Recording What Went Into a Box (Materials)
Besides its label a box costs its materials: lines of supply + quantity + unit cost, and two flat amounts (foam, paper). The record is `FST_Supplies::get_box_materials( $tracking_number )`:

```php
array(
    'lines'      => array( array( 'supply_id' => 3, 'name' => 'Fish bag', 'role' => 'fish_bag', 'unit' => 'each', 'qty' => '6.00', 'unit_cost' => '0.1100', 'cost' => '0.66' ), … ),
    'foam_cost'  => '1.80',
    'paper_cost' => '0.40',
    'total'      => '4.71',
    'split'      => array( 'boxes' => '1.25', 'foam' => '1.80', 'paper' => '0.40', 'bags' => '0.66', 'packs' => '0.60', 'other' => '0.00' ),
)
```
or `null` when none are recorded (a record of zero — foam 0.00, paper 0.00, no lines — is not the same as no record).

Rules:
- **One box, one cost** applies: materials are keyed by tracking number in `wp_fst_supply_usage`, never by shipment row. A fan-out to five source orders stores them once.
- **Snapshots.** Name, role, unit, unit cost and line cost are copied onto the usage row when recorded; the foam and paper amounts are rows of their own (`kind` = `foam` / `paper`, `supply_id` 0, `qty` 0). A later purchase or settings change never rewrites a recorded box. On an edit, a line already on the box keeps its recorded name, role, unit and unit cost — a supply renamed or given another use since does not move a recorded cost to another part of the split; a new line takes the supply as it is now, at the current price each. One exception: a line recorded at 0 was never priced (its supply had no purchase logged yet), so it takes the price each once there is one. `unit_cost` on a line overrides the price, 0 included — and because 0 on record reads as "not priced", a line that must stay free is sent with `unit_cost` 0 each time. Install step: log an opening purchase for every supply before the first box is recorded; until then its lines cost 0.00 and stay so until that box's materials are saved again.
- **Input** (`materials` on `add_tracking()` / `set_label_cost()` / `set_ship_mode()`): `{ lines: [ { supply_id | supply (name), qty, unit_cost? } ], foam_cost, paper_cost }` as an array or a JSON string — `FST_Supplies::normalize_materials()`. Quantities 0 or more with at most 2 decimals and below a million (0 removes the line, the same supply twice is added up) → else `fst_invalid_materials`; unknown supply → `fst_unknown_supply`; money as for `label_cost`. Everything is validated before anything is written.
- **Add** (`fst_add_tracking`, `POST /fst/v1/shipment`): key ABSENT + `box_dims` is a standard box → the defaults below are recorded (only when the box has no materials yet); key present → taken as sent; `null` → none. A custom size records nothing by itself.
- **Update** (`fst_set_label_cost`, `POST /shipment/{id}/cost`): key absent → left alone; `''` / `null` → removed; inside it `lines`, `foam_cost`, `paper_cost` are each kept when absent. Nothing is defaulted. `materials` alone is a valid body.
- **Defaults** (`FST_Supplies::default_materials( $box, $supplies, $prices, $fish_count, $action )`): a standard box → 1 of that box's supply (when it has one), its `foam_cost`, its `paper_cost`; any box → fish bags = the fish in the box, 1 heat pack when the action is `heat_pack`; a standard box → its `ice_packs` when the action is `cooling`. A custom box: foam and paper 0.00, no box supply. A role nobody plays adds no line.
- **Fish in the box** = the sum of the quantities of the shipment's line items (`FST_Supplies::fish_count( $order, $item_ids )`; `null` = all of the order's items; a fan-out adds up its source rows). Filter `fst_box_fish_count` ( `$count`, `$order`, `$item_ids` ).
- **Weather action** = `FST_Supplies::order_pack_action( $order )`: the order meta `_fh_weather_action` written by the FisHotel Misc plugin's Weather section (`heat_pack`, `none`, `cooling`, `ups_store_cold`, `ups_store_hot`, `hold_cold`, `hold_hot`, `unavailable`), read through `get_meta()` — no dependency on that plugin. A source order without a note takes the note of its wrapper (`_fishotel_fulfilled_by_order`); a note whose `_fh_weather_checked_for` differs from the order's `_fishotel_shipping_date` is not used. Filter `fst_order_pack_action` ( `$action`, `$order` ) supplies or overrides it. Only `heat_pack` and `cooling` add anything.
- **Stock** follows the usage table: `set_box_materials()` replaces the box's rows (old lines given back, new ones taken); `FST_Shipment::delete()` clears a box's materials when its LAST row is removed (a shared box keeps them while another order's row remains).

Helpers the theme may use (probe `class_exists( 'FST_Supplies' )` / `method_exists( 'FST_Supplies', 'get_default_materials' )`): `get_supplies()`, `get_box_materials()`, `get_order_materials( $order_id )` (a local pickup's), `get_default_materials( $fish_count, $action )` → `{ boxes: [ { name, dims, materials } ], custom: materials }`, `fish_count()`, `order_pack_action()`, `get_low_supplies()`. `FST_Shipment::get_order_boxes()` entries carry `materials`, `materials_total` and `total_cost` (label + materials; `null` while the label cost is not recorded).

The plugin's own meta box shows the materials under the label cost, edits them in the same form (a quantity per supply — foam and paper supplies are left out there, they are the two flat amounts — offering the usual amounts while nothing is recorded) and posts them as a JSON string.

### How It Went Out: Local Pickup / Another Order's Box
For an order with NO label of its own — `FST_Order::set_ship_mode( $order_id, array $args )`, behind the AJAX action `fst_set_ship_mode` (nonce `fst_nonce` in `nonce`, `manage_woocommerce`; POST `order_id`, `mode`, `with_order_id`, optional `date` Y-m-d, optional `materials`) and `POST /fst/v1/order/{id}/ship-mode`:

| `mode` | Meaning |
|--------|---------|
| `local` | Local pickup. A real label cost of zero. May carry `materials` (same shape as a box's), stored in `wp_fst_supply_usage` keyed by the order id (`tracking_number` = '') so they count down like a box's |
| `with_order` | Went in another order's box: `with_order_id`. That order's box or boxes then count this order's shipping paid against their cost, exactly like a shared fan-out box (split evenly between that order's boxes, spare cents to the earliest) |
| `label` | Clear it — back to "no shipment yet" (`none` and an empty mode mean the same) |

Stored as order meta through the order object, so it is HPOS-safe: `_fst_ship_mode` (`local` / `with_order`; absent = label), `_fst_ship_with_order`, `_fst_ship_mode_date`, `_fst_ship_mode_by`. Without a `date` a new mark is dated now; a mark that stays what it was (same mode, same other order) keeps its day and who made it — a local pickup is reported under that day, and neither screen sends one when a pickup's materials are saved again. It is NEVER a row in `wp_fst_shipments`: no customer e-mail, no status change, no polling — only a private order note. Read it with `FST_Ship_Mode::get( $order )` (`mode`, `with_order_id`, `date`) or `FST_Ship_Mode::describe( $order )` (adds `with_order_number`, `materials`, `materials_total`).

Rules (`FST_Ship_Mode::check()`, pure): the order must have no shipments (`fst_order_has_shipments`, HTTP 409); the other order must exist (`fst_order_not_found`), must not be the order itself, must not itself be `with_order` (no chains) or `local` (no box), and an order that carries others cannot be carried, nor be a local pickup — it would have no box for them to be in (`fst_invalid_ship_mode`). Adding tracking to a marked order removes the mark (and a pickup's materials) with a note — through `add_tracking()` and through the order form's non-AJAX `save_tracking_data()` alike. AJAX success data / REST 200 body: `message`, `order_id` and the `describe()` keys; AJAX errors are a string message.

### A Shipping Cost That Waits for Its Tracking Number
For a box a supplier packs and ships (medication from EverythingAquatic): the shipping price is known when the order is placed with the supplier, the tracking number comes later — sometimes two, when part of the order follows on backorder. Since 1.10.2 the cost is kept on the ORDER until a box takes it. Only an amount and where it was bought (no size, weight or materials: the supplier packs the box). No database change, no carrier call, nothing to customers, no status change.

`FST_Order::set_waiting_cost( $order_id, array $args )`, behind the AJAX action `fst_set_waiting_cost` (nonce `fst_nonce` in `nonce`, `manage_woocommerce`; POST `order_id`, `label_cost`, `label_source`) and `POST /fst/v1/order/{id}/waiting-cost`:
- `label_cost` — required key; every spelling a box's `label_cost` accepts (`FST_Label_Cost::parse_money()`; 0 is a real cost); `''` or `null` REMOVES the waiting cost; not sent / bad → `fst_invalid_label_cost` (400). `label_source` — optional, as a box's (saved spelling, 40 characters).
- Stored as order meta through the order object (HPOS-safe, like `FST_Ship_Mode`): `_fst_waiting_cost` ("12.50"), `_fst_waiting_cost_source` ('' = none), `_fst_waiting_cost_date` (`current_time( 'mysql' )`), `_fst_waiting_cost_by` (user id). One per order at a time. An unchanged save keeps its date and who.
- Refused: no such order `fst_order_not_found` (404); a local pickup / an order that went in another order's box `fst_order_has_ship_mode` (409, a plain sentence); another request holds the order's lock `fst_order_busy` (409, nothing written — see "One cost, one box"). And `set_ship_mode()` to `local` / `with_order` is refused while a cost waits: `fst_cost_waiting` (409, "A shipping cost is waiting for a tracking number on this order. Remove it first."). An order that already has boxes MAY get one (the backordered rest).
- A private order note on a new, changed and removed cost. Then `do_action( 'fst_waiting_cost_saved', $order_id, $now, $before )` — `describe()` arrays or null — after every successful save (an unchanged one too) and every removal of a cost that waited; not when nothing waited and nothing was set, never on a refusal, and not when a box takes the cost.
- Success data / REST 200: `message`, `order_id`, `waiting_cost`. AJAX errors are a string message.
- Read with `FST_Waiting_Cost::get( $order )` / `describe( $order )` (order or id) → `null` or `label_cost` ("12.50"), `label_source` (string or null), `date` ("2026-12-16 10:15:00" or null), `by` (int). A stored value that does not read as an amount counts as nothing.

**A box takes it only when asked** (`use_waiting_cost`: true / 1 / "1" / "true" / "yes" / "on" — `FST_Waiting_Cost::is_truthy()`):
- `add_tracking()` (`fst_add_tracking`, `POST /fst/v1/shipment`): the waiting cost of the order the call NAMES (a combined order's, not its sources') goes on the new box — its amount, and its source unless the call sends `label_source` — stored once per tracking number as always (one row holds it on a fan-out), then removed from the order with one note ("…moved to tracking number X."). The message then ends with "The waiting shipping cost $12.50 is now on this box."; when `use_waiting_cost` was sent and nothing was taken, with "No shipping cost was waiting any more: this box has no cost yet." (a stale page), "This box already has a cost, so the waiting shipping cost still waits." or "The waiting shipping cost could not be put on this box: it still waits.". With a `label_cost` of its own (not empty): `fst_two_costs` (400, "Type a cost or use the waiting one, not both.") before anything is written. Nothing waiting (a stale page), or the tracking number's box already has a label cost: the add goes through as without it and nothing moves. A refused add leaves the cost waiting. The result always carries `waiting_cost_used` (bool) and `waiting_cost` (what waits on the named order now). Without the argument nothing changes.
- `set_label_cost( $shipment_id, array( 'use_waiting_cost' => 1 ) )` (`fst_set_label_cost`, `POST /shipment/{id}/cost`; other fields and `materials` may come along): the cost waiting on the shipment's order — or, when none waits there, on the combined order it went out with (`_fishotel_fulfilled_by_order`) — goes on that box. Optional `waiting_from_order_id`: the order whose cost the screen showed — that order's cost is the one moved, and it must be the shipment's own order or its combined order (else `fst_invalid_waiting_order`, 400, nothing written; so is a value that is not a plain id — an array, an object, true / false); a named order with nothing waiting is `fst_no_waiting_cost` (no other order's cost is taken instead). Refused: a letter `fst_letter_not_box`; sent with `label_cost` (even empty) `fst_two_costs` (400); the box already has a label cost `fst_box_has_cost` (409); nothing waits `fst_no_waiting_cost` (400). The result gains `waiting_cost_used` and `waiting_cost` (what waits now on the order the cost came from, else on the shipment's order or its combined order; null).
- The order form's own save (`save_tracking_data()`) honours the add form's tick box `fst_use_waiting_cost`; a cost typed as well wins there (that path cannot ask) and the cost keeps waiting.
- **One cost, one box: one lock per order.** Every operation that reads and then writes a waiting cost runs inside one short lock named for the order that holds (or would hold) the cost — `FST_Waiting_Cost::lock()` / `unlock()` / `locked( $order_id, $work )`: MySQL's `SELECT GET_LOCK( %s, 5 )` / `SELECT RELEASE_LOCK( %s )` through `$wpdb`, prepared, the two statements in one place (`lock_statement()`; the order stores' meta methods cannot make two requests wait for each other), name `fst_waiting_cost_` + table prefix + order id within MySQL's 64 characters (`lock_name()`), let go in a `finally` block and by the database itself when the connection ends. Held by: `set_waiting_cost()` (set, change, remove); `add_tracking()` and the order form's `save_tracking_data()` when they take the cost (the named order, locked before any row is written, let go once the cost is on the box — before the materials and the carrier poll); `set_label_cost()` with `use_waiting_cost` (only the order the cost waits on: its own or its combined order); `remove_tracking()` of a box that took a cost (the order that remembers it, found before the row goes; the row is removed and the cost brought back under that lock). A request never holds two orders' locks. Inside the lock the order is read fresh (`FST_Waiting_Cost::fresh()`: WooCommerce's caches cleared, meta read again) and written through the order object (`update_meta_data()` / `save()`, so WooCommerce's own save path and its posts / HPOS copy run — `FST_Waiting_Cost::write()` returns what it wrote): a set is a change when a cost waits (one row, the "changed from … to …" note), else a first save; a save that reaches the order after a box took the cost is a new waiting cost. The cost is still CLAIMED before it is written to a box — `FST_Waiting_Cost::claim()` deletes the `_fst_waiting_cost` meta row by its id in the active order store (HPOS: the order data store's `delete_meta()`, which also keeps the posts copy in step in compatibility mode and clears the order caches; posts store: `delete_metadata_by_mid()`), and only the request whose DELETE removed the row has it; the other three keys then go through the order object and `save()`. That keeps a cost off two boxes on a database without named locks too: there (`GET_LOCK` errors or answers NULL) the operation goes on without the lock and one warning goes to the WooCommerce log (source `shiptracker`, once per request). A request that comes second adds its tracking without the cost (`waiting_cost_used` false) or, on a box, gets `fst_no_waiting_cost` and writes nothing. When another request holds the lock for 5 seconds: `fst_order_busy` (HTTP 409, "This order is being changed in another window. Try again in a moment.") and nothing is written — the order form's save, which cannot answer, adds nothing and logs one line. When the box cannot be written the cost is put back exactly as it was (`put_back()`; a box: `fst_cost_save_failed`).
- **Removing the box that took it** (a mistyped tracking number): the box is remembered on the order the cost waited on (order meta `_fst_waiting_cost_boxes`: `tracking_number`, `label_cost`, `label_source`). The remove action (`fst_remove_tracking` → `FST_Order::remove_tracking( $shipment_id )`) removing the LAST row of that box brings the box's label cost AS IT IS NOW (edited by hand: the edited amount and source) back to wait on that order — dated now, by whoever removed it — with a private note ("ShipTracker: the box 1Z… was removed. Its shipping cost $12.50 (EverythingAquatic) waits for a tracking number again.") and `fst_waiting_cost_saved` ( order id, now, null ). The order that held it is found whichever row of a shared box goes last (the holder's own row may have gone first, its cost moved to another order's row): the orders of the box's rows just before the removal, each one's combined order, then any order whose `_fst_waiting_cost_boxes` names the tracking number (`FST_Waiting_Cost::orders_remembering_box()`: `wc_get_orders()` with `meta_compare` LIKE, each checked again); while other rows remain the marker stays where it is. When another cost already waits there it is not brought back; the note says "… went with it: another shipping cost is already waiting on this order." A cost cleared by hand comes back as nothing. A box with a typed cost, or a row of a shared box while another row remains, is removed as before. `FST_Shipment::delete()` itself never touches order meta. AJAX success data (since 1.10.2 an array, was the string "Tracking removed."; `fst_order_busy` is an error, nothing removed): `message` ("Tracking removed." plus the sentence), `shipment_id`, `tracking_number`, `waiting_cost_back` (bool), `waiting_cost_order_id` (0 = none), `waiting_cost` (`describe()` of that order, or null).

**`fst_tracking_added`** — `do_action( 'fst_tracking_added', $rows, $result, $args )` once after every successful add, after everything was written (rows, cost, materials, the waiting cost, polls): `add_tracking()` (AJAX and REST; `$result` is its result, `$args` what it was called with) and the order form's non-AJAX save (`$result`: `message`, `shipment_ids`, `waiting_cost_used`, `waiting_cost`; `$args`: `order_id`, `tracking_number`, `carrier`, `use_waiting_cost`, `source` = `order_form`). `$rows`: one `array( 'order_id' => int, 'shipment_id' => int, 'tracking_number' => string, 'line_item_ids' => int[]|null )` per row the call created (null = the row covers every line of its order). Never for a refused call or a call that created nothing; letters never fire it.

`GET /order/{id}/shipments` carries `waiting_cost`. Analytics → Box Costs → **Costs Waiting for a Tracking Number**: `waiting_costs` in the report (`FST_Waiting_Cost::build_report( get_waiting_orders() )`: `orders`, `total`, `list` — the 20 oldest: `order_id`, `number`, `url`, `label_cost`, `label_source`, `date` — and `more`), not bound to the date range; read with `wc_get_orders()` (`meta_key` + `meta_compare` EXISTS) and each order read again. A waiting cost is in no other figure until it is on a box.

The plugin's own Shipment Tracking box (when the theme's box is off): "Shipping cost known before the tracking number" — amount, source, Save / Remove (not on a local pickup or an order in another order's box) — and "Use the waiting cost $12.50" on the add form (sends `use_waiting_cost`, leaves the typed label cost out). Save with the amount empty says "Type the amount, or use Remove." and sends nothing. A removal whose answer brings a cost back says so and reloads the page.

### Fulfillment Order Fan-Out
When tracking is added to a Fulfillment order (a combined-box meta order with status `wc-fulfillment` owned by the Phase 2.5 fulfillment workflow), ShipTracker fans the tracking number out to every source order listed in the `_fishotel_fulfillment_sources` meta. This creates one `wp_fst_shipments` row per source order, all sharing the same tracking number — which is how customers on the source orders actually receive shipment emails (the fulfillment order itself is `customer = Guest`).

The optional POST field `line_item_ids[]` (sent alongside the tracking number) marks the shipment as a **partial fulfillment**: only those `WC_Order_Item` IDs are considered "in this box". Each created shipment row stores only the line item IDs that belong to its own source order (the input list is intersected with that order's items). A shipment with `line_item_ids = NULL` (the default and the pre-1.9 shape for existing rows) is treated as covering ALL items of its `order_id`.

Source-order status transitions are derived from coverage:
- **Add tracking** → source order flips to `wc-shipped` only when *every* line item is covered by a shipment. Partial fulfillments stay in `wc-processing` and get an order note.
- **All shipments delivered** → source order auto-completes only when *every* line item is covered by a shipment with `status = 'delivered'`. Partial deliveries get a note instead.

The same tracking number is allowed across DIFFERENT source orders (combined-box scenario). It is still rejected if it already exists on the same `order_id`.

Kill switches (both default to ON):
- Define `FST_FULFILLMENT_FANOUT_OFF` constant in wp-config.php to bypass fan-out — tracking lands on the fulfillment order_id directly.
- Set the `fst_fulfillment_fanout_enabled` option to `'0'` for the same effect via the database.

### USPS Letters (stickers by mail)
1. On the order, the **USPS Letter Tracking** box appears. It's at the top for orders with `_fishotel_sticker_mail_letter`. Click **Print letter label**. This validates the address, assigns a serial, builds the IMb, creates a `usps_letter` shipment (Label Created) and opens the printable label.
2. Print at 100% / actual size (nothing else to tick: the page is 4 × 6 portrait, the way the RX106HD feeds its 4-inch roll, with the 6 × 4 landscape layout turned on it). Stick the label across a 5 × 7 envelope, 1/4 in in from its top and right edges, and put a Forever stamp in the dashed box (the envelope's top-right corner). The barcode is tracking only; the stamp pays postage.
3. Click **Mark mailed** to set In Transit and send the customer's first e-mail, "We've mailed your Blue Tang Sticker" (it names and shows the products in the envelope). The first IV-MTR scan also marks the letter mailed automatically (and sends that e-mail if Mark mailed was never clicked).
4. Reprinting reuses the same IMb. **Void & regenerate** (only before it is mailed) issues a new serial and logs it. **Remove letter** (only before it is mailed; a label made by mistake) voids the barcode and takes the letter off the order (`FST_Letters::remove_unmailed()`); an order whose other shipments were delivered meanwhile then completes.
5. IV-MTR scans move the letter to In Transit (origin and the regional plant), At Local Post Office (status `out_for_delivery`, the final sort), then **Likely Delivered** (at once on opcode 517). A PARS scan (forwarded / returned) sets Exception. Each scan is read by its opcode first; only an opcode not on the list falls back to its mail phase. Letters have no delivery scan, so they are never marked "Delivered".
6. Admin notices show letters with no scans after 5 days, and letters 14 days out with no delivery-type scan (with a one-click **Resend**) — only while IV-MTR is verified and has been asked about the letter. A letter USPS forwards or returns (Exception) is flagged at once (flag `exception`, raised in `handle_status_change()`), with Resend. Resend and Void & regenerate leave a Shipped or Completed order as it is.

**The customer's e-mails: two per letter, no more** (the owner's answer of 1 Dec 2026):
- (a) "We've mailed your …" when the letter becomes In transit (`FST_Letters::send_mailed_email()`); (b) "Your local post office has your …" the first time the letter has a final local scan (`send_local_email()`, called from `handle_status_change()` on any change to At local post office / Likely delivered; needs `final_scan_at`; skipped when that scan is first seen more than 72 hours late). Each goes once per letter: one conditional UPDATE claims `wp_fst_letters.mailed_emailed_at` / `local_emailed_at` before sending. A letter that never gets a final local scan sends only (a). A Resend is a new letter with its own two. The "should be in your mailbox" e-mail a day later is off by default.
- Both open with the products by name and show an "In the envelope" list: `letter_items( $shipment, $order )` reads the letter row's `line_item_ids` (its sticker lines — never the rest of the order) → `name`, `qty`, `image` (the product thumbnail, '' when there is none or the product is gone); `item_names_phrase()` ("Blue Tang Sticker" / "3 stickers (3 × Blue Tang Sticker)" / "2 stickers (A, B)" / "… and 2 more"; "items" when the letter's word is not sticker), `item_short_phrase()` for subjects, `render_items_html()` / `render_items_text()`. `render_email()` returns `subject`, `html_body` (fluid wrapper: `FST_Email::wrap( $body, $status, true )`) and `text_body`; the plain-text part is set on PHPMailer by `FST_Letters::set_alt_body()` only while a letter e-mail is being sent. Wording rules: (a) is the "shipped" e-mail and stays true with scans on or off and on an order that also has a package ("at most one more update about this envelope"); (b) says it is the last update and never that the order is "complete"; neither promises a resend or a refund.
- Nothing else goes out for the letter. `FST_Letters::quietly( $order, $change )` wraps the two status changes the letter flow makes (Shipped at print in `apply_print_status()`, Completed in `FST_Tracker::maybe_complete_for_letter()`): when EVERY shipment of the order is a letter (`order_has_only_letters()`), WooCommerce's "Completed order" e-mail is held back for that change (`hold_back_email()` on `woocommerce_email_enabled_customer_completed_order`, reading a flag that is up only inside `quietly()`; filter `fst_letter_quiet_emails` adds ids). An order that also has a package is not touched: the package's Status Action e-mails and WooCommerce's "Completed order" e-mail go exactly as for a package order, whichever shipment finishes last — unless the owner ticked the Letters setting `quiet_completed_with_package` ("An order with a package and a sticker letter: do not send WooCommerce's Completed order e-mail", off by default): then `holds_back_for()` is true for an order with a letter and the automatic completion is held back whichever shipment finishes last (the package path calls `FST_Tracker::change_order_status()`, which goes through `quietly()` only in that case). A status changed by hand never goes through `quietly()`.

Only machinable letters get scans (a 5 × 7 envelope is one: letter size, aspect ratio 1.4 within 1.3–2.5; flat, bendable, no stiffener, address along the long side); the Letters tab says so.

**The label** (`FST_Letters_Admin::label_layout()` / `label_document()`, pure; `FST_Letter_Address::label_lines()`): top-left the return address (the Letters setting, else the shop name and WooCommerce's store address — `return_lines()`), 10 pt black; top-right a dashed stamp box kept blank; the order number small between them; in the middle the delivery address in 13 pt bold capitals, USPS style (no punctuation, `CITY ST ZIP+4`; a unit that does not fit on the street line goes on the line above; 12–10 pt for a very long line), with the barcode directly above the name line. The block sits inside the envelope's OCR read area (5/8 in to 2-3/4 in above the bottom, 1/2 in from the sides) with 1/4 in to spare for hand placement, clear of the bottom 5/8 in barcode clear zone (`FST_Letters_Admin::ENVELOPE_5X7` holds where the label goes). Bars at 203 dpi: 4 dots wide, 9-dot pitch (22.6/in), full 30 dots (0.148 in), tracker 10 dots, quiet zones 26 / 9 dots (`FST_IMb::dims()`).

**The order status** (the owner's rule, 30 Nov 2026):
- A letter row lists its order's sticker lines as `line_item_ids` (`FST_Letters::sticker_line_item_ids()`: item meta `_fh_sticker` = `free` / `extra` from the Sticker giveaway, or a line of a design in `fishotel_sticker_giveaway_settings['sticker_product_ids']`; filter `fst_letter_line_item_ids`). It covers those lines like a box (`is_order_fully_shipped()` and REST `line_items[].covered`); with no sticker line the list is `[]`, never NULL.
- The FIRST print of the label (`FST_Letters::record_print()`: one conditional UPDATE on `label_printed_at IS NULL`) applies the add-tracking rule (`apply_print_status()`): Processing and every line covered (boxes + letters) → **Shipped**, never Completed, with a note; otherwise a note: "the sticker letter label was printed. The order will be marked Shipped when the rest of the order has a tracking number." (medication the supplier ships: the owner adds its tracking number the usual way, and add-tracking then marks the order Shipped — the same result whichever comes first). Any other status is left alone. A reprint changes nothing.
- A letter counts as **delivered** N hours (the Letters setting, 24 by default — `FST_Letters::complete_after_hours()`) after its final local scan (`wp_fst_letters.final_scan_at`, from `FST_Carrier_USPS_Letter::final_scan_time()`: the latest scan once the letter reached its local post office; a later scan restarts the 24 hours; a forward / return scan clears it) while its status is At local post office / Likely delivered (`FST_Letters::counts_as_delivered()` / `delivered_at()`). With NO final local scan (scans off, or sorted by hand) a mailed, active letter counts as delivered `no_scan_delivered_days()` days after `mailed_at` (the Letters setting, 10 by default); a resent letter or an Exception never counts. Cron (`FST_Letters::count_due_delivered()` on `fst_poll_shipments`) then stamps `delivered_counted_at` once and runs `FST_Tracker::maybe_complete_for_letter()`: Auto-Complete Orders on, order Processing or Shipped, and EVERY line in a delivered shipment (boxes `delivered`, letters past their 24 hours) → **Completed**; else a note. `is_order_fully_delivered()` counts a letter only for the lines it lists, and a line listed by the letter in use is delivered only when that letter counts (`FST_Letters::shipment_delivery_state()`: `delivered` / `pending` / `none`) — also when a delivered box lists the line too (a supplier's package added with every line ticked, or through the order form's own save). So a medication + sticker order completes when the package is delivered AND the letter counts as delivered, whichever comes last. Two rules from the reviews of 1 Dec: a letter in use that was counted once (`delivered_counted_at`) stays delivered unless it became an Exception (a setting raised or a scan seen later must not leave the order at Shipped for good); and on an order flagged `_fishotel_sticker_mail_letter` with no letter yet, the sticker lines wait for the letter to be made (`FST_Letters::lines_waiting_for_a_letter()`) even when a delivered box lists them — except on orders placed before letters arrived on the site (option `fst_letters_since`, a Unix time set once by the upgrade), which keep the 1.9.18 rule. The letter box says "Final local scan 11-30-26 2:14 PM (post office time) — completes 12-01-26 2:14 PM", "No scan at the customer's post office yet — completes 12-10-26 2:14 PM (10 days after it was mailed)", or, while the rest of the order is outstanding (`rest_of_order()`), "… counts as delivered …. The order completes when the package is delivered too." / "… once the rest of the order has a tracking number and is delivered."; before Mark mailed, `unmailed_line()` says what happens next.
- A letter voided or removed after the order went Shipped leaves the status alone, with a note. The first print of a regenerated / resent letter whose earlier letter was printed is a reprint for the order (no status, no note).
- Printing from the order box opens the label in the tab named `fst-letter-label` (`FST_Letters_Admin::LABEL_WINDOW`); the label page records the print, then refreshes the order page (`window.opener`), so the order screen never shows a status from before the print.
- Packages are unchanged. The FisHotel Misc Today line still drops the order once the letter is mailed (`mailed_at`, read through `FST_Letters::get_by_order()`).

**A letter is not a box.** `FST_Order::get_effective_shipments()` and `FST_Shipment::get_order_boxes()` leave `usps_letter` rows out (use `FST_Order::get_order_letters()` / `FST_Shipment::only_letters()` for them); `GET /order/{id}/shipments` lists them under `letters[]` (and `source_orders[].letters[]`), never `shipments[]`; `set_label_cost()` refuses them (`fst_letter_not_box`); add-tracking refuses `usps_letter` (`fst_invalid_carrier`) and a letter's barcode pasted in with any carrier (`fst_letter_barcode`, `FST_Order::refuse_letter_barcode()`); a non-US address gets no letter (`fst_letter_not_us`); only `usps` is ever promoted to EasyPost; `FST_Shipment::delete()` on a letter row voids its letter. The plugin's own Shipment Tracking box shows boxes only; the orders-list Tracking column still shows a letter's badge.

**Upgrade on live:** DB 1.4.0 → 1.5.0 runs in `FST_Activator::maybe_update()` on the first page load of the new code — no activation is needed, and since 1.10.1 an activation or an update does no harm either (up to 1.10.0 every activation queued the paid EasyPost registration; see "Auto-Update Mechanism"). It adds `wp_fst_letters` (dbDelta, with `final_scan_at`, `delivered_counted_at`, `mailed_emailed_at` and `local_emailed_at`) and seeds `fst_letter_serial` with `INSERT IGNORE` (`FST_Letters::seed_serial_counter()`), calls no carrier, and is safe to run twice. It also sets two autoloaded options: `fst_letters_schema` (`FST_Activator::LETTERS_SCHEMA`; when it differs on a site whose DB is already 1.5.0 — an earlier 1.10.0 build ran there — the table definitions run once more so the two e-mail columns exist) and `fst_letters_since`.

**Privacy:** Tools → Erase Personal Data blanks `wp_fst_letters.recipient` for the e-mail's orders (`FST_Letters::privacy_erase()`); logs name order ids, not e-mail addresses; the IV-MTR password and refresh token are stored encrypted (`enc1:`), and not at all when PHP has no OpenSSL.

Logs: WooCommerce > Status > Logs, source `shiptracker-letters`.

### Monitoring Shipments
- **Dashboard Widget** (wp-admin home) - Shows active shipment counts, exceptions, late alerts, and recently delivered orders at a glance, and — when a counted supply is at or under its reorder level — a "Time to reorder" notice with how many are on hand
- **ShipTracker > Shipments** - Full list with clickable status cards to filter by In Transit, Out for Delivery, Exception, etc. Default sort is by Ship Date (newest first)
- **ShipTracker > Analytics** - KPIs and charts filtered by date range

### WooCommerce Orders Page
Two custom columns are added to the Orders list:
- **Tracking** - Shows colored status badge (In Transit, Delivered, etc.)
- **Ship Date** - Shows the date the order was shipped

Your coworkers can use the Ship Date column to identify which orders need documents printed for the day.

### Automated Behavior
The plugin runs on a cron schedule (default: every hour) to:
1. Check all active (non-terminal) shipments for tracking updates
2. Update statuses and store tracking events
3. Fire email notifications based on Status Actions configuration
4. Auto-complete orders when shipments are delivered (if enabled)

Out for Delivery shipments are polled more frequently. Shipments older than 30 days are polled less frequently (once per day).

---

## Analytics Dashboard

### Date Range
Select from presets (7 Days, 30 Days, 90 Days, 6 Months, 1 Year, All Time) or use custom date pickers. All data filters by **ship date** (when the order actually shipped), not the date the record was created in the plugin. The end date is included in full (`FST_Shipment::range_end()` turns a bare `Y-m-d` into the end of that day), so a range ending today contains what shipped today.

### What's Excluded
Shipments with "Unknown" or "Label Created" status are excluded from all analytics. These are typically old/stale records that were never actually tracked and would skew the numbers.

### KPIs
- **Total Shipments** - Count of shipments in the date range (excluding unknown/label_created)
- **Delivered** - Successfully delivered count
- **Success Rate** - Delivered / Total as a percentage
- **Avg. Delivery Time** - Average days from ship date to delivery date
- **Late Shipments** - Currently past estimated delivery and not yet delivered

### Charts
- **Shipment Volume** - Bar chart showing shipped (blue) and delivered (green) per day/bucket with Y-axis scale and individual value labels
- **Status Breakdown** - Horizontal bars showing percentage of each status
- **Carrier Volume** - Shipments per carrier with percentages
- **Avg. Delivery Time by Carrier** - Comparison of carrier speed

### Box Costs (label + materials)
For the boxes shipped in the selected range (ship date, the last day included, same Unknown / Label Created exclusion), built by `FST_Label_Cost::get_report()` → `build_report()`. Since 1.9.18 every "cost" is the label plus the box's materials:
- **Cards** - boxes shipped, with / without a recorded cost, total cost, shipping customers paid, the difference (paid − cost), average cost per box. The four amounts are `null` in `summary` (shown as a dash, never $0.00) when no box in the range has a recorded cost.
- **What the Cost Is Made Of** - `split`: label, boxes, foam, paper, bags, packs (heat + ice), other, total — for all boxes, and per box size (`split_by_size[dims]`) and per label source (`split_by_source[source]`). The parts always add up to the total. `materials` holds the materials total, `without_label_cost` (materials on boxes that are left out) and `boxes_with_materials`.
- **By Box Size** - boxes, average cost, average shipping paid, average difference.
- **By Label Source** - boxes, total and average cost. Sources are grouped without regard to letter case, under the first spelling seen (saved sources already take their saved spelling on input; this covers free text).
- **Average Cost per Box Size, by Label Source** - side by side, the cheaper source for each size highlighted (named sources only; a tie highlights nobody).
- **The 20 Boxes That Lost the Most** - linked order numbers, tracking, size, source, label cost, materials, shipping paid, difference.
- **Free shipping given** (`free_shipping`) - orders that shipped with a label of their own and paid 0.00 shipping: how many, and what they cost (their share of the label + materials of their boxes; a shared box is shared out evenly between its own orders). **Local pickups** (`local_pickups`) - how many in the range (by the day they were marked), and their materials. **Went in another order's box** (`in_other_box`) - how many.
- **Supplies** (`supplies`, `FST_Supplies::build_supplies_report()`) - per supply in the range: bought (how many, money), used (on the boxes shipped and the local pickups made in the range — with or without a label cost), cost of what was used, on hand now, reorder level / low. For foam and paper (`ballparks`): what was bought beside what the per-box flat amounts added up to, so the ballpark can be corrected.

Rules: boxes without a recorded LABEL cost are counted as shipped but left out of every total, average and difference, their materials included (the page says so, and says how much shipping was paid for them) — `NULL` is never treated as 0. Their materials are still counted in the Supplies figures. A box with a label cost and no materials recorded costs its label. "Shipping paid" is the order's shipping total excluding tax, less any shipping refunded. A box shared by several orders counts the shipping of all of them; an order that went out in several boxes has its shipping split evenly between its boxes (spare cents to the earliest), so it is counted once. Money is summed in whole cents and shown through `wc_price()`.

---

## Customer Experience

### My Account Page
Customers see tracking information on their My Account > Orders page:
- Shipment status with colored badge
- Ship date, estimated delivery, and delivered date
- Visual progress bar showing shipment journey
- Tracking events timeline

### Email Notifications
Customers receive branded HTML emails when their shipment status changes (based on Status Actions configuration). Emails include tracking details, progress bar, and a button to track on the carrier's website.

---

## Technical Architecture

### Database Tables
The plugin creates six custom tables:

**`wp_fst_shipments`** - Main shipment records
- id, order_id, tracking_number, carrier, status, status_detail
- ship_date, est_delivery, delivered_date
- last_checked, last_event_at, tracking_data, check_count
- easypost_tracker_id, tracker_provider (EasyPost integration; DB version 1.1.0)
- line_item_ids (DB version 1.2.0; JSON array of WC_Order_Item IDs in this shipment, NULL = covers all items of order_id)
- label_cost DECIMAL(10,2), box_weight DECIMAL(6,2) (lb), box_dims VARCHAR(40) ("LxWxH" inches), label_source VARCHAR(40) (DB version 1.3.0; all NULL = not recorded, never 0 by default). These describe the BOX (tracking number), are filled on one row per tracking number only, and are read / written through `FST_Shipment::get_box_cost()` / `set_box_cost()` — never sum `label_cost` over raw rows
- created_at, updated_at
- Indexes on: order_id, tracking_number, status, carrier, last_checked, easypost_tracker_id, tracker_provider
- Note: `tracking_number` is no longer globally unique — duplicates are allowed across DIFFERENT `order_id` values (combined-box fan-out). The same tracking_number+order_id pair is still rejected.

**`wp_fst_letters`** (DB version 1.5.0) - Letter-only details, one row per IMb issued
- shipment_id, order_id, imb, tracking_code (20), routing_code (0/5/9/11), serial, contents
- recipient (JSON), address_status (validated/partial/unvalidated), address_message
- label_printed_at (first print), print_count, mailed_at, first_scan_at, last_scan_at, scan_count, final_scan_at (final local scan; the 24 hours to "delivered" start here), delivered_counted_at, mailed_emailed_at / local_emailed_at (when the customer's two e-mails went; each is claimed once)
- flag (''/no_scan/stale), flagged_at, flag_dismissed, state (active/voided/resent), replaces, replaced_by

Letter shipments are normal `wp_fst_shipments` rows with `carrier = 'usps_letter'` and the IMb as `tracking_number`. They are excluded from `get_due_for_poll()`, late shipments and package analytics; `FST_Letters::run_cron()` polls them on the same `fst_poll_shipments` action (priority 30).

**`wp_fst_tracking_events`** - Individual tracking events per shipment
- id, shipment_id, status, description, location, event_time, raw_data, created_at
- Indexes on: shipment_id, status, event_time

**`wp_fst_supply_purchases`** (DB version 1.4.0) - The purchase log
- id, supply_id, purchase_date DATE, qty DECIMAL(12,2), total_paid DECIMAL(10,2), note VARCHAR(190), created_at
- Indexes on: supply_id, purchase_date

**`wp_fst_supply_usage`** (DB version 1.4.0) - The materials of a box, or of a local pickup
- id, tracking_number (the box; '' for a local pickup), order_id (0 for a box; the order of a local pickup), kind (`supply` / `foam` / `paper`), supply_id (0 for the two flat amounts), supply_name, role, unit, qty DECIMAL(12,2), unit_cost DECIMAL(12,4), line_cost DECIMAL(10,2), recorded_at
- Everything but the keys is a snapshot. Read / write through `FST_Supplies::get_box_materials()` / `set_box_materials()` (and `…_order_materials()`); "used" is `SUM(qty) … WHERE supply_id > 0 GROUP BY supply_id`
- Indexes on: tracking_number, order_id, supply_id

**`wp_fst_supply_counts`** (DB version 1.4.0) - Recounts
- id, supply_id, counted DECIMAL(12,2) (the real number), delta DECIMAL(12,2) (the correction it made), counted_at, user_id
- Index on: supply_id

Upgrades only add (`dbDelta`): from 1.2.0 the four cost columns and the three supplies tables, from 1.3.0 the three tables. No existing row changes. The supplies list itself is an option (`fst_supplies`), like the standard boxes.

### File Structure
```
fishotel-shiptracker/
├── fishotel-shiptracker.php       # Main plugin entry, singleton, admin menu, dashboard widget
├── admin/
│   ├── css/admin.css              # Admin styles
│   ├── js/admin.js                # Admin JS (AJAX handlers, carrier detect, tabs)
│   └── views/
│       ├── analytics-dashboard.php  # Analytics page with date range and charts
│       ├── migration.php            # Migration scan/import UI
│       └── shipments-list.php       # Shipments table with status cards
├── includes/
│   ├── class-fst-activator.php      # Database table creation, defaults; activation costs nothing and calls nobody
│   ├── class-fst-backfill-request.php # The one-time EasyPost registration: who may ask for it, the request, the old flag retired
│   ├── class-fst-deactivator.php    # Cleanup on deactivation
│   ├── class-fst-email.php          # Email template rendering and sending
│   ├── class-fst-migrator.php       # AST/TrackShip data import
│   ├── class-fst-myaccount.php      # Customer My Account integration
│   ├── class-fst-order.php          # Order meta box, columns (Tracking + Ship Date)
│   ├── class-fst-rest-api.php       # REST API endpoints
│   ├── class-fst-settings.php       # Settings page with all tabs
│   ├── class-fst-shipment.php       # Shipment data model (CRUD, queries, analytics, box cost helpers)
│   ├── class-fst-label-cost.php     # Label costs: field normalisation, one-box-one-cost, CSV import, report maths (no DB)
│   ├── class-fst-supplies.php       # Supplies list, purchases, stock / recounts, materials of a box (defaults, snapshots), suggestions, supplies report
│   ├── class-fst-ship-mode.php      # Local pickup / went in another order's box: rules + order meta
│   ├── class-fst-waiting-cost.php   # A shipping cost that waits on the order for its tracking number: reading, order meta, the order's lock, the Analytics block
│   ├── class-fst-tracker.php        # Polling engine (cron-driven) + EasyPost poll/promote/backfill
│   ├── class-fst-easypost.php       # EasyPost aggregator (trackers, webhook, signature, backfill)
│   ├── class-fst-updater.php        # Updater: version from the main branch, main-branch zip, folder fix, active state kept, no activation hook
│   ├── letters/
│   │   ├── class-fst-imb.php            # IMb encoder (USPS-B-3200) + SVG renderer
│   │   ├── class-fst-letters.php        # Letter model: serials, create/void/resend, statuses, emails, cron, flags
│   │   ├── class-fst-letter-address.php # USPS Addresses API v3 → routing code
│   │   ├── class-fst-ivmtr.php          # IV-MTR API client (BCG login, piece lookup)
│   │   └── class-fst-letters-admin.php  # Order meta box, AJAX, printable label, notices, Letters tab
│   └── carriers/
│       ├── class-fst-carrier.php      # Abstract carrier base class
│       ├── class-fst-carrier-ups.php  # UPS API (OAuth 2.0 + tracking)
│       ├── class-fst-carrier-usps.php # USPS API (OAuth 2.0 + tracking)
│       └── class-fst-carrier-usps-letter.php # USPS Letter: IV-MTR scans → statuses
├── assets/
│   └── css/frontend.css             # Customer-facing styles
└── tests/                           # Plain PHP, no WordPress: for t in tests/*-test.php; do php "$t" || break; done
    ├── bootstrap.php                # Stubs, in-memory $wpdb and WC_Order double for the tests
    ├── order-util-stub.php          # WooCommerce's OrderUtil for the tests: which order store is active
    ├── letters-bootstrap.php        # Stubs + mysqli $wpdb shim for the letter tests
    ├── letters-imb-test.php         # IMb encoder vs USPS-B-3200 test vectors; SVG bars within spec
    ├── letters-not-a-box-test.php   # Letters left out of boxes, costs, REST shipments[], add-tracking and EasyPost; remove voids
    ├── letters-fixes-test.php       # Flags gate, opcode order, IV-MTR probe, serial seeding, secrets, privacy, quiet zone
    ├── letters-status-test.php      # Order status: sticker lines covered, Shipped at first print, delivered 24 h after the final local scan, auto-complete, void after Shipped
    ├── letters-review-test.php      # 30 Nov reviews: no-scan delivery, one hours setting, void notes, pasted barcode refused, labels, package guards, wording, non-US
    ├── letters-emails-test.php      # 1 Dec: the two letter e-mails — product names and list, plain text, once per letter, only after a final local scan, Reply-To, what is held back
    ├── letters-review2-test.php     # 1 Dec reviews: a counted letter stays delivered, a flagged order waits for its letter, forwarded = flagged, the "Completed order" tick box, Remove letter, the upgrade marker, guards, words
    ├── letters-mixed-test.php       # 1 Dec: 10 days (a setting) with no scans; medication + sticker orders Shipped / Completed in every order of doing things; the words on the order
    ├── letters-ivmtr-lockout-test.php # A broken USPS scan login: one login per cron run, scans off, notice, back on after a passing test
    ├── letters-label-test.php       # The 4×6 label across a 5×7 envelope: USPS address lines, return address, page / rotation, OCR area, stamp corner, bar sizes
    ├── letters-logic-test.php       # IV-MTR scans → statuses, likely delivered, Addresses API parsing, MID/STID rules
    ├── letters-serial-mysql.php     # By hand, scratch MySQL: 1,000 concurrent serials unique, wrap, 45-day skip, reset
    ├── letters-e2e-wp.php           # By hand, throwaway WP + WooCommerce (wp eval-file): full letter lifecycle, USPS mocked
    ├── add-tracking-args-test.php   # FST_Order::normalize_add_tracking_args()
    ├── label-cost-args-test.php     # Money / weight / box-size spellings, standard box names, absent vs empty
    ├── label-cost-box-test.php      # One box, one cost: fan-out rows, removing the holding row
    ├── label-cost-import-test.php   # CSV reading, header detection, row validation, the import itself
    ├── label-cost-report-test.php   # Report maths: shared boxes, multi-box orders, NULL never 0
    ├── supplies-stock-test.php      # Price each from the latest purchase, on hand across purchases / usage / recount / a removed box, reorder notice
    ├── supplies-defaults-test.php   # Supplies list, defaults per box (standard, custom, fish count, weather), snapshots, suggestions, validation
    ├── supplies-report-test.php     # Label + materials split adding up, free shipping, local pickups, supplies report
    ├── ship-mode-test.php           # Ship mode rules, the service (order meta only), shared-cost maths for "went in another box"
    ├── waiting-cost-test.php        # 1.10.2: the waiting cost — amounts, set / change / remove, ship-mode refusals, use_waiting_cost on add / on a box, fst_tracking_added, REST, the Analytics block
    ├── waiting-cost-claim-test.php  # 1.10.2: two requests at once take one waiting cost once (each point, posts store and HPOS; the second waits for the lock), put back on a failed write, the add's message; a change, an unchanged re-save and a removal with an add coming in: box + waiting is never the amount twice
    ├── waiting-cost-lock-test.php   # 1.10.2 (PHP 8.1+): one lock per order — two requests as Fibers in every order, checked against the two one after the other; the faults of the version before by name; busy, no named locks, let go on every path, one order at a time
    ├── waiting-cost-remove-test.php # 1.10.2: removing the box that took it brings it back (edited amount, another cost waiting, shared box, typed cost), waiting_from_order_id, Save with no amount
    ├── waiting-cost-input-test.php  # 1.10.2: arrays, objects, null and booleans in every waiting-cost parameter (services, REST, AJAX): no PHP warning, nothing written; the AJAX ids never read as 1
    ├── safe-update-test.php         # An update replayed as WordPress runs it per route: folder, active state, no activation hook, nothing lost on failure, no downgrade; activation rules; the old EasyPost flag; the request
    └── hook-callbacks-test.php      # Static scan: every add_action / add_filter / menu callback names a method or function that exists
```

### REST API Endpoints

| Endpoint | Method | Auth | Description |
|----------|--------|------|-------------|
| `/fst/v1/shipment` | POST | Admin | Add tracking to an order via `FST_Order::add_tracking()` — the same service as the meta box (fan-out, coverage, dedupe, auto-detect, EasyPost/first poll, order notes + status) |
| `/fst/v1/order/{id}/shipments` | GET | Admin | Effective shipments (`get_effective_shipments()`) + line-item coverage for an order |
| `/fst/v1/shipment/{id}` | GET | Admin | Get shipment details + events (the four cost fields are the box's, plus `shared_box`) |
| `/fst/v1/shipment/{id}/cost` | POST | Admin | Record / change what the box of that shipment cost via `FST_Order::set_label_cost()` |
| `/fst/v1/shipping-options` | GET | Admin | `standard_boxes[]` (`name`, `length`, `width`, `height`, `dims`, and the box defaults `foam_cost`, `paper_cost`, `paper_feet`, `ice_packs`, `supply_id`), `label_sources[]`, `supplies[]` (`id`, `name`, `unit`, `counted`, `reorder_level`, `role`, `box_name`, `price_each`, `on_hand`, `recount_needed`, `low`), `foam_waste_percent`, `ship_modes[]` |
| `/fst/v1/order/{id}/ship-mode` | POST | Admin | Mark an order with no label of its own via `FST_Order::set_ship_mode()`: `mode` (`label` / `local` / `with_order`), `with_order_id`, optional `date`, `materials` (local) |
| `/fst/v1/order/{id}/waiting-cost` | POST | Admin | Save / change / remove the shipping cost waiting for a tracking number via `FST_Order::set_waiting_cost()`: `label_cost` (`''` / `null` removes), `label_source` |
| `/fst/v1/shipment/{id}/recheck` | POST | Admin | Force tracking update |
| `/fst/v1/track` | POST | Public | Customer lookup by order # + email |
| `/fst/v1/analytics` | GET | Admin | Status counts and late shipments |
| `/fst/v1/easypost-webhook` | POST | HMAC | EasyPost tracker.created/updated push |

"Admin" = `permission_callback` is `admin_check()` → `current_user_can( 'manage_woocommerce' )`. It works with cookie + `X-WP-Nonce` (admin.js) **and** with WordPress Application Passwords sent as HTTP Basic auth over HTTPS: the plugin hooks neither `determine_current_user` nor `rest_authentication_errors`, and WooCommerce's key/secret auth only covers `wc/*`. If Basic auth yields `rest_not_logged_in`, the host is stripping the `Authorization` header — see README.md for the `.htaccess` fix.

**`POST /shipment` params:** `order_id` (int, required — the order number in admin is the ID), `tracking_number` (required), `carrier` (`auto`|`ups`|`usps`, default `auto`, schema-enforced), `line_item_ids` (int array or comma-separated; required for regular orders; for a fulfillment order pass the *source* orders' item ids from `source_orders[].line_items[]` — never the fulfillment's own ids — and omit only when the box holds every item of every source), `ship_date` (optional `Y-m-d`, stored as midnight), the optional box cost fields `label_cost`, `box_weight`, `box_dims`, `label_source` (see "Recording What a Box Cost to Ship"; not schema-typed — the service validates them) and the optional `materials` (see "Recording What Went Into a Box"; the REST handler uses `has_param()`, so a JSON `null` means "record none" while a missing key means "the standard box's defaults"; also 400 `fst_invalid_materials` / `fst_unknown_supply`) and the optional `use_waiting_cost` (1.10.2, see "A Shipping Cost That Waits"; 400 `fst_two_costs`). Returns **201** with the service result (`message`, `shipment_id`, `shipment_ids`, `skipped_order_ids`, `failed_order_ids`, `carrier`, `shipments[]` post-poll summaries, `order_statuses{}`, and since 1.10.2 `waiting_cost_used`, `waiting_cost`), or `{"error","code"}` mapped from the service `WP_Error`: 400 `fst_missing_args` / `fst_no_items` / `fst_nothing_added` / `fst_invalid_ship_date` / `fst_invalid_label_cost` / `fst_invalid_box_weight` / `fst_invalid_box_dims`, 404 `fst_order_not_found`, 409 `fst_duplicate_tracking` / `fst_order_busy` (with `use_waiting_cost`: another request holds the order's lock; nothing written), 500 `fst_create_failed`. The messages are the ones the admin meta box shows.

```bash
curl -s -X POST 'https://fishotel.com/wp-json/fst/v1/shipment' \
  -u 'jeff:abcd efgh ijkl mnop qrst uvwx' \
  -H 'Content-Type: application/json' \
  -d '{"order_id":34183,"tracking_number":"1Z50W72W0115498880","carrier":"ups","line_item_ids":[4711]}'

curl -s 'https://fishotel.com/wp-json/fst/v1/order/34183/shipments' -u 'jeff:abcd efgh ijkl mnop qrst uvwx'

# Tracking + what the box cost, in one call (valid box / source names: GET /shipping-options)
curl -s -X POST 'https://fishotel.com/wp-json/fst/v1/shipment' \
  -u 'jeff:abcd efgh ijkl mnop qrst uvwx' \
  -H 'Content-Type: application/json' \
  -d '{"order_id":34183,"tracking_number":"1Z50W72W0115498880","carrier":"ups","line_item_ids":[4711],"label_cost":18.40,"box_weight":11,"box_dims":"10x10x10","label_source":"Partner A"}'

# Add or correct the cost later ("" or null clears a field, a missing key is left alone)
curl -s -X POST 'https://fishotel.com/wp-json/fst/v1/shipment/912/cost' \
  -u 'jeff:abcd efgh ijkl mnop qrst uvwx' \
  -H 'Content-Type: application/json' \
  -d '{"label_cost":"19.25","label_source":"Partner B"}'
```

**`POST /shipment/{id}/cost`** takes any of `label_cost`, `box_weight`, `box_dims`, `label_source`, `materials`, `use_waiting_cost` (1.10.2: 409 `fst_box_has_cost` / `fst_order_busy`, 400 `fst_no_waiting_cost` / `fst_two_costs` / `fst_invalid_waiting_order`; optional `waiting_from_order_id`; the body gains `waiting_cost_used`, `waiting_cost`) and writes to the box (tracking number) of shipment `{id}`. Returns **200** with `message`, `shipment_id`, `tracking_number`, the four fields, `shared_box`, `order_ids[]`, `materials`, `materials_total`, `total_cost`; errors as `{"error","code"}`: 404 `fst_shipment_not_found`, 400 `fst_no_cost_fields` / `fst_invalid_label_cost` / `fst_invalid_box_weight` / `fst_invalid_box_dims` / `fst_invalid_materials` / `fst_unknown_supply`. A 409 on `POST /shipment` writes no cost — use this endpoint to add it.

**`POST /order/{id}/ship-mode`** returns **200** with `message`, `order_id`, `mode`, `with_order_id`, `date`, `with_order_number`, `materials`, `materials_total`; errors as `{"error","code"}`: 404 `fst_order_not_found`, 409 `fst_order_has_shipments` / `fst_cost_waiting`, 400 `fst_invalid_ship_mode` / `fst_invalid_materials` / `fst_unknown_supply`.

**`GET /order/{id}/shipments`** returns `order` (`id`, `number`, `status`, `is_fulfillment`, `source_order_ids` = where a POST fans out to), `line_items[]` (`id`, `name`, `quantity`, `covered`), `fully_shipped` (null for fulfillments — coverage lives on the sources), `shipments[]` (row columns minus `tracking_data`, with `line_item_ids` decoded, `status_label`, `tracking_url`, and the box's `label_cost`, `box_weight`, `box_dims`, `label_source` + `shared_box`, `materials`, `materials_total`, `total_cost`) and `source_orders[]` (fulfillments only, one per `source_order_ids` entry: `id`, `number`, `status`, `line_items[]` with `covered`, `fully_shipped`, `shipments[]` — all from that source's own rows; these are the ids a POST needs). Since 1.9.18 also, for the order: `ship_mode` (`FST_Ship_Mode::describe()`), `weather_action` (the action seen, '' when none), `fish_count` (the quantities of the items not in a box yet; all of them when none or all are; a fulfillment counts its sources' items) and `default_materials` (`boxes[]`: `name`, `dims`, `materials` for every standard box; `custom`: the materials of a custom box) so a script or the theme can prefill. Since 1.10.2 also `waiting_cost` (`FST_Waiting_Cost::describe()` or null).

**`POST /order/{id}/waiting-cost`** (1.10.2) takes `label_cost` (required key; `''` or JSON `null` removes) and optional `label_source`; returns **200** with `message`, `order_id`, `waiting_cost`; errors as `{"error","code"}`: 404 `fst_order_not_found`, 400 `fst_invalid_label_cost`, 409 `fst_order_has_ship_mode` / `fst_order_busy` (another request holds the order's lock; nothing written).

#### For the label skill: POST the tracking here instead of driving the admin screen

The Finiship label skill's "save tracking on the order" step should not fill the order-edit meta box in a browser any more. Flow: `GET /order/{id}/shipments` → pick the uncovered `line_items[].id` for this box; for a fulfillment order pick the uncovered ids from every `source_orders[].line_items[]` that are in the box (never the fulfillment's own ids), and omit `line_item_ids` only when the box holds every item of every source → `POST /shipment` with `carrier: "ups"` → confirm `shipment_ids` is non-empty and `order_statuses[id] === "shipped"` in the 201 body — for a fulfillment, each fully-boxed source is `"shipped"` and a partially boxed source stays `"processing"` (a 409 means it was already saved). Keep the application password in the device credential store / an env var, never in the skill file.

The public `/track` endpoint validates order number + billing email and returns the same error for missing orders and email mismatches to prevent order enumeration.

The `/easypost-webhook` endpoint has no WordPress capability check (`permission_callback => __return_true`); it is authenticated by an HMAC-SHA256 signature in the `X-Hmac-Signature` header, verified against the configured webhook secret. Invalid/missing signatures return 401, malformed JSON returns 400, and an unresolved shipment returns 422.

### Shipment Statuses
| Status | Terminal? | Description |
|--------|-----------|-------------|
| `unknown` | No | Initial/unresolved state |
| `label_created` | No | Shipping label printed |
| `pre_transit` | No | Package accepted, not yet moving |
| `in_transit` | No | In transit to destination |
| `out_for_delivery` | No | On the truck for delivery |
| `delivered` | Yes | Successfully delivered |
| `exception` | No | Delivery exception occurred |
| `return_to_sender` | Yes | Being returned to sender |
| `failure` | Yes | Delivery permanently failed |
| `likely_delivered` | Letters only | Final carrier-route sort + no scans for N hours. Letters are never marked `delivered`; for Auto-Complete a letter counts as delivered 24 hours after its final local scan, or 10 days (a setting) after it was mailed when it never gets one. |

### Auto-Update Mechanism
No GitHub releases and no tags: the updater (`includes/class-fst-updater.php`) reads the `main` branch, like the shop's other plugins.

1. **Version:** it fetches `https://raw.githubusercontent.com/Dierks27/fishotel-shiptracker/main/fishotel-shiptracker.php` (with `?nocache=<time>` and `Cache-Control: no-cache`) and reads the `Version:` header. The answer is kept for 6 hours (transient `fst_github_update`; a failure for 30 minutes). The plugin's row on the Plugins page has **Check for Updates**, which asks again at once and says what it found.
2. **Offer:** only a version HIGHER than the installed one is put into WordPress's `update_plugins` transient; a lower one on main (main behind the site) is never offered and a left-over offer is removed.
3. **Download:** `https://github.com/Dierks27/fishotel-shiptracker/archive/refs/heads/main.zip`. `.gitattributes` keeps `tests/`, `.github/`, `CLAUDE.md` and the two git files out of it (nothing the plugin loads).
4. **Folder:** GitHub's zip unpacks to `fishotel-shiptracker-main/`. `fix_folder_name()` (`upgrader_source_selection`) renames it, in WordPress's working folder, to the folder the plugin is installed in (live: `fishotel-shiptracker`) before WordPress touches the installed plugin. A rename that fails, a download without `fishotel-shiptracker.php`, a download older than the installed version, or a plugins folder (or plugin folder) that `$wp_filesystem->is_writable()` says cannot be written stops the update with a message; nothing has changed then. (On an unwritable `plugins/` WordPress 7.1 itself would empty the plugin's folder, fail, and delete its own backup.)
5. **Active state:** `remember_active()` (`upgrader_pre_install`, priority 1) notes whether the plugin is active. WordPress's `Plugin_Upgrader::bulk_upgrade()` (Plugins page "update now", the details window's button on WordPress 7.x, Dashboard > Updates, WP-CLI) and the background updater never deactivate it. `Plugin_Upgrader::upgrade()` in a browser (`update.php?action=upgrade-plugin`: the "update now" link without JavaScript or opened in a new tab, and on older WordPress the details window opened from Dashboard > Updates) deactivates it silently first; `restore_active()` then makes it active again with `activate_plugin( …, true )` — silent, **no activation hook** — after a successful install, and after a failed one once WordPress has put the old files back (shutdown, priority 20). It calls `wp_clean_plugins_cache( false )` first: WordPress keeps its plugin list for the whole request, and a list read while the folder was in the temporary backup would make `activate_plugin()` refuse. A plugin that was inactive stays inactive. Not covered: an update cut off half way (PHP killed): WordPress leaves the old files in `wp-content/upgrade-temp-backup/` and never restores them by itself; upload the zip again and press Activate (safe since 1.10.1).
5a. **Inactive plugin:** its code is not loaded, so nothing above would run and WordPress would install GitHub's folder as a second copy. So Deactivate removes the offer (`withdraw_offer()` on `deactivate_<plugin>`; `check_for_update()` keeps it out for the rest of that request), and `FisHotel_ShipTracker::init()` creates the updater BEFORE the WooCommerce check, so it runs while WooCommerce is off.
6. **Nothing else runs in an update.** The activation hook (`FST_Activator::activate()`) is only for the owner pressing Activate, and it calls no carrier and no EasyPost. The database step of a new version is `FST_Activator::maybe_update()` on the next page load.

To publish a new version:
1. Bump the version in `fishotel-shiptracker.php` (header + `FST_VERSION` constant) and add a CHANGELOG entry
2. Merge / push to `main`
3. WordPress sites see it within six hours, or at once with **Check for Updates**

**Updating FROM 1.10.0 or earlier** (their updater ends with a non-silent `activate_plugin()`): through "update now", Dashboard > Updates, WP-CLI or the background updater nothing but the files changes. Through `update.php?action=upgrade-plugin` the OLD code's activation hook runs once more and writes `fst_easypost_backfill_pending`; 1.10.1 never acts on it and deletes it on its first page load (on a test copy the update page's own next request deleted it within a second). What new code cannot prevent: any request that loaded the OLD code before the files were replaced (a tracking run in progress, an Action Scheduler batch that reaches `fst_poll_shipments` later) and reaches the EasyPost check (priority 20) after the flag was written; if no request of the new code has deleted it by then, that old run registers the USPS packages with EasyPost. Maintenance mode does not close this (`upgrade()` in a browser does not use it, and it never stops a request that is already running). On a host that forbids WordPress clearing the PHP opcode cache (`opcache.restrict_api`) with `validate_timestamps=0`, old code can keep running longer. A flag row stored NOT autoloaded is not seen by the page-load removal (old code always wrote it autoloaded); the first tracking run of the new code deletes it without acting on it. So the first update to 1.10.1 is best done with "update now" on the Plugins page (or Dashboard > Updates), which never writes the flag.

---

## Troubleshooting

### Shipments not updating
- Check Settings > Advanced > Polling Interval (default 3600s = 1 hour)
- Enable Debug Logging and check `wp-content/fst-debug.log`
- Verify carrier credentials with the Test Connection buttons
- Check that WordPress cron is running (`wp cron event list`)

### Emails not sending
- Use the Test Email button in Settings > Email Designer
- Verify Status Actions are configured to send emails for the desired statuses
- Check that your WordPress site can send email (WP Mail SMTP or similar)

### Analytics showing unexpected numbers
- Analytics exclude "Unknown" and "Label Created" statuses
- All date filtering uses **ship_date**, not the date records were created
- Use the date range selector to narrow down the timeframe
- Box Costs leave out every box without a recorded label cost — the "Without a Cost" card says how many. Add the costs on the orders or import them under Settings > Boxes & label costs
- A supply's "Used" on the Analytics page counts the boxes SHIPPED in the range (a box still "Unknown" / "Label Created" is not in it yet); "On hand" under Settings counts every recorded box at once

### A supply's count looks wrong
- On hand = bought − used on boxes ± recounts. Check the purchase log (a case logged twice, or with the wrong "how many") and recount: Settings > Boxes & label costs > Purchases & stock
- "Recount needed" means more was used than the books say was ever bought — log the missing purchase, or recount
- A box only takes supplies off the shelf when its materials are recorded: a custom-size box, or tracking added without a box size, records none by itself

### A box counts a supply at $0.00
- The box was recorded before that supply had a purchase logged, so there was no price each yet. Log the purchase (Settings > Boxes & label costs > Purchases & stock), then open the box and save its materials again: the line takes the price each. Other boxes are not touched
- A line sent with `unit_cost` 0 (a free one) reads the same on record; it stays 0 only as long as it is sent with 0 — the theme's Shipments box does that for the lines added through "Add supply…"

### Plugin update requires two clicks
- Fixed in v1.5.2. If on an older version, the second click completes the update normally.
