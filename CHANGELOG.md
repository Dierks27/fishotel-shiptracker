# Changelog

All notable changes to FisHotel ShipTracker will be documented in this file.

## [1.10.2]

A shipping cost that waits for its tracking number. For boxes a supplier packs and ships: the price of the shipping is known when the order is placed with the supplier, the tracking number comes days later (sometimes two, when part of the order follows on backorder). No database change (still 1.5.0), no carrier call, nothing sent to customers, no order status change.

- **Save the cost on the order first.** `FST_Order::set_waiting_cost()` (AJAX `fst_set_waiting_cost`, REST `POST /fst/v1/order/{id}/waiting-cost`) keeps an amount and where it was bought as order meta (`_fst_waiting_cost`, `_fst_waiting_cost_source`, `_fst_waiting_cost_date`, `_fst_waiting_cost_by`, through the order object). The amount is read like a box's label cost; an empty amount removes it. One per order at a time; an order that already has boxes may get one (the rest that follows). A local pickup or an order that went in another order's box has no box of its own and is refused (`fst_order_has_ship_mode`, 409); and such a mark is refused while a cost waits (`fst_cost_waiting`, 409). Each save, change or removal leaves a private order note. Read it with `FST_Waiting_Cost::describe( $order )`.
- **The box takes it when asked.** `use_waiting_cost` on adding tracking (`fst_add_tracking`, `POST /fst/v1/shipment`) puts the waiting amount (and its source, unless the call names one) on the new box, once per tracking number as always, and removes it from the order with a note. With a typed cost as well it is refused before anything is written (`fst_two_costs`). With nothing waiting, or a box that already has a cost, the tracking is added and nothing moves. Without `use_waiting_cost` nothing changes: a script that does not send it never takes a waiting cost. The same on a box that has no cost yet: `use_waiting_cost` on `fst_set_label_cost` / `POST /shipment/{id}/cost` (also a combined order's cost from a source order's box); refusals `fst_box_has_cost` (409), `fst_no_waiting_cost`, `fst_two_costs`.
- **Two actions for other plugins:** `fst_waiting_cost_saved` ( order id, now, before ) after a save or removal, and `fst_tracking_added` ( rows, result, args ) once after every successful add (AJAX, REST and the order form's own save), with each row's order, shipment id, tracking number and the lines it covers.
- `GET /fst/v1/order/{id}/shipments` carries `waiting_cost`. Analytics → Box Costs lists "Costs waiting for a tracking number" (how many, the total, the 20 oldest), whatever the date range; a waiting cost is in no other figure until it is on a box.
- The plugin's own Shipment Tracking box: a row to save, change or remove the waiting cost, and "Use the waiting cost" on the add form.
- **One waiting cost, one box.** The cost is claimed before it goes on a box (the delete of its meta row in the active order store; only one request's delete removes it), so two tabs or a double click can never put it on two boxes; the second add goes through without it and says so. A box that cannot be written gets nothing and the cost waits again as it was. The box gets what the store held when the cost was claimed (a change made a moment before is not lost), and a change saved in the same moment a box takes the cost is never on the box and waiting at once: it waits as a new cost when the box took the old amount, and when the box took the new amount the answer and the note say "A box took it in the same moment: it is on the box, nothing waits." An unchanged save, or a removal, of a cost a box took in that moment writes nothing and says so.
- The add's message says what happened to the waiting cost: "The waiting shipping cost $12.50 is now on this box." / "No shipping cost was waiting any more: this box has no cost yet."
- **Removing the box that took it** (a mistyped tracking number) brings its cost — the edited amount, if it was changed by hand — back to wait on the order, with a note and `fst_waiting_cost_saved`; when another cost already waits, it goes with the box and the note says so. On a box shared by several orders it comes back when the box's last row goes, whichever order's row went first.
- The answer of `fst_remove_tracking` is now an object with `message`, `waiting_cost_back`, `waiting_cost_order_id`, `waiting_cost`, `shipment_id` and `tracking_number`, no longer the string "Tracking removed.": a caller that showed the string reads `message`.
- `waiting_from_order_id` on `fst_set_label_cost` / `POST /shipment/{id}/cost`: the order whose waiting cost the screen showed (its own order or its combined order, else `fst_invalid_waiting_order`; on both, a value that is not a plain value is refused).
- `fst_set_waiting_cost`, `fst_set_label_cost` and `fst_remove_tracking` read `order_id` / `shipment_id` as a plain whole number only: an array or "1abc" is "Order ID required." / "Shipment ID required.", no longer read as 1.
- The Shipment Tracking box: Save with no amount says "Type the amount, or use Remove." instead of removing the cost.
- Tests: `tests/waiting-cost-test.php`, `tests/waiting-cost-claim-test.php`, `tests/waiting-cost-remove-test.php`, `tests/waiting-cost-input-test.php`.

## [1.10.1]

From 1.10.1 on, updating and pressing Activate never start anything you pay for. **For the update to 1.10.1 itself, use "update now" in ShipTracker's row on the Plugins page (or Dashboard > Updates).** No database change (still 1.5.0).

- **An update only replaces the files**, in the folder ShipTracker is installed in, and leaves it switched on if it was on. It never runs the activation step, on any WordPress update route ("update now", the details window, Dashboard > Updates, the background updater, WP-CLI, `update.php?action=upgrade-plugin`). Up to 1.10.0 the plugin's own updater called `activate_plugin()` after moving the new folder into place, and on the last of those routes that ran the activation step. Now the updater notes whether the plugin was active before WordPress touched it and, only when WordPress has switched it off for the update, switches it on again silently, also after a failed update (`FST_Updater::remember_active()` / `restore_active()`; WordPress's cached plugin list is read again first, which a failed update on `update.php` needed).
- **Pressing Activate never starts the paid EasyPost registration by itself.** Up to 1.10.0 every activation asked the next tracking run to register every USPS package with EasyPost, which charges for each one. Now only a site coming from a version older than EasyPost support (stored database version below 1.1.0) asks for it, once. Never a first install, never Deactivate → Activate or a restore from a backup on a site at 1.1.0 or later.
- **The old switch for that registration is ignored and removed.** `fst_easypost_backfill_pending` is never acted on and is deleted wherever this version meets it (every page load before the tracker is set up, every tracking run, the database step, activation). This matters because the update TO 1.10.1 is run by the old version's code, which on `update.php?action=upgrade-plugin` still writes it once. The registration now waits for `fst_easypost_backfill_request` (`FST_Backfill_Request`), which only this version writes.
- **One button, if the registration is ever wanted:** ShipTracker > Settings > Carriers > EasyPost > "USPS packages not yet with EasyPost". It says how many USPS records it would send, that old records are counted too (how many are still "Unknown" or "Label Created", and when the oldest was added), asks first, runs at the next tracking check and can be cancelled until then.
- **GitHub's folder name is fixed before anything installed is touched.** GitHub's zip unpacks to `fishotel-shiptracker-main`; it is renamed to the plugin's own folder in WordPress's working folder (`upgrader_source_selection`). If that fails, if the download is not ShipTracker, if it is OLDER than the installed version, or if WordPress cannot write to the plugins folder, the update stops with a plain message and nothing has changed.
- **Deactivate takes the update offer away**, and the updater now runs even while WooCommerce is switched off. An inactive plugin's code does not run, so an update offered for it would have been installed as a second copy in `fishotel-shiptracker-main`.
- **Update check:** a lower version on the main branch is never offered and a left-over offer is removed; the answer is kept for six hours; "Check for Updates" asks again at once and says what it found. The details window's Changelog tab links to this file.
- Tests: `tests/safe-update-test.php` replays an update the way WordPress runs it for each route, on real folders, and checks the activation rules, the old switch, the request and the settings wording.

## [1.10.0]

- **New shipment type: USPS Letter (`usps_letter`).** Tracks plain stamped First-Class letters with a uniquely serialized Intelligent Mail barcode (IMb) and USPS Informed Visibility (IV-MTR) scans. First use is FisHotel stickers mailed by letter (`_fishotel_sticker_mail_letter`), but any order can get a letter.
- IMb encoder (`includes/letters/class-fst-imb.php`): pure PHP port of USPS-B-3200 with no bcmath/gmp. It matches all four Appendix C test vectors, and the settings tab shows a live self-test. Bars are drawn as SVG in physical inches and snapped to the printer's dot grid (203/300/600 dpi), staying within spec for width, pitch and height.
- Serials: atomic `UPDATE … LAST_INSERT_ID()` counter on the `fst_letter_serial` option, plus a per-order create lock. A 1,000-way concurrency test produced 1,000 unique serials. The counter wraps to 1 and skips any serial used in the last 45 days. "Reset" refuses any value that would reuse a recent serial.
- Address: USPS Addresses API v3 with the existing USPS client credentials, using its own `addresses`-scope token (`fst_usps_addresses_token`). The package tracking token and calls are unchanged. DPV-confirmed addresses get an 11-digit routing code. Anything else still prints with a 9- or 5-digit code and an "address not fully validated" warning on the order and label screen.
- Order screen: new "USPS Letter Tracking" meta box with Print label, Reprint (same IMb), Mark mailed, Void & regenerate (new serial, logged) and Resend. The printable label defaults to one 4×6 for the RX106HD that goes across a 5×7 envelope (see "The letter label" below). Other layouts: 4×6 portrait, #10 envelope, or a custom size.
- Tracking: IV-MTR REST API (BCG login, documented in the IV-MTR API Developer Toolkit v2.6.4). Polling only starts after "Test IV-MTR connection" passes on the live server. The first 5 raw responses are logged so the format can be checked. Scans are mapped by opcode first (overrides, then IV-MTR Operation Codes List v11.2); only an opcode not on the list falls back to its mail phase:
  - origin → In Transit
  - destination (regional plant) → In Transit; carrier-route sort → Out for Delivery, shown as "At Local Post Office"
  - final sort, then N hours with no scans → new **Likely Delivered** status
  - opcode 517 (logical delivery) → Likely Delivered at once
  - PARS scans (037, 052, 058, 059, 086–099: forwarded to a new address / returned) → Exception, for the shop to look at
  - letters never become "Delivered"
- Flags (admin only, and only while IV-MTR is verified and has been asked about the letter): no scans 5 days after mailing; nothing delivery-type after 14 days, with a one-click "Resend". The first scan auto-marks an unmailed letter as mailed.
- Letters have their own emails, two per letter (see "The owner's answers of 1 Dec" below). Customers see a letter progress bar on My Account.
- **The order status (owner's rule, 30 Nov):** a letter covers its order's sticker lines (the Sticker giveaway's `_fh_sticker` lines) like a box covers its items. The first print of its label marks a Processing order **Shipped** (never Completed) when every line now has a shipment — so a sticker-only order is Shipped at print; otherwise the status is left alone with a note (e.g. medication the supplier ships itself). A reprint changes nothing. USPS never scans a letter as delivered, so a letter counts as delivered 24 hours after its final local scan (a later scan restarts it, a forward / return scan stops it); then, from cron, Auto-Complete Orders completes the order when every line is delivered (boxes delivered, letters past their 24 hours), from Processing or Shipped only. The letter box shows "Final local scan … — completes …". A letter voided after the order went Shipped leaves the status alone, with a note. Package rules are unchanged.
- **The letter label:** one 4×6 thermal label laid out landscape (6×4) across a 5×7 envelope, printed as a 4×6 portrait page with the layout turned on it so the print dialog needs nothing ticked. Return address top-left (the Letters setting, else WooCommerce's store address), 10 pt black; a dashed stamp box top-right, kept blank; the delivery address in the middle in 13 pt bold capitals, USPS style (no punctuation, CITY ST ZIP+4), with the barcode directly above the name line, inside the envelope's OCR read area and clear of the barcode clear zone. The Letters tab says where the label and stamp go.
- Package tracking is untouched. Letters are excluded from `get_due_for_poll()`, late shipments and package analytics, and `process_status_change()` hands letters off before any package logic runs.
- New table `wp_fst_letters` (DB 1.5.0). The upgrade from 1.4.0 runs on the first page load of the new code on an already-active plugin (no activation needed, as after "Replace current with uploaded"): it only adds the table and seeds the non-autoloaded `fst_letter_serial` row with `INSERT IGNORE`, is safe to run twice, and calls no carrier and no EasyPost. Logging uses `wc_get_logger()` with source `shiptracker-letters`.
- **A letter is not a box** (review of 24 Nov): `get_effective_shipments()` leaves letters out, so a sticker letter on a fulfillment order no longer hides the combined box and never marks an item shipped; `GET /order/{id}/shipments` lists letters under a new `letters[]` key (also per source order), never in `shipments[]`; `set_label_cost()` refuses a letter (`fst_letter_not_box`); `FST_Shipment::get_order_boxes()` skips letters; add-tracking refuses carrier `usps_letter` (`fst_invalid_carrier`); only a `usps` shipment is ever promoted to EasyPost; removing a letter's shipment row voids its letter; Re-check on a letter says when IV-MTR is off. The orders-list Tracking column still shows a letter's badge.
- **IV-MTR:** "Test IV-MTR connection" fails on HTTP 404 and on an answer with no data and a message (e.g. "User is not authorized to view data" — a login that cannot see the Mailer ID), showing USPS's message; polls treat both as errors too. The refresh token is stored encrypted like the password; with no OpenSSL in PHP the password and token are not saved at all (the Letters tab says why) instead of being saved readable.
- **Serials:** the counter row and the per-order create lock use `INSERT IGNORE` (WordPress's `add_option()` is an upsert and could reset the counter or let two clicks both take the lock). A mailed letter can no longer be voided and regenerated (Resend instead).
- **Privacy:** Tools → Erase Personal Data blanks the address kept on an order's letters; the letter e-mail log names the order, not the e-mail address; the customer's name is escaped in letter e-mails; the public `/track` answer no longer includes `raw_data`. Deactivating clears the letter logins and the refresh token.
- **Barcode:** quiet zones are rounded up to whole printer dots (203 dpi: 0.128 in, was 0.123 in).
- **Letters tab:** a note on what makes a letter machinable (a 5×7 envelope is one: letter size, 7 ÷ 5 = 1.4 within 1.3–2.5; flat, no stiffener, address along the long side), and "mail test letters to yourself first".
- **Install zip:** `.gitattributes` keeps `tests/` (and `.github/`) out of GitHub's zips. `tests/letters-serial-mysql.php` refuses any database that is not an empty scratch one; `tests/letters-e2e-wp.php` refuses to run unless the site defines `FST_E2E_THROWAWAY`, and uses only invented names and addresses.
- **Reviews of 30 Nov (fixed before install):**
  - A mailed letter that never gets a scan at the customer's post office (USPS scans off, or sorted by hand) now counts as delivered a set number of days after it was mailed (10 by default since the owner's answer of 1 Dec, see below), so a fish + sticker order completes once its box is delivered instead of staying Shipped for ever. A forwarded / returned letter (Exception) and a letter that was resent never count. The letter box says when ("No scan at the customer's post office yet — completes … (10 days after it was mailed)").
  - The hours after the final local scan are the Letters setting ("Count a letter as delivered N hours after its last scan at the customer's post office", 24 by default) — one number for the e-mail and the order.
  - A USPS scan login that stops working (password changed or expired) is tried once per cron run, not once per letter: the run stops at the first login / access error, a refused login switches letter scans off until "Test IV-MTR connection" passes again (`FST_IVMTR::mark_broken()`, option `fst_ivmtr_broken`), and an admin notice says what to do. "Too many requests" also ends the run. The test refuses to run with no Mailer ID / STID.
  - Printing: the label page records the print (and may mark the order Shipped) and only then refreshes the order page that opened it (tab name `fst-letter-label`). Before, the order page reloaded at once and could show Processing; pressing Update there put a Shipped order back to Processing for good.
  - Void & regenerate notes only the barcode it voided (it removes its temporary row directly), and the replacement's first print adds no second "printed" note. `FST_Shipment::delete()` notes a voided letter only when it really voided one.
  - A letter's barcode (whole, its 20-digit code, or as printed with spaces) pasted into Add tracking is refused (`fst_letter_barcode`) — it used to become a UPS row, or a USPS package with a paid EasyPost tracker.
  - A scan at the regional plant stays In Transit ("At the USPS plant that serves your area"); "At Local Post Office" is the final sort. A letter's Out-for-Delivery status reads "At Local Post Office" everywhere (`FST_Carrier::get_status_label( $status, $carrier )`), its carrier "USPS letter" (`get_carrier_label()`).
  - The "mailed" e-mail no longer promises a note "when it's close" and has no step-by-step bar (its wording was rewritten again on 1 Dec, see below).
  - A non-US address is refused (`fst_letter_not_us`): the barcode, the stamp and the label are domestic.
  - Label: long return-address lines wrap; the print view says why it looks sideways, which way to turn it onto the envelope, and that the barcode should measure 2 7/8 in (else the print scale is not 100%); the address warning is plain ("USPS could not check this address. You can still mail it…"); "Other sizes" left the daily view (the Letters tab has the size).
  - Letters tab: "Type 310" for the STID (with a warning when it is not 310), every missing setting named at once, Barcode ID / counter / barcode check under "Leave these as they are", the scan section as three plain steps, typing the BCG login switches scans on in the same save, custom size boxes only for Custom, "never mail a label printed on a copy of this site".
  - Order box: "Create another letter" asks first; "(replaced by a resend)"; two stickers default to "stickers"; flag notices say what to do next; letters stop being polled 120 days after mailing (USPS keeps scans 120 days). The Shipments page says its cards count boxes only.
- **The owner's answers of 1 Dec (before install):**
  - **Two e-mails per letter, no more.** (a) "We've mailed your …" when Mark mailed is clicked (or at the first scan of a letter that was never marked mailed). (b) "Your local post office has your …", once per letter, the first time the letter has a final local scan (the sort at the customer's own post office) — from cron, never again for a later scan, and never for a letter without such a scan (a final scan first seen more than 72 hours late sends nothing either). Both are on by default; each is claimed with one conditional `UPDATE` on new columns `wp_fst_letters.mailed_emailed_at` / `local_emailed_at`, so two cron runs or a double click cannot send twice. A Resend makes a new letter with its own two. The "should be in your mailbox" e-mail a day later is **off** by default (the setting stays).
  - **Both e-mails name and show the products.** They open with the products by name as on the order — "your Blue Tang Sticker", "your 3 stickers (3 × Blue Tang Sticker)", "your 2 stickers (Blue Tang Sticker, Clownfish Sticker)", "… and 2 more" past three, a very long name cut at a word — and show a small "In the envelope" list (picture where the product has one, name, quantity), built from the letter's own lines only (`FST_Letters::letter_items()`), never the rest of the order. No picture, a deleted picture or a deleted product gives no image at all. New shortcodes for the Letters tab texts: `{letter_item_names}`, `{letter_items_short}` (subject lines), `{letter_items}`; `{letter_contents}` still works; `{customer_name}` is "there" for a customer with no first name. Each e-mail has a plain-text part (`phpmailer_init`, only while a letter e-mail is being sent), narrows to a phone screen (`FST_Email::wrap( …, $fluid = true )` — package e-mails are byte for byte as before) and carries a `Reply-To` (`FST_Letters::reply_address()`: the new Letters setting "Replies go to", else the address of the theme's Contact page, else WooCommerce's "From" address, else the admin's), because both ask the customer to reply if the envelope does not arrive. (b) says it is the last update and never that the order is "complete".
  - **Nothing else is sent for the letter.** Found by running it on a live-like site: printing (Shipped) sends nothing, package Status Actions never fire for a letter, and the one extra e-mail was WooCommerce's "Completed order" at the letter's auto-complete. While the letter flow itself changes the status of an order whose EVERY shipment is a letter (`FST_Letters::quietly()`: Shipped at print, Completed when the letter counts as delivered), that e-mail is held back for that change only — a filter on `woocommerce_email_enabled_customer_completed_order` reading a flag that is up only during the change (filter `fst_letter_quiet_emails` to name more WooCommerce e-mail ids). Nothing is switched off site-wide, a status changed by hand sends what it always sent, and an order that also has a package gets the package's usual e-mails and the usual "Completed order" e-mail, plus the letter's two.
  - **No scans: 10 days, not 7, and a setting.** Letters tab > Tracking timing > "With no scan there, count it as delivered N days after you click Mark mailed" (`delivered_no_scan_days`, whole days, 3 to 60, default 10; `FST_Letters::no_scan_delivered_days()`). Every help text, box line, note and notice follows it.
  - **Medication + sticker orders** (the supplier ships the medication, the owner adds its tracking number the usual way): the order is Shipped once the letter is printed and every line has a shipment, in either order, by every way of adding tracking. Fixed: when the tracking number was added with every line ticked (or through the order form's own save, which lists every line), the order became Completed the moment the package was delivered, while the sticker was still in the mail. Now a line that travels in a letter is delivered when the letter is (`FST_Letters::shipment_delivery_state()`, used by `FST_Tracker::is_order_fully_delivered()`): the order completes when the package is delivered AND the letter counts as delivered, whichever comes last. Without a letter in use on the order nothing changes for boxes. The print note now reads "… The order will be marked Shipped when the rest of the order has a tracking number."; the letter box says what the order still waits for ("The order completes when the package is delivered too."), and, before Mark mailed, what to do next.
  - Mark mailed is one conditional `UPDATE` (a double click cannot mark, and e-mail, twice).
- **Reviews of 1 Dec (fixed before install):**
  - **A letter counted as delivered stays delivered.** Cron counts a letter once; the package's own completion check used to work the letter out afresh, so a medication + sticker order stayed Shipped for good when the days or hours setting was raised, or a later scan showed up, between the count and the package's delivery. Now a counted letter in use is delivered unless USPS forwarded or returned it (`FST_Letters::shipment_delivery_state()`).
  - **An order whose sticker goes by letter waits for that letter, also before one is made.** With the supplier's tracking number added with every line ticked (or through the order form's save) and the package delivered before any letter was printed, the order became Completed with the sticker never mailed, and dropped off the "Stickers to mail by letter" line. Now the sticker lines of a flagged order with no letter are not delivered by a box that lists them (`FST_Letters::lines_waiting_for_a_letter()`, read by `is_order_fully_delivered()`); the order is still Shipped at once, and completes when the letter is printed, mailed and counted — the same end as letter first. The letter box says "The order can only complete after this sticker letter is mailed." Orders placed before letters arrived on the site (option `fst_letters_since`, set by the upgrade) keep the old rule, and so does every order that is not flagged.
  - **Remove letter.** A letter that is not mailed yet can be removed from the order box (a label made by mistake): its barcode is voided, and an order whose other shipments were delivered meanwhile completes (`FST_Letters::remove_unmailed()`, `FST_Tracker::maybe_complete_after_letter_removed()`). Before, one click on "Print letter label" on a box order held it at Shipped for good.
  - **A letter USPS forwards or returns is flagged at once** (flag `exception`: admin notice with Resend, order note, the admin flag e-mail) — before, the owner heard nothing until the 14-day notice, which said "no scan at the customer's post office".
  - **A package and a sticker letter on one order: a tick box for WooCommerce's "Completed order" e-mail.** Letters tab > Letter emails > "An order with a package and a sticker letter: do not send WooCommerce's Completed order e-mail when ShipTracker completes such an order" (`quiet_completed_with_package`, off by default). Off: such an order gets that e-mail once, as any package order does. Ticked: it is held back for the automatic completion, whichever shipment finishes last (`FST_Letters::holds_back_for()`; the package path goes through `FST_Tracker::change_order_status()`), so the customer gets the package's own e-mails and the letter's two. Orders with no letter and status changes by hand are never touched.
  - **Upgrade:** `maybe_update()` keeps a marker of its own (`fst_letters_schema`), so a site that ever ran an earlier 1.10.0 build (DB already 1.5.0, `wp_fst_letters` without the two e-mail columns) gets them on its first page load — before, both customer e-mails silently never went there. The install zip leaves `CLAUDE.md` out.
  - **Words:** e-mail 1 says "at most one more update about this envelope" (true on an order with a package too); a sticker-only order that FisHotel Misc does not flag still says "stickers" (the letter's word is read from its sticker lines); "… and 3 more" counts stickers like the number in front; the optional third e-mail reads right for one and several; "Sticker letter printed" for one or several; a Completed order's letter box says "counts as delivered" and nothing about the order; "Mailed" instead of "waiting for the first USPS scan" while scans are off; plain flag notes; the red notice says "scan login"; a "Replies go to" that is no e-mail address says so; My Account heads a letter "Letter" and shows no "Tracking #" for it; the public tracking lookup calls a letter at its post office "At Local Post Office". The e-mail text boxes show the whole default wording, and "Start from this wording" copies it in. A letter counted as delivered with no scans shows "Counted as delivered" in the order box (not "In Transit"); in the e-mail list a product with no picture lines up with the ones that have one.
- Tests (see `tests/README.md`): `tests/letters-imb-test.php`, `letters-logic-test.php`, `letters-not-a-box-test.php`, `letters-fixes-test.php`, `letters-status-test.php`, `letters-label-test.php`, `letters-review-test.php`, `letters-ivmtr-lockout-test.php`, `letters-emails-test.php`, `letters-mixed-test.php` and `letters-review2-test.php` run in the CI gate (plain PHP); `tests/letters-serial-mysql.php` (scratch MySQL) and `tests/letters-e2e-wp.php` (throwaway WordPress) run by hand.

## [1.9.18]

The rest of what a box costs — its materials — and a count of supplies.

- **Supplies (Settings → Boxes & label costs):** a third list, nothing seeded: name, unit (each / sheets / feet / free text), "count it down", a reorder level for counted supplies, and an optional use so a new box finds the supply by itself — heat pack, ice pack, fish bag, foam, paper, or the box of one standard box. At most one supply per use (a box supply: one per standard box); a standard box that is renamed keeps its box supply. Supplies keep a stable id that is never reused. `FST_Supplies::get_supplies()` for the theme.
- **Purchases (DB version 1.4.0, new table `wp_fst_supply_purchases`):** log each case, sheet or roll — date, how many, total paid, where it was bought; add, correct and remove on the settings tab (own forms, nonce `fst_supply_action` + `manage_woocommerce`). The price of one = total paid ÷ how many of the latest purchase (by date, then id), kept to four decimals so $18.99 for 144 is not rounded to 13 cents each; every line and every total is whole cents. The foam supply keeps its sheet size (8 ft × 4 ft, ½ in by default).
- **Standard boxes** gain a foam cost and a paper cost (two separate flat amounts, default 0.00), the feet of paper per box (optional) and the ice packs that go in when cooling is needed. Beside the two amounts a suggestion is shown with its working — foam: the box surface, all six sides, 2(LW + LH + WH) in square feet × the price per square foot of the latest foam purchase × (1 + the new foam waste setting, 15% by default), e.g. "4.2 sq ft of a 32 sq ft sheet"; paper: feet per box × the price per foot of the latest paper purchase. A suggestion is only filled in when it is clicked.
- **Materials per box (new table `wp_fst_supply_usage`):** lines of supply + quantity + unit cost and the two flat amounts, with the total, all snapshotted when recorded — a later purchase at another price or a changed box setting never rewrites a recorded box. Keyed by tracking number, so "one box, one cost" holds for a shared box and what was used is one query. `FST_Supplies::get_box_materials()` / `set_box_materials()` / `clear_box_materials()`; `FST_Shipment::get_order_boxes()` entries gain `materials`, `materials_total` and `total_cost`.
- **Defaults:** when tracking is added with a standard box and no `materials`, the box's usual materials are recorded: one of its own supply, its foam and paper cost, a fish bag per fish (the quantities of the shipment's line items), one heat pack when the order's weather action is `heat_pack`, the box's ice-pack count when it is `cooling`. A custom size records nothing by itself. The weather action is read defensively from the order meta the FisHotel Misc plugin's Weather section writes (`_fh_weather_action`; a source order of a combined box takes its wrapper's; a note made for another delivery date is ignored) — no dependency; filters `fst_order_pack_action` and `fst_box_fish_count`.
- **Stock (new table `wp_fst_supply_counts`):** on hand = bought − used on boxes ± recounts. A recount sets the real number and stores the difference with the date and who counted. Removing the last shipment row of a tracking number gives the box's supplies back; changing a box's materials gives back the old lines and takes the new. Never negative on screen: below zero shows 0 with "recount needed". A reorder notice (counted supplies at or under their level, with how many are on hand) on the ShipTracker dashboard widget and at the top of the Supplies list; `apply_filters( 'fst_low_supplies', array() )` returns the same list to other plugins.
- **How it went out:** an order with no label of its own can be marked "Local pickup" (a real zero label cost; it may carry materials, which count down like a box's) or "Went in another order's box" (that order's box or boxes then count this order's shipping paid against their cost, exactly like a shared fan-out box). Stored as order meta through the order object (HPOS-safe) — never a shipment row: no customer e-mail, no status change, no polling. Clearing it, or adding tracking to the order, puts it back to normal. `FST_Order::set_ship_mode()` behind the new AJAX action `fst_set_ship_mode` (nonce `fst_nonce`, `manage_woocommerce`) and `POST /fst/v1/order/{id}/ship-mode`; `FST_Ship_Mode::describe()` to read it.
- **Input:** `fst_add_tracking` / `POST /fst/v1/shipment` and `fst_set_label_cost` / `POST /fst/v1/shipment/{id}/cost` accept an optional `materials` — `{ lines: [ { supply_id | supply, qty } ], foam_cost, paper_cost }`, as an array or a JSON string. On add: absent = the defaults above, present = taken as sent, null = none. On update: absent = left alone, empty = removed, and `lines` / `foam_cost` / `paper_cost` are each kept when absent. Quantities are 0 or more with at most two decimals, below a million (0 removes the line), an unknown supply is an error (`fst_unknown_supply`), money follows the label cost rules (`fst_invalid_materials`); everything is checked before anything is saved.
- **REST:** `GET /fst/v1/shipping-options` also returns `supplies[]` (id, name, unit, role, price_each, on_hand …), each standard box's defaults and `supply_id`, `foam_waste_percent` and `ship_modes`. `GET /fst/v1/order/{id}/shipments` returns per shipment the box's `materials`, `materials_total` and `total_cost`, and for the order its `ship_mode`, the `weather_action` seen, the `fish_count` and `default_materials` for every standard box and a custom one, so a script or the theme can prefill.
- **Meta box:** the plugin's own Shipment Tracking box shows a box's materials, edits them with the label cost (offering the usual amounts while none are recorded) and has "How it went out" on an order without a shipment.
- **Analytics → Box Costs** (was Label Costs): every "cost" is now label + materials, with the split — label, boxes, foam, paper, bags, packs, other — for all boxes, by box size and by label source; the losses table shows label and materials; new lines for free shipping given (orders that shipped with a label and paid no shipping: how many, what they cost), local pickups (how many, their materials) and orders that went in another order's box. A new **Supplies** report for the range: bought (how many, money), used, on hand now, at or under the reorder level — and for foam and paper what was bought beside what the per-box amounts added up to, so a ballpark can be corrected. Boxes without a label cost stay out of the differences as before; their materials are still counted in the supplies figures.
- Packing review fixes: a line recorded before its supply's first purchase (at 0.00) takes the price each the next time the box's materials are saved, instead of staying at 0.00 for good — and logging an opening purchase for every supply is now a documented first step; a line already on a box keeps the name, use and unit it was recorded with when the box is saved again, so a supply that was renamed or lost its use no longer moves a recorded cost between the parts of the split; a local pickup or "went in another box" mark that is saved again without a date keeps the day it was made (a pickup whose materials were corrected no longer left the report of its week); an order that carries other orders can no longer be marked as a local pickup; tracking saved with the order form (the non-AJAX path of the plugin's own box) now ends a local pickup / "went in another box" mark like the AJAX path does, so the order is not counted both ways.
- Database: upgrading from 1.2.0 or from 1.3.0 only adds (three tables; from 1.2.0 the four cost columns as well) — every existing row is kept as it is.
- Tests (plain PHP, no WordPress): `tests/supplies-stock-test.php`, `supplies-defaults-test.php`, `supplies-report-test.php`, `ship-mode-test.php`; `tests/bootstrap.php` learned the supplies tables' queries, order meta writes and filters.

## [1.9.17]

Record what each box actually cost to ship, and report it against the shipping customers paid.

- **Storage (DB version 1.3.0):** `wp_fst_shipments` gains `label_cost DECIMAL(10,2)`, `box_weight DECIMAL(6,2)` (lb), `box_dims VARCHAR(40)` (normalised `LxWxH` in inches) and `label_source VARCHAR(40)`, all `NULL` by default — `NULL` means "not recorded", never 0. Added through the same `dbDelta` upgrade path as the earlier columns, and on fresh activation.
- **One box, one cost:** a tracking number is one physical box. When fan-out writes several rows for it, the four fields are stored on one row only (the first row the call created, or the row that already held them) and the other rows stay `NULL`; the box is read by tracking number. If the row holding the fields is removed while sibling rows remain, the fields move to the oldest surviving row. New `FST_Shipment::get_box_cost()`, `set_box_cost()`, `clear_box_cost()` and `get_order_boxes()`; a cost change leaves `updated_at` alone.
- **Settings → Boxes & label costs:** editable Standard Boxes (name, length, width, height in inches) and Label Sources lists, nothing seeded, saved through the existing settings form. `FST_Settings::get_standard_boxes()` / `get_label_sources()` for the theme, and `GET /fst/v1/shipping-options` for scripts.
- **Input:** `FST_Order::add_tracking()` (meta box, `fst_add_tracking`, `POST /fst/v1/shipment`) accepts optional `label_cost`, `box_weight`, `box_dims`, `label_source`. Money tolerates `$` and thousands separators and is rounded to cents; box sizes such as `10 x 10 x 10`, `10*10*10` and `10X10X10 in` become `10x10x10`, and a standard box name is stored as its size. Invalid values return `fst_invalid_label_cost` / `fst_invalid_box_weight` / `fst_invalid_box_dims` (HTTP 400) before anything is saved.
- **Update later:** `FST_Order::set_label_cost()` behind the new AJAX action `fst_set_label_cost` (nonce `fst_nonce`, `manage_woocommerce`) and `POST /fst/v1/shipment/{id}/cost` — an empty value clears a field, an absent key leaves it, and the change applies to the box of that shipment. `GET /fst/v1/order/{id}/shipments` and `GET /fst/v1/shipment/{id}` return the four fields and `shared_box`.
- **Meta box:** the plugin's own Shipment Tracking box has the optional cost fields on the add form (box as a dropdown of the standard boxes plus Custom, source as a dropdown when sources are saved) and shows / edits them on existing shipments.
- **Import label costs** (Settings → Boxes & label costs; `manage_woocommerce` + nonce): upload or paste a CSV with a header row; columns are found by header text; a "these labels were bought through" choice covers a file without a source column; only existing tracking numbers and only the four cost fields are changed, and only where none is recorded unless Overwrite is ticked. Reports matched / already had a cost / not found / invalid. 2 MB limit enforced before reading; BOM, quoted fields and CRLF handled; a tracking number mangled into scientific notation is reported as invalid, not guessed.
- **Analytics → Label Costs:** boxes shipped, with / without a recorded cost, total label cost, shipping customers paid, difference, average cost per box; tables by box size and by label source, the average cost per box size per source side by side (cheaper source highlighted), and the 20 boxes that lost the most. Boxes without a recorded cost are left out of the differences, and the page says so. A shared box sums its orders' shipping; an order in several boxes is counted once (split evenly between its boxes). "Shipping paid" is the order shipping total excluding tax, less shipping refunded.
- Fix: the Analytics date range now includes its last day. `ship_date` is a datetime and the end date was compared as midnight, so everything shipped on the last day of the range — today, for the 7 / 30 / 90 day presets — was missing from Total Shipments, the status and carrier breakdowns, the volume chart and the delivery-time averages. The new Label Costs section counts the same boxes as those cards.
- Label cost review fixes: the import refuses a file in which more than one column could be the cost (it names them and writes nothing) instead of taking the first; a currency sign with no amount (`$`, `USD`) — or a weight unit with no number — is invalid rather than "empty", so it can no longer clear a recorded value; the Label Costs cards show a dash instead of $0.00 for total cost, shipping paid and difference when no box in the range has a recorded cost; label sources that differ only in letter case are one row in the report; the import lifts PHP's time limit so a large file is not cut off part-way.
- The Settings tab switcher now also toggles tab content that sits outside the settings form (the import form), which makes the Migration tab open on click as well.
- Tests (plain PHP, no WordPress): `tests/label-cost-args-test.php`, `label-cost-box-test.php`, `label-cost-import-test.php`, `label-cost-report-test.php`, plus the extended `add-tracking-args-test.php`.

## [1.9.16]

- Extracted the body of `ajax_add_tracking()` into `FST_Order::add_tracking( array $args )` (returns array|`WP_Error`). The AJAX handler is now a thin `$_POST` wrapper around it — same field names, same string error messages, same success payload (now also carrying `failed_order_ids`, per-shipment `shipments[]` summaries and `order_statuses{}`), so the plugin meta box and the theme's Shipments box behave exactly as before.
- New pure `FST_Order::normalize_add_tracking_args()` (order id, tracking number, carrier auto-detect, `line_item_ids` sanitisation incl. comma-separated strings, optional `ship_date` Y-m-d) with a WordPress-free test: `php tests/add-tracking-args-test.php`.
- `POST /fst/v1/shipment` now calls that service instead of inserting a bare row, so API callers get fulfillment fan-out, line-item coverage, the same-order duplicate check, carrier auto-detect, EasyPost routing / first poll, order notes and the Processing → Shipped transition. Params are schema-validated (`carrier` enum `auto|ups|usps`, `line_item_ids` int array, optional `ship_date`). Returns 201 with the service result, or `{error, code}` mapped to 400 / 404 (`fst_order_not_found`) / 409 (`fst_duplicate_tracking`) with the admin's messages. Note: the old endpoint rejected a tracking number that existed on *any* order; the duplicate check is now per order, matching the admin and the combined-box fan-out.
- New `GET /fst/v1/order/{id}/shipments` (admin): effective shipments via `get_effective_shipments()` (now public) plus line-item coverage, `fully_shipped` and, for fulfillments, `source_order_ids`, so the label skill can pick `line_item_ids` and confirm the save.
- For a fulfillment order that endpoint also returns `source_orders[]` — each source's own `line_items[]` with `covered`, `fully_shipped` and `shipments[]` — because order item ids are globally unique: the fulfillment's own ids never match a source (every source is skipped, `fst_nothing_added`), and omitting `line_item_ids` stores a covers-all row on every source, flipping a partly boxed source to Shipped. README/CLAUDE.md now tell API callers to POST the uncovered source item ids and to omit `line_item_ids` only when the box holds every item of every source.
- `normalize_add_tracking_args()` rejects a tracking number of `"0"` again (`empty()` semantics, as the AJAX guard always had); the extraction had loosened it to `'' ===`. Covered by the plain-PHP test.
- README: the `rest_invalid_param` row notes that it is WordPress's schema envelope (`code`/`message`/`data.params`), not the plugin's `{error, code}`.
- Verified Application Password (HTTP Basic over HTTPS) auth works with `admin_check()` — nothing in the plugin blocks cookie-less REST auth. README.md and CLAUDE.md document both endpoints with curl examples and a "For the label skill" section.

## [1.9.15]

- Fan-out no longer creates a "covers all items" row on a fulfillment source order that has nothing in the posted `line_item_ids[]` box. That untouched sibling was being emailed "shipped", auto-completed on delivery and blocked from its own tracking later. The skipped sources are named in an order note on the fulfillment; the submitting fulfillment order itself is exempt so the fan-out kill switch still lands tracking on it directly.
- EasyPost webhooks now update every `wp_fst_shipments` row sharing the tracker (fan-out siblings), including siblings whose own tracker registration failed, so each source order gets its status, events, emails and auto-complete. Admin email deduplicated to one per webhook.
- Monotonic status guard on the webhook and the direct poll: an older or replayed payload cannot regress a row, and a terminal status (delivered, return to sender, failure) never moves back. An `unknown` payload is ignored once a real status has been recorded (no second "shipped" email on promotion or backfill), and keeps the stored status detail.
- Status Actions and auto-complete no longer flip refunded, cancelled or failed orders to Shipped/Completed; an order note records the skipped transition.
- Public `/fst/v1/track` returns the generic not-found error instead of an HTTP 500 when the order number resolves to a refund.

## [1.9.14]

- Fulfillment detection now uses the `_fishotel_is_fulfillment` post meta instead of `'fulfillment' === $order->get_status()`. The theme sets the meta to `'1'` on creation and it stays put, but the order status can be flipped past Fulfillment (Shipped, Processing after manual revert, Completed) — when that happened, `ajax_add_tracking` mis-classified the order as regular, rendered the picker for fulfillment items, and saved the shipment on the fulfillment row directly with empty `line_item_ids` instead of fanning out to source orders. Updated the three status-based checks in `class-fst-order.php` (meta-box picker render, `ajax_add_tracking` validation, and `resolve_target_order_ids` fan-out gate).

## [1.9.13]

- Auto-complete default flipped from `'0'` to `'1'` in `process_status_change()` to match the rest of the codebase (activator seeds the option to `1`; settings form reads with default `true`). No behavior change on any install where the activator has run; matters only on the edge case where `get_option` runs before the option exists.

## [1.9.12]

- Restored the General Settings → "Auto-Complete Orders" checkbox. The option was being saved by `class-fst-settings.php` but `process_status_change()` never read it, so orders sat at Shipped after every shipment delivered. Added a standalone, coverage-guarded auto-complete block in `FST_Tracker::process_status_change()` that fires after the existing Status Actions block: when a shipment transitions to delivered, the option is `'1'`, and every line item is in a delivered shipment, the order is transitioned to Completed. Multi-shipment orders still hold until the last shipment delivers. No-op if the option is off or the order is already Completed.

## [1.9.11]

- `FST_Tracker::process_status_change()` now consults line-item coverage before auto-advancing the WooCommerce order to "shipped". v1.9.6 already added the symmetric guard for the "delivered → completed" auto-complete path, but the "in_transit/out_for_delivery → shipped" path still flipped the order on the first matching event. On a multi-shipment order where one box reached Out for Delivery while other items were still unshipped, the order would prematurely advance to Shipped and fire the customer-facing "shipped" email. Now: when the configured `order_status` target is `shipped` and `is_order_fully_shipped()` returns false, the transition is skipped and an order note is logged instead. Added a private `is_order_fully_shipped()` mirror on `FST_Tracker` matching the canonical helper on `FST_Order`.

## [1.9.10]

- Stat aggregations now count unique physical shipments instead of rows. Combined-box fulfillments produce one shipment row per source order sharing a single `tracking_number`; previously a 5-box day reported as 7 In Transit, Delivered, etc. Switched `COUNT(*)` → `COUNT(DISTINCT tracking_number)` in `count_by_status()`, `count_by_carrier()`, `count_per_day()`, and `deliveries_per_day()`. `avg_delivery_days()` and `avg_delivery_days_by_carrier()` now average over a per-tracking dedupe subquery so a combined-box shipment contributes one data point instead of N. No schema change. (`get_late_shipments()` still returns one row per fan-out — out of scope here.)

## [1.9.9]

- Added `fst_send_customer_email` and `fst_send_admin_email` filters in `FST_Tracker::process_status_change()`. Each filter receives `(bool $send, FST_Shipment $shipment, WC_Order $order, string $new_status)` and defaults to `true`, so behavior is unchanged for anyone not hooking it. The theme can return `false` to suppress duplicate "your order has shipped" emails when multiple source orders ship in the same fulfillment box (consolidated email is dispatched separately).

## [1.9.8]

- Shipment Tracking meta-box now renders a per-item checkbox picker ("Items in this shipment") on regular orders, with a "Select all unshipped items" master toggle. Already-shipped items show crossed out and disabled. Submitting with nothing selected returns a clear error instead of silently mis-scoping the shipment.
- `ajax_add_tracking()` requires an explicit `line_item_ids[]` selection for non-fulfillment orders. v1.9.7's silent "default to all items" fallback caused mixed orders (e.g. fish + EA meds) to auto-flip to Shipped the moment any single box was tracked, firing a misleading "your order has shipped" email while the rest was still at FisHotel. Fulfillment orders still default to all source items per source (the fan-out path doesn't render the picker because fulfillment items don't 1:1 with source items).

## [1.9.7]

- Hotfix: the Shipment Tracking meta box (and the non-AJAX `save_tracking_data` fallback) now default a shipment's `line_item_ids` to every line item on the target order when the request doesn't POST a subset. v1.9.6 made the coverage check strict — without this default, meta-box adds produced `line_item_ids = NULL` and the order was stuck in Processing forever because the lone shipment contributed zero coverage. Explicit subsets (fulfillment fan-out for partial boxes) still intersect against the source order's items as before, so the strict partial-shipment behavior introduced in v1.9.6 is preserved for that path.

## [1.9.6]

- Fix: `is_order_fully_shipped()` no longer assumes a shipment with empty/NULL `line_item_ids` covers every item on the order. That assumption was misfiring on partial fulfillments — e.g. adding EA-pellet tracking to a mixed order with live fish (#34183) auto-flipped the order Processing → Shipped and triggered a misleading "your order has shipped" email while the fish were still in QT. Coverage now requires every order line item to appear in some shipment's explicit `line_item_ids` list. Empty order / zero shipments → false. Companion `is_order_fully_delivered()` in the tracker class is intentionally unchanged in this hotfix.

## [1.9.5]

- Hotfix: removed the `wc-fulfillment` status guard from `get_effective_shipments` so the display fan-in keeps working after theme v1.18.2's auto-advance flips fulfillments to `wc-shipped` / `wc-completed`. Without this, FF-34197 / FF-34202 rendered "—" forever once their sources shipped, even though the inverse `_fishotel_fulfilled_by_order` query returns the right sources. Inverse query now uses `status => 'any'` to cover the whole fulfillment lifecycle. Non-fulfillment orders are unaffected (nothing points up at them, query returns empty).

## [1.9.4]

- Hotfix: fulfillment display fan-in now uses an inverse `wc_get_orders()` query against `_fishotel_fulfilled_by_order` (set on each SOURCE order — per the theme, the single source of truth for the link) instead of reading `_fishotel_fulfillment_sources` from the fulfillment. The cache meta on the fulfillment can be empty or stale on real data, which left FF-34197 / FF-34202 rendering "—" in the Tracking column even after v1.9.3. Query passes every registered order status so custom statuses (wc-shipped, etc.) on source orders are included. Same dedupe-by-tracking-number behavior, same kill switch (`FST_FULFILLMENT_DISPLAY_AGGREGATION_OFF`).

## [1.9.3]

- Display fix: the Tracking column on the WooCommerce Orders list and the Shipment Tracking meta box on fulfillment edit pages now fan IN from `_fishotel_fulfillment_sources` when the fulfillment itself has no direct shipments (the inverse view of the v1.9.0 write-side fan-out). Previously a fulfillment with shipped sources rendered as "—" / "no tracking" because the rows are keyed to source order IDs. Shipments are deduped by tracking number so one badge renders per physical box. Write paths (create/remove/poll) still use direct lookups and only touch rows actually owned by their order.
- Kill switch: define `FST_FULFILLMENT_DISPLAY_AGGREGATION_OFF` to disable the fan-in and fall back to direct lookup.

## [1.9.2]

- "Delivery Date" column on the WooCommerce Orders list always shows the customer-requested delivery date from `_fishotel_shipping_date` now, even when tracking has been added. The pre-1.9.2 behavior switched to the shipment's `ship_date` once tracking was attached, which broke the column's purpose (planning upcoming shipments). Per-shipment ship dates are still visible inside the order's Shipment Tracking meta box.

## [1.9.1]

- Hotfix: fan-out now parses the comma-separated string format the FisHotel theme actually uses for `_fishotel_fulfillment_sources` ("34168,34159"). v1.9.0 only checked `is_array()`, so fan-out silently fell through to the legacy single-shipment path on real fulfillment orders. Array format is still accepted for forward compatibility.

## [1.9.0]

- Added multi-source shipment fan-out: when a tracking number is added to a Fulfillment order (status `wc-fulfillment`), it now creates one shipment row per source order listed in `_fishotel_fulfillment_sources` instead of a single row against the (Guest) fulfillment order, so customer emails actually reach Ken
- Added `line_item_ids` column on `wp_fst_shipments` (DB version 1.2.0) for partial-fulfillment tracking; NULL preserves the pre-1.9 "covers everything" semantic for existing rows
- Customer emails for partial shipments now list only the items in that box and rewrite the subject from "Your order #X has shipped" → "Items from your order #X have shipped"
- Source orders only flip to "Shipped" once every line item is covered by a shipment (partial fulfillments stay in Processing with a note)
- Source orders only auto-complete on Delivered once every line item is covered by a Delivered shipment
- Duplicate tracking numbers are now allowed across DIFFERENT source orders (combined-box scenario); same tracking# on the same order is still rejected
- New `get_by_order_and_tracking()` shipment lookup
- Kill switches: define `FST_FULFILLMENT_FANOUT_OFF` in wp-config.php, or set `fst_fulfillment_fanout_enabled = '0'`, to restore the pre-1.9 single-shipment behavior

## [1.8.0]

- Added EasyPost integration to track USPS packages regardless of the Mailer ID in the barcode (works around the April 2026 USPS Access Control change that returns HTTP 403 for dropshipper-printed labels)
- New EasyPost settings under Carriers: Production/Test API keys, webhook secret with generator, test mode, USPS routing (Auto/Always/Never), connection test, and the webhook URL to register
- New webhook endpoint `POST /wp-json/fst/v1/easypost-webhook` with HMAC-SHA256 signature verification — EasyPost pushes status updates instead of us polling
- New USPS tracking numbers are auto-registered with EasyPost when configured; EasyPost-tracked shipments are skipped in the cron poll loop
- USPS direct polls that return HTTP 403 are now auto-promoted to EasyPost
- One-shot backfill on upgrade registers in-flight USPS shipments with EasyPost
- Added `easypost_tracker_id` and `tracker_provider` columns (DB version 1.1.0)
- Fixed USPS API base host (`api.usps.com` → `apis.usps.com`)
- UPS tracking is unchanged

## [1.3.0]

- Added analytics dashboard with KPIs and 30-day shipment charts
- Bug fixes and debug cleanup

## [1.2.9]

- Fixed sort toggle not working in both directions on shipments dashboard

## [1.2.8]

- Added sortable columns on the shipments dashboard

## [1.2.7]

- Handle UPS responses with no package data gracefully

## [1.2.6]

- Fixed UPS status always showing "unknown"

## [1.2.5]

- Added debug logging for UPS tracking responses

## [1.2.4]

- Fixed settings form not submitting due to HTML5 validation bug

## [1.2.3]

- Improved carrier test connection with better error messages

## [1.2.2]

- Fixed carrier credentials not saving

## [1.2.1]

- Fixed recheck/remove buttons
- Added carrier test handlers

## [1.2.0]

- Branded email templates
- Email designer polish

## [1.1.2]

- Added "Check for Updates" link
- Improved GitHub updater

## [1.1.1]

- Simplified updater to use tags instead of releases

## [1.1.0]

- Initial release
- UPS and USPS tracking via OAuth 2.0
- WooCommerce order integration
- Customer My Account tracking page
- Automated email notifications
- Migration tool for AST and TrackShip
- GitHub-based auto-updater
